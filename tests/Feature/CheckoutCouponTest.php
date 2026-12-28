<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use App\Services\CheckoutService;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckoutCouponTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_without_coupon_keeps_its_total(): void
    {
        $this->fillCart();
        $this->get(route('checkout.create'))->assertOk()->assertSee('Aplicar cupón')->assertDontSee('Quitar cupón');

        $this->review()->assertOk()->assertDontSee('Cupón');
        $order = $this->confirmed();

        $this->assertSame([null, null, '0.00', '20.00', '20.00'], $this->amounts($order));
    }

    public function test_coupon_is_applied_reviewed_and_saved_in_the_order(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'VERANO', 'value' => '12.50']);
        $this->fillCart();

        $this->apply(' verano ')->assertRedirect(route('checkout.create'))->assertSessionHasNoErrors();
        $this->get(route('checkout.create'))->assertOk()->assertSeeInOrder(['$ 20.00', 'Cupón VERANO', '- $ 2.50', '$ 17.50', 'Quitar cupón']);
        $this->review()->assertOk()->assertSeeInOrder(['Subtotal', '$ 20.00', 'Cupón VERANO', '- $ 2.50', 'Total', '$ 17.50']);
        $order = $this->confirmed();

        $this->assertSame([$promotion->id, 'VERANO', '2.50', '20.00', '17.50'], $this->amounts($order));
        $this->assertSame('20.00', $order->items->sole()->subtotal);

        $promotion->update(['code' => 'OTRO', 'value' => '50.00']);
        $this->assertSame([$promotion->id, 'VERANO', '2.50', '20.00', '17.50'], $this->amounts($order->fresh()));
    }

    public function test_the_coupon_is_not_carried_over_to_the_next_purchase(): void
    {
        Promotion::factory()->create(['code' => 'VERANO']);
        $this->fillCart();
        $this->apply('VERANO');
        $this->review();
        $this->confirmed();

        $this->fillCart();
        $this->get(route('checkout.create'))->assertOk()->assertDontSee('VERANO');
    }

    public function test_applying_and_removing_keep_what_was_written_in_the_form(): void
    {
        Promotion::factory()->create(['code' => 'VERANO']);
        $this->fillCart();

        $this->apply('VERANO', ['customer_name' => 'Ana Escrita']);
        $this->get(route('checkout.create'))->assertSee('value="Ana Escrita"', false);

        // The remove button spoofs the method from inside the checkout form.
        $this->post(route('checkout.coupon.destroy'), ['_method' => 'DELETE', 'customer_name' => 'Ana Otra'])
            ->assertRedirect(route('checkout.create'));
        $this->get(route('checkout.create'))->assertSee('value="Ana Otra"', false)->assertDontSee('VERANO');

        $this->review();
        $this->assertSame([null, null, '0.00', '20.00', '20.00'], $this->amounts($this->confirmed()));
    }

    public function test_a_code_written_but_not_applied_is_used_when_reviewing(): void
    {
        Promotion::factory()->create(['code' => 'VERANO']);
        $this->fillCart();

        $this->review(['coupon_code' => 'verano'])->assertOk()->assertSee('Cupón VERANO')->assertSee('$ 18.00');
        $this->assertSame('18.00', $this->confirmed()->total);
    }

    public function test_reviewing_with_a_wrong_code_goes_back_keeping_the_form(): void
    {
        $this->fillCart();

        $this->review(['coupon_code' => 'NOEXISTE'])
            ->assertRedirect(route('checkout.create'))
            ->assertSessionHasErrors(['coupon_code' => 'El cupón no es válido.']);
        $this->get(route('checkout.create'))
            ->assertSee('value="Ana Pérez"', false)
            ->assertSee('value="NOEXISTE"', false)
            ->assertSee('El cupón no es válido.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[DataProvider('unusableCoupons')]
    public function test_unusable_coupons_do_not_change_the_total(array $attributes, string $message): void
    {
        Promotion::factory()->create(['code' => 'VERANO', ...$attributes]);
        $this->fillCart();

        $this->apply('VERANO')->assertRedirect(route('checkout.create'))->assertSessionHasErrors(['coupon_code' => $message]);
        $this->get(route('checkout.create'))->assertOk()->assertSee($message)->assertDontSee('Quitar cupón');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function unusableCoupons(): array
    {
        return [
            'inactivo' => [['is_active' => false], 'El cupón no es válido.'],
            'vencido' => [['ends_at' => '2020-01-01 00:00:00'], 'El cupón ya venció.'],
            'sin usos' => [['max_uses' => 0], 'El cupón ya alcanzó su máximo de usos.'],
            'cubre toda la compra' => [['type' => 'fixed', 'value' => '20.00'], 'El cupón no puede cubrir todo el valor de la compra.'],
        ];
    }

    public function test_malformed_codes_and_amounts_from_the_browser_are_rejected(): void
    {
        $this->fillCart();

        foreach (['', ['x'], str_repeat('A', 51)] as $code) {
            $this->from(route('checkout.create'))->post(route('checkout.coupon.store'), ['coupon_code' => $code])
                ->assertRedirect(route('checkout.create'))->assertSessionHasErrors('coupon_code');
            $this->get(route('checkout.create'))->assertOk()->assertDontSee('validation.');
        }

        $this->review(['coupon_code' => ['x']])->assertSessionHasErrors('coupon_code');
        $this->review(['discount_amount' => '19.00', 'promotion_id' => 1])->assertSessionHasErrors(['discount_amount', 'promotion_id']);
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('changesAfterReview')]
    public function test_the_purchase_stops_if_the_coupon_changed_after_the_review(array $change, string $message): void
    {
        $promotion = Promotion::factory()->create(['code' => 'VERANO']);
        $product = $this->fillCart();
        $this->apply('VERANO');
        $this->review()->assertOk();
        $promotion->update($change);

        $response = $this->post(route('checkout.store'))->assertRedirect(route('checkout.create'));
        $this->assertStringContainsString($message, $response->getSession()->get('errors')->first('coupon_code'));
        $this->assertStringContainsString('Lo quitamos de tu compra.', $response->getSession()->get('errors')->first('coupon_code'));
        $this->get(route('checkout.create'))->assertSee('value="Ana Pérez"', false)->assertDontSee('Quitar cupón');

        // The old review page cannot place the order at full price.
        $this->post(route('checkout.store'))->assertRedirect(route('cart.index'));
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(0, $product->inventory->fresh()->reserved_stock);

        $this->review()->assertOk();
        $this->assertSame('20.00', $this->confirmed()->total);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function changesAfterReview(): array
    {
        return [
            'desactivado' => [['is_active' => false], 'El cupón no es válido.'],
            'vencido' => [['ends_at' => '2020-01-01 00:00:00'], 'El cupón ya venció.'],
            'agotado' => [['max_uses' => 0], 'máximo de usos'],
            'descuento menor' => [['value' => '5.00'], 'El descuento del cupón cambió'],
        ];
    }

    public function test_removing_the_coupon_in_another_tab_invalidates_the_review(): void
    {
        Promotion::factory()->create(['code' => 'VERANO']);
        $this->fillCart();
        $this->apply('VERANO');
        $this->review()->assertOk();
        $this->delete(route('checkout.coupon.destroy'));

        $this->post(route('checkout.store'))->assertRedirect(route('cart.index'))->assertSessionHas('error');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_an_applied_coupon_that_stops_being_valid_is_removed_from_the_form(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'VERANO']);
        $this->fillCart();
        $this->apply('VERANO', ['customer_name' => 'Ana Escrita']);
        $promotion->update(['is_active' => false]);

        $this->followingRedirects()->get(route('checkout.create'))
            ->assertOk()
            ->assertSee('El cupón no es válido. Lo quitamos de tu compra.')
            ->assertSee('value="Ana Escrita"', false)
            ->assertDontSee('Quitar cupón');
    }

    public function test_maximum_uses_are_respected_and_canceling_gives_the_use_back(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'VERANO', 'max_uses' => 1]);
        $this->fillCart();
        $this->apply('VERANO');
        $this->review();
        $order = $this->confirmed();

        // Confirming again returns the same order.
        $this->post(route('checkout.store'))->assertRedirect(route('orders.confirmation', $order->reference));
        $this->assertSame(1, $promotion->orders()->count());

        $this->fillCart();
        $this->apply('VERANO')->assertSessionHasErrors('coupon_code');
        $order->update(['status' => Order::STATUS_CANCELED]);
        $this->apply('VERANO')->assertSessionHasNoErrors();
    }

    public function test_a_repeated_confirmation_that_lost_the_race_returns_the_first_order(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'VERANO', 'max_uses' => 1]);
        $this->fillCart();
        $this->apply('VERANO');
        $this->review();
        $token = app(CheckoutService::class)->idempotencyToken();

        // The twin request took the only use, and its order is visible once this one rolls back.
        $promotion->update(['max_uses' => 0]);
        $twin = null;
        Event::listen(TransactionRolledBack::class, function () use ($promotion, $token, &$twin): void {
            $twin ??= Order::query()->create([
                'promotion_id' => $promotion->id, 'coupon_code' => 'VERANO', 'discount_amount' => '2.00',
                'reference' => (string) Str::ulid(), 'checkout_idempotency_key' => $token,
                'customer_name' => 'Ana Pérez', 'customer_email' => 'ana@example.com', 'customer_phone' => '0987654321',
                'delivery_method' => Order::DELIVERY_STORE_PICKUP, 'subtotal' => '20.00', 'shipping_cost' => '0.00', 'total' => '18.00',
                'status' => Order::STATUS_PENDING_PAYMENT,
            ]);
        });

        $response = $this->post(route('checkout.store'));

        $this->assertNotNull($twin);
        $response->assertRedirect(route('orders.confirmation', $twin->reference));
        $this->assertSame(1, $promotion->orders()->count());
    }

    public function test_order_pages_explain_the_discount(): void
    {
        $promotion = Promotion::factory()->create(['code' => 'VERANO', 'value' => '12.50']);
        $this->fillCart();
        $this->apply('VERANO');
        $this->review();
        $order = $this->confirmed();
        $promotion->update(['code' => 'OTRO', 'value' => '50.00']);

        foreach ($this->orderPages($order) as $url) {
            $this->get($url)->assertOk()
                ->assertSeeInOrder(['$ 20.00', 'Cupón VERANO', '- $ 2.50', '$ 17.50'])
                ->assertDontSee('OTRO');
        }
    }

    public function test_order_pages_without_coupon_do_not_mention_a_discount(): void
    {
        $this->fillCart();
        $this->review();

        foreach ($this->orderPages($this->confirmed()) as $url) {
            $this->get($url)->assertOk()->assertSee('$ 20.00')->assertDontSee('Cupón')->assertDontSee('- $');
        }
    }

    /**
     * The first page is read as the customer and the others as an administrator.
     *
     * @return iterable<string>
     */
    private function orderPages(Order $order): iterable
    {
        yield route('orders.confirmation', $order->reference);

        $this->actingAs(User::factory()->admin()->create());

        yield route('admin.orders.show', $order->id);
        yield route('admin.payments.show', $order->id);
    }

    private function fillCart(): Product
    {
        $product = Product::factory()->for(Category::factory())->create(['price' => '10.00', 'is_active' => true]);
        $product->inventory()->update(['stock' => 5, 'reserved_stock' => 0]);
        $this->post(route('cart.items.store'), ['product' => $product->slug, 'quantity' => 2])->assertSessionHasNoErrors();

        return $product;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function apply(string $code, array $data = []): TestResponse
    {
        return $this->post(route('checkout.coupon.store'), ['coupon_code' => $code, ...$data]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function review(array $data = []): TestResponse
    {
        return $this->post(route('checkout.review'), [
            'customer_name' => 'Ana Pérez',
            'customer_email' => 'ana@example.com',
            'customer_phone' => '0987654321',
            'customer_identification' => '0912345678',
            'billing_province' => 'Pichincha',
            'billing_city' => 'Quito',
            'billing_address' => 'Av. Amazonas 123',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            ...$data,
        ]);
    }

    private function confirmed(): Order
    {
        $this->post(route('checkout.store'))->assertSessionHas('success');

        return Order::query()->with('items')->latest('id')->firstOrFail();
    }

    /**
     * @return array{?int, ?string, string, string, string}
     */
    private function amounts(Order $order): array
    {
        return [$order->promotion_id, $order->coupon_code, $order->discount_amount, $order->subtotal, $order->total];
    }
}
