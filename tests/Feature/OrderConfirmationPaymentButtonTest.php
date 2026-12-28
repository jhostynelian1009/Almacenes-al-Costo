<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GrantsOrderAccess;
use Tests\TestCase;

class OrderConfirmationPaymentButtonTest extends TestCase
{
    use GrantsOrderAccess;
    use RefreshDatabase;

    private const BUTTON = 'Completar pago';

    private const EXPLANATION = 'Todavía debes completar el pago';

    public function test_pending_order_shows_the_button_and_it_leads_to_its_payment_page(): void
    {
        $order = $this->makeOrder();
        $paymentUrl = route('orders.payment.show', $order->reference);

        $content = (string) $this->get(route('orders.confirmation', $order->reference))
            ->assertOk()
            ->assertSee(self::EXPLANATION)
            ->getContent();

        $this->assertSame([$paymentUrl], $this->buttonUrls($content));
        $this->get($paymentUrl)->assertOk()->assertSee($order->reference);
    }

    #[DataProvider('statusesWithoutPayment')]
    public function test_other_statuses_do_not_show_the_button(string $status): void
    {
        $order = $this->makeOrder(['status' => $status]);

        $this->get(route('orders.confirmation', $order->reference))
            ->assertOk()
            ->assertDontSee(self::BUTTON)
            ->assertDontSee(self::EXPLANATION)
            ->assertDontSee(route('orders.payment.show', $order->reference), false);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function statusesWithoutPayment(): array
    {
        return [
            'validating' => [Order::STATUS_VALIDATING],
            'paid' => [Order::STATUS_PAID],
            'approved' => [Order::STATUS_APPROVED],
            'preparing' => [Order::STATUS_PREPARING],
            'shipped' => [Order::STATUS_SHIPPED],
            'delivered' => [Order::STATUS_DELIVERED],
            'canceled' => [Order::STATUS_CANCELED],
        ];
    }

    public function test_guest_and_registered_customers_reach_the_payment_page_after_the_checkout(): void
    {
        foreach ([null, User::factory()->create()] as $customer) {
            $this->flushSession();

            if ($customer !== null) {
                $this->actingAs($customer);
            }

            $product = Product::factory()->create(['is_active' => true]);
            $product->inventory->update(['stock' => 5]);
            $this->post(route('cart.items.store'), ['product' => $product->slug, 'quantity' => 1]);
            $this->post(route('checkout.review'), [
                'customer_name' => 'Cliente Botón',
                'customer_email' => 'boton@example.com',
                'customer_phone' => '0991234567',
                'customer_identification' => '0912345678',
                'billing_province' => 'Guayas',
                'billing_city' => 'Guayaquil',
                'billing_address' => 'Calle 1',
                'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            ])->assertOk();
            $confirmation = $this->post(route('checkout.store'));

            $order = Order::query()->latest('id')->firstOrFail();
            $this->assertSame($customer?->id, $order->user_id);
            $confirmation->assertRedirect(route('orders.confirmation', $order->reference));

            $urls = $this->buttonUrls((string) $this->get(route('orders.confirmation', $order->reference))->getContent());
            $this->assertSame([route('orders.payment.show', $order->reference)], $urls);
            $this->get($urls[0])->assertOk()->assertSee($order->reference);
        }
    }

    public function test_altering_the_url_never_reaches_the_order_of_another_customer(): void
    {
        $own = $this->makeOrder();
        $other = $this->makeOrder(['user_id' => User::factory()->create()->id]);
        $lastCharacter = substr($other->reference, -1) === '0' ? '1' : '0';

        $this->get(route('orders.confirmation', $own->reference))->assertOk()->assertDontSee($other->reference);

        foreach ([(string) $other->id, substr($other->reference, 0, -1), substr($other->reference, 0, -1).$lastCharacter] as $altered) {
            $this->get(route('orders.confirmation', $altered))->assertNotFound();
            $this->get(route('orders.payment.show', $altered))->assertNotFound();
            $this->post(route('orders.payment.process', $altered), ['payment_method' => 'transfer'])->assertNotFound();
        }

        $this->assertSame(0, $other->payments()->count());
    }

    /**
     * @return list<string>
     */
    private function buttonUrls(string $content): array
    {
        preg_match_all('/<a[^>]*href="([^"]+)"[^>]*>\s*'.self::BUTTON.'\s*<\/a>/', $content, $matches);

        return $matches[1];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOrder(array $attributes = []): Order
    {
        return $this->asOrderOwner(Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Botón',
            'customer_email' => 'boton@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
            ...$attributes,
        ]));
    }
}
