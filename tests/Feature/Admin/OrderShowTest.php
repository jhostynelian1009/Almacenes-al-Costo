<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_and_unauthorized_users_cannot_access_order_show(): void
    {
        $order = $this->makeOrder();

        $this->get(route('admin.orders.show', $order->id))
            ->assertRedirect(route('login'));

        $employee = User::factory()->create([
            'role' => UserRole::Employee,
            'is_active' => true,
        ]);

        $this->actingAs($employee)
            ->get(route('admin.orders.show', $order->id))
            ->assertForbidden();

        $inactiveAdmin = User::factory()->create([
            'role' => UserRole::Admin,
            'is_active' => false,
        ]);

        $this->actingAs($inactiveAdmin)
            ->get(route('admin.orders.show', $order->id))
            ->assertRedirect(route('login'));
    }

    public function test_nonexistent_order_returns_404(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)
            ->get(route('admin.orders.show', 999999))
            ->assertNotFound();
    }

    public function test_active_admin_sees_order_customer_delivery_billing_totals_and_snapshot_items(): void
    {
        $admin = $this->makeAdmin();
        $category = Category::factory()->create();
        $product = Product::factory()->for($category)->create([
            'name' => 'Producto Actual Renombrado',
            'sku' => 'SKU-ACTUAL',
            'price' => '99.00',
            'is_active' => false,
        ]);

        $order = $this->makeOrder([
            'reference' => '01JDETAILORDER000000000001',
            'customer_name' => 'Andrea Torres',
            'customer_email' => 'andrea@example.com',
            'customer_phone' => '0987654321',
            'customer_identification' => '0912345678001',
            'delivery_method' => Order::DELIVERY_HOME,
            'province' => 'Pichincha',
            'city' => 'Quito',
            'address' => 'Av. Amazonas 123',
            'delivery_reference' => 'Frente al parque',
            'billing_province' => 'Guayas',
            'billing_city' => 'Guayaquil',
            'billing_address' => 'Av. 9 de Octubre 456',
            'subtotal' => '100.00',
            'shipping_cost' => '5.00',
            'tax_base_zero' => '0.00',
            'tax_base_taxable' => '100.00',
            'tax_amount' => '12.00',
            'total' => '117.00',
            'status' => Order::STATUS_APPROVED,
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => 'Taladro Snapshot Original',
            'product_sku' => 'SNAP-001',
            'quantity' => 2,
            'unit_price' => '50.00',
            'subtotal' => '100.00',
        ]);

        // Soft delete original product to prove snapshot independence
        $product->delete();

        $response = $this->actingAs($admin)->get(route('admin.orders.show', $order->id));

        $response->assertOk();
        $response->assertSee($order->reference);
        $response->assertSee('Andrea Torres');
        $response->assertSee('andrea@example.com');
        $response->assertSee('0987654321');
        $response->assertSee('0912345678001');
        $response->assertSee('Entrega a domicilio');
        $response->assertSee('Pichincha');
        $response->assertSee('Quito');
        $response->assertSee('Av. Amazonas 123');
        $response->assertSee('Frente al parque');
        $response->assertSee('Guayas');
        $response->assertSee('Guayaquil');
        $response->assertSee('Av. 9 de Octubre 456');
        $response->assertSee('Taladro Snapshot Original');
        $response->assertSee('SNAP-001');
        $response->assertDontSee('Producto Actual Renombrado');
        $response->assertSee('$ 100.00');
        $response->assertSee('$ 5.00');
        $response->assertSee('$ 12.00');
        $response->assertSee('$ 117.00');
        $response->assertSee(route('admin.orders.index'), false);
    }

    public function test_order_show_displays_payments_and_receipt_link_without_exposing_private_path(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder([
            'status' => Order::STATUS_VALIDATING,
        ]);

        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => Payment::GATEWAY_MANUAL,
            'payment_method' => Payment::METHOD_TRANSFER,
            'amount' => $order->total,
            'currency' => 'USD',
            'status' => Payment::STATUS_PENDING,
            'transaction_id' => 'TX-MANUAL-999',
        ]);

        PaymentReceipt::query()->create([
            'order_id' => $order->id,
            'payment_id' => $payment->id,
            'file_path' => 'comprobantes/secreto_interno_12345.pdf',
            'original_filename' => 'mi_comprobante.pdf',
            'payment_method' => PaymentReceipt::METHOD_TRANSFER,
            'transaction_reference' => 'COMP-887766',
            'uploaded_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.orders.show', $order->id));

        $response->assertOk();
        $response->assertSee('Transferencia bancaria');
        $response->assertSee('TX-MANUAL-999');
        $response->assertSee('mi_comprobante.pdf');
        $response->assertSee('COMP-887766');
        $response->assertSee('href="'.route('admin.payments.show', $order->id).'"', false);
        $response->assertDontSee('comprobantes/secreto_interno_12345.pdf', false);
        $response->assertDontSee('secreto_interno_12345', false);
    }

    public function test_order_show_displays_chronological_history_with_system_and_user_actors(): void
    {
        $admin = $this->makeAdmin(['name' => 'Admin Revisor']);
        $order = $this->makeOrder(['status' => Order::STATUS_APPROVED]);

        $first = OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => null,
            'to_status' => Order::STATUS_PENDING_PAYMENT,
            'changed_by' => null,
            'reason' => null,
        ]);
        OrderStatusHistory::query()->whereKey($first->id);

        $second = OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => Order::STATUS_PENDING_PAYMENT,
            'to_status' => Order::STATUS_VALIDATING,
            'changed_by' => null,
            'reason' => null,
        ]);

        $third = OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => Order::STATUS_VALIDATING,
            'to_status' => Order::STATUS_APPROVED,
            'changed_by' => $admin->id,
            'reason' => 'Fondos verificados en banco',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.orders.show', $order->id));

        $response->assertOk();
        $response->assertSee('Sistema');
        $response->assertSee('Admin Revisor');
        $response->assertSee('Fondos verificados en banco');
        $response->assertSeeInOrder([
            'Inicio',
            'Pendiente de pago',
            'Validando',
            'Aprobado',
        ]);
    }

    public function test_order_show_displays_empty_state_when_no_history_exists(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder();

        $response = $this->actingAs($admin)->get(route('admin.orders.show', $order->id));

        $response->assertOk();
        $response->assertSee('No existen registros en el historial de estados para este pedido.');
    }

    public function test_order_show_avoids_n_plus_one_queries(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder();

        for ($i = 1; $i <= 5; $i++) {
            $order->items()->create([
                'product_id' => null,
                'product_name' => "Producto {$i}",
                'product_sku' => "SKU-{$i}",
                'quantity' => 1,
                'unit_price' => '10.00',
                'subtotal' => '10.00',
            ]);

            OrderStatusHistory::query()->create([
                'order_id' => $order->id,
                'from_status' => Order::STATUS_PENDING_PAYMENT,
                'to_status' => Order::STATUS_VALIDATING,
                'changed_by' => $admin->id,
            ]);
        }

        $this->actingAs($admin);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->get(route('admin.orders.show', $order->id))->assertOk();

        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        // 1 order + 1 items + 1 payments + 1 receipt + 1 histories + 1 users = <= 8 queries total
        $this->assertLessThanOrEqual(8, $queries->count());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeAdmin(array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => UserRole::Admin,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeOrder(array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Show',
            'customer_email' => 'show@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '25.00',
            'shipping_cost' => '0.00',
            'total' => '25.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ], $overrides));
    }
}
