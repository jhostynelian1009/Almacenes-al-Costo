<?php

namespace Tests\Feature;

use App\Exceptions\PromotionOperationException;
use App\Models\Order;
use App\Models\Promotion;
use App\Services\PromotionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PromotionFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_has_the_coupon_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('promotions', [
            'id', 'code', 'type', 'value', 'starts_at', 'ends_at', 'max_uses', 'is_active', 'created_at', 'updated_at',
        ]));
        $this->assertTrue(Schema::hasColumns('orders', ['promotion_id', 'coupon_code', 'discount_amount']));
    }

    public function test_orders_without_coupon_have_no_discount(): void
    {
        $order = $this->makeOrder()->fresh();

        $this->assertNull($order->promotion_id);
        $this->assertNull($order->coupon_code);
        $this->assertSame('0.00', $order->discount_amount);
    }

    public function test_order_status_is_still_restricted_by_the_database(): void
    {
        $this->expectException(QueryException::class);

        $this->makeOrder(['status' => 'inventado']);
    }

    public function test_codes_are_normalized_and_unique_whatever_their_letter_case(): void
    {
        $this->assertSame('VERANO10', Promotion::factory()->create(['code' => ' verano10 '])->code);

        $this->expectException(QueryException::class);
        Promotion::factory()->create(['code' => 'Verano10']);
    }

    public function test_a_used_promotion_cannot_be_deleted(): void
    {
        $promotion = Promotion::factory()->create();
        $order = $this->makeOrder(['promotion_id' => $promotion->id]);
        $this->assertTrue($order->promotion->is($promotion));
        $this->assertTrue($promotion->orders->first()->is($order));

        $this->expectException(QueryException::class);
        $promotion->delete();
    }

    #[DataProvider('discounts')]
    public function test_discount_is_calculated_with_exact_cents(string $type, string $value, string $subtotal, string $expected): void
    {
        Promotion::factory()->create(['code' => 'CUPON', 'type' => $type, 'value' => $value]);

        $this->assertSame($expected, $this->quote('CUPON', $subtotal)['discount']);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function discounts(): array
    {
        return [
            'porcentaje entero' => ['percentage', '10', '50.00', '5.00'],
            'porcentaje con decimales' => ['percentage', '12.50', '80.00', '10.00'],
            'redondea medio centavo hacia arriba' => ['percentage', '15', '0.90', '0.14'],
            'redondea hacia abajo' => ['percentage', '10', '19.94', '1.99'],
            'importe grande sin perder centavos' => ['percentage', '33.33', '99999999.99', '33330000.00'],
            'valor fijo' => ['fixed', '7.35', '20.00', '7.35'],
            'valor fijo un centavo menor al subtotal' => ['fixed', '19.99', '20.00', '19.99'],
        ];
    }

    public function test_code_is_found_ignoring_case_and_spaces(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'VERANO10']);

        $this->assertTrue($this->quote(' verano10 ')['promotion']->is($promotion));
    }

    #[DataProvider('discountsWithoutTotal')]
    public function test_coupons_that_leave_nothing_to_pay_are_rejected(string $type, string $value): void
    {
        Promotion::factory()->create(['code' => 'CUPON', 'type' => $type, 'value' => $value]);

        $this->assertRejected('CUPON', 'no puede cubrir todo el valor');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function discountsWithoutTotal(): array
    {
        return [
            'fijo igual al subtotal' => ['fixed', '20.00'],
            'fijo mayor al subtotal' => ['fixed', '20.01'],
            'cien por ciento' => ['percentage', '100'],
        ];
    }

    public function test_unknown_and_inactive_codes_get_the_same_answer(): void
    {
        Promotion::factory()->create(['code' => 'INACTIVO', 'is_active' => false]);

        $this->assertRejected('INACTIVO', 'El cupón no es válido.');
        $this->assertRejected('NOEXISTE', 'El cupón no es válido.');
        $this->assertRejected('', 'El cupón no es válido.');
    }

    public function test_validity_dates_are_respected_including_their_limits(): void
    {
        $this->freezeSecond();
        Promotion::factory()->create(['code' => 'CUPON', 'starts_at' => now()->addHour(), 'ends_at' => now()->addHours(2)]);

        $this->assertRejected('CUPON', 'El cupón no es válido.');
        $this->travel(1)->hours();
        $this->assertSame('2.00', $this->quote('CUPON')['discount']);
        $this->travel(1)->hours();
        $this->assertSame('2.00', $this->quote('CUPON')['discount']);
        $this->travel(1)->seconds();
        $this->assertRejected('CUPON', 'venció');
    }

    public function test_uses_are_the_orders_that_were_not_canceled(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'CUPON', 'max_uses' => 2]);
        $other = Promotion::factory()->create();
        $this->makeOrder(['promotion_id' => $other->id]);
        $this->makeOrder(['promotion_id' => $promotion->id]);
        $this->assertSame('2.00', $this->quote('CUPON')['discount']);

        $order = $this->makeOrder(['promotion_id' => $promotion->id, 'status' => Order::STATUS_DELIVERED]);
        $this->assertRejected('CUPON', 'máximo de usos');

        $order->update(['status' => Order::STATUS_CANCELED]);
        $this->assertSame('2.00', $this->quote('CUPON')['discount']);
    }

    /**
     * @return array{promotion: Promotion, discount: string}
     */
    private function quote(string $code, string $subtotal = '20.00'): array
    {
        return app(PromotionService::class)->quote($code, $subtotal);
    }

    private function assertRejected(string $code, string $message): void
    {
        try {
            $this->quote($code);
            $this->fail("El cupón {$code} debía rechazarse.");
        } catch (PromotionOperationException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOrder(array $attributes = []): Order
    {
        return Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente de Prueba',
            'customer_email' => 'cliente@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '20.00',
            'shipping_cost' => '0.00',
            'total' => '20.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
            ...$attributes,
        ]);
    }
}
