<?php

namespace Tests\Feature\Admin;

use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderStatusHistoryRecorder;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-07-15 10:00:00'));
    }

    public function test_only_admins_see_the_metrics_and_employees_keep_access(): void
    {
        $this->sale('125.50', '2026-07-10 09:00:00');

        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));

        $this->actingAs(User::factory()->create())
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertViewHas('metrics', null)
            ->assertSee('disponibles únicamente para administradores')
            ->assertDontSee('125.50')
            ->assertDontSee('Ventas del mes')
            ->assertDontSee('Pedidos en validación')
            ->assertDontSee('Alertas de stock bajo');

        $this->dashboard()
            ->assertSee('Ventas del mes')
            ->assertSee('julio de 2026')
            ->assertSee('$ 125.50')
            ->assertDontSee('disponibles únicamente para administradores');
    }

    public function test_empty_store_shows_zeros_and_no_sample_content(): void
    {
        $response = $this->dashboard()
            ->assertSee('$ 0.00')
            ->assertDontSee('demostrativos')
            ->assertDontSee('Dato temporal');

        $this->assertMetrics($response, sales: 0, validating: 0, alerts: 0);
        $this->assertSame(1, substr_count($response->getContent(), '<h1'));
    }

    public function test_sales_only_include_orders_with_a_confirmed_payment(): void
    {
        foreach ([
            Order::STATUS_PAID, Order::STATUS_APPROVED, Order::STATUS_PREPARING,
            Order::STATUS_SHIPPED, Order::STATUS_DELIVERED,
        ] as $status) {
            $this->sale('10.10', '2026-07-05 12:00:00', $status);
        }

        foreach ([Order::STATUS_PENDING_PAYMENT, Order::STATUS_VALIDATING, Order::STATUS_CANCELED] as $status) {
            $this->order('500.00', $status);
        }

        $this->assertMetrics($this->dashboard(), sales: 50.50, validating: 1, alerts: 0);
    }

    public function test_a_canceled_order_is_not_a_sale_even_if_it_was_once_confirmed(): void
    {
        $this->sale('80.00', '2026-07-05 12:00:00', Order::STATUS_CANCELED);

        $this->assertMetrics($this->dashboard(), sales: 0, validating: 0, alerts: 0);
    }

    public function test_sales_belong_to_the_month_of_payment_confirmation_including_its_limits(): void
    {
        $this->assertSame('America/Guayaquil', config('app.timezone'));

        $this->sale('1.00', '2026-06-30 23:59:59');
        $this->sale('20.00', '2026-07-01 00:00:00', createdAt: '2026-06-20 08:00:00');
        $this->sale('300.00', '2026-07-31 23:59:59');
        $this->sale('4000.00', '2026-08-01 00:00:00', createdAt: '2026-07-31 08:00:00');

        $this->travelTo(Carbon::parse('2026-07-31 23:59:59'));
        $this->assertMetrics($this->dashboard(), sales: 320, validating: 0, alerts: 0);

        $this->travelTo(Carbon::parse('2026-08-01 00:00:00'));
        $this->assertMetrics($this->dashboard()->assertSee('agosto de 2026'), sales: 4000, validating: 0, alerts: 0);
    }

    public function test_an_order_counts_once_and_keeps_its_month_while_it_advances(): void
    {
        $order = $this->sale('75.25', '2026-07-10 09:00:00');
        $service = app(OrderStatusService::class);
        $service->transition($order, Order::STATUS_PREPARING);
        $service->transition($order, Order::STATUS_SHIPPED);

        $this->assertMetrics($this->dashboard(), sales: 75.25, validating: 0, alerts: 0);

        $this->travelTo(Carbon::parse('2026-08-03 10:00:00'));
        $service->transition($order, Order::STATUS_DELIVERED);

        $this->assertMetrics($this->dashboard(), sales: 0, validating: 0, alerts: 0);
    }

    public function test_sales_use_the_total_after_the_coupon_discount(): void
    {
        $order = $this->sale('90.00', '2026-07-10 09:00:00');
        $order->update(['subtotal' => '100.00', 'discount_amount' => '10.00', 'coupon_code' => 'JULIO10']);

        $this->assertMetrics($this->dashboard()->assertSee('$ 90.00'), sales: 90, validating: 0, alerts: 0);
    }

    public function test_validating_and_stock_metrics_match_the_screens_they_link_to(): void
    {
        $this->order('10.00', Order::STATUS_VALIDATING);
        $this->order('10.00', Order::STATUS_VALIDATING);
        $this->product(stock: 0, reserved: 0, minimum: 0);
        $this->product(stock: 5, reserved: 3, minimum: 2);
        $this->product(stock: 9, reserved: 0, minimum: 2);
        $this->product(stock: 0, reserved: 0, minimum: 5)->delete();

        $response = $this->dashboard()
            ->assertSee(route('admin.payments.index'))
            ->assertSee(route('admin.inventory.alerts'));

        $this->assertMetrics($response, sales: 0, validating: 2, alerts: 2);
        $this->assertSame(2, $this->get(route('admin.payments.index'))->viewData('orders')->total());
        $this->assertSame(2, $this->get(route('admin.inventory.alerts'))->viewData('inventories')->total());
    }

    public function test_the_number_of_queries_does_not_grow_with_the_data(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $counts = [];

        foreach ([1, 10] as $amount) {
            foreach (range(1, $amount) as $ignored) {
                $this->sale('10.00', '2026-07-05 12:00:00');
                $this->order('10.00', Order::STATUS_VALIDATING);
                $this->product(stock: 0, reserved: 0, minimum: 1);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('admin.dashboard'))->assertOk();
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
        }

        $this->assertSame($counts[0], $counts[1]);
    }

    private function dashboard(): TestResponse
    {
        return $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertOk();
    }

    private function assertMetrics(TestResponse $response, float $sales, int $validating, int $alerts): void
    {
        $metrics = $response->viewData('metrics');

        $this->assertEqualsWithDelta($sales, (float) $metrics['monthlySales'], 0.001);
        $this->assertSame($validating, $metrics['validatingOrders']);
        $this->assertSame($alerts, $metrics['stockAlerts']);
    }

    /** Order whose payment was confirmed at the given moment, now in the given status. */
    private function sale(
        string $total,
        string $confirmedAt,
        string $status = Order::STATUS_APPROVED,
        ?string $createdAt = null,
    ): Order {
        $now = now();

        $this->travelTo(Carbon::parse($createdAt ?? $confirmedAt));
        $order = $this->order($total, $status);

        $this->travelTo(Carbon::parse($confirmedAt));
        $isGateway = $status === Order::STATUS_PAID;
        app(OrderStatusHistoryRecorder::class)->record(
            $order,
            $isGateway ? Order::STATUS_PENDING_PAYMENT : Order::STATUS_VALIDATING,
            $isGateway ? Order::STATUS_PAID : Order::STATUS_APPROVED,
        );

        $this->travelTo($now);

        return $order;
    }

    private function order(string $total, string $status): Order
    {
        return Order::query()->create([
            'reference' => 'AAC-'.Str::upper(Str::random(10)),
            'checkout_idempotency_key' => (string) Str::uuid(),
            'customer_name' => 'Cliente de Prueba',
            'customer_email' => 'cliente@example.com',
            'customer_phone' => '0991234567',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => $total,
            'shipping_cost' => '0.00',
            'total' => $total,
            'status' => $status,
        ]);
    }

    private function product(int $stock, int $reserved, int $minimum): Product
    {
        $product = Product::factory()->create();

        Inventory::query()->where('product_id', $product->id)->firstOrFail()
            ->update(['stock' => $stock, 'reserved_stock' => $reserved, 'min_stock' => $minimum]);

        return $product;
    }
}
