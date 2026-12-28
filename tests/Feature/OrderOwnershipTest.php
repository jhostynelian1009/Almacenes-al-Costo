<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OrderOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const CARD_REFERENCE = 'DFOWNERSHIP01';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config([
            'payment.enabled_methods' => ['transfer'],
            'payment.datafast' => [
                'enabled' => true,
                'environment' => 'sandbox',
                'base_url' => 'https://datafast.test',
                'widget_url' => 'https://widgets.datafast.test',
                'entity_id' => 'ENTITY',
                'authorization' => 'TOKEN',
                'currency' => 'USD',
                'brands' => 'VISA',
            ],
        ]);
    }

    public function test_guest_uses_the_order_from_the_browser_that_placed_it(): void
    {
        $order = $this->checkout();

        $this->assertNull($order->user_id);
        $this->assertCanUse($order);
    }

    public function test_other_browser_cannot_use_a_guest_order_even_with_its_reference(): void
    {
        $order = $this->checkout();
        $this->makeCardPayment($order);

        $this->flushSession();
        $this->assertCannotUse($order);

        $this->actingAs(User::factory()->create());
        $this->assertCannotUse($order);

        $this->actingAs($this->admin());
        $this->assertCannotUse($order);
    }

    public function test_placing_an_order_does_not_open_the_orders_of_other_guests(): void
    {
        $other = $this->checkout();
        $this->flushSession();
        $first = $this->checkout();
        $second = $this->checkout();

        $this->assertCannotUse($other);
        $this->assertCanUse($first);
        $this->assertCanUse($second);
    }

    public function test_registered_owner_uses_the_order_from_any_browser(): void
    {
        $owner = User::factory()->create();
        $order = $this->checkout($owner);
        $this->assertSame($owner->id, $order->user_id);

        $this->flushSession();
        $this->actingAs($owner);
        $this->assertCanUse($order);
    }

    public function test_registered_order_requires_its_own_account(): void
    {
        $order = $this->checkout(User::factory()->create());

        // Same browser, without the account: having placed the order is not enough.
        Auth::logout();
        $this->assertCannotUse($order);

        $this->actingAs(User::factory()->create());
        $this->assertCannotUse($order);

        $this->actingAs($this->admin());
        $this->assertCannotUse($order);
    }

    public function test_guest_orders_survive_a_login_and_are_closed_by_the_logout(): void
    {
        $order = $this->checkout();
        $user = User::factory()->create(['password' => 'clave-de-prueba', 'is_active' => true]);
        $previousSession = session()->getId();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'clave-de-prueba'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($previousSession, session()->getId());
        $this->get(route('orders.confirmation', $order->reference))->assertOk();

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertCannotUse($order);
    }

    public function test_altered_references_and_internal_ids_are_not_found(): void
    {
        $order = $this->checkout();
        $altered = substr($order->reference, 0, -1).(str_ends_with($order->reference, '0') ? '1' : '0');

        foreach ([$altered, (string) $order->id, 'inexistente'] as $reference) {
            $this->get(route('orders.confirmation', $reference))->assertNotFound();
            $this->get(route('orders.payment.show', $reference))->assertNotFound();
        }
    }

    public function test_unauthorized_response_is_identical_to_an_unknown_order(): void
    {
        $order = $this->checkout();
        $this->makeCardPayment($order);
        $this->flushSession();

        foreach (['orders.confirmation', 'orders.payment.show'] as $route) {
            $this->assertSame(
                $this->get(route($route, 'inexistente'))->assertNotFound()->getContent(),
                $this->get(route($route, $order->reference))->assertNotFound()->getContent(),
            );
        }

        $this->assertSame(
            $this->normalized($this->cardResult('inexistente')->assertOk()->getContent()),
            $this->normalized($this->cardResult($order->reference)->assertOk()->getContent()),
        );
        $this->assertSame(
            $this->normalized($this->gatewayReturn('inexistente')->assertOk()->getContent()),
            $this->normalized($this->gatewayReturn($order->reference)->assertOk()->getContent()),
        );
    }

    public function test_the_owner_still_reads_the_gateway_return(): void
    {
        $order = $this->checkout();

        $this->gatewayReturn($order->reference)->assertOk()->assertSee($order->reference)->assertSee('Pendiente de pago');
    }

    public function test_gateway_result_from_an_external_server_is_processed_without_showing_the_order(): void
    {
        $order = $this->checkout();
        $payment = $this->makeCardPayment($order);
        $this->flushSession();
        Http::fake(fn (ClientRequest $request) => Http::response([
            'id' => 'provider-id',
            'result' => ['code' => '000.000.000'],
            'merchantTransactionId' => self::CARD_REFERENCE,
            'amount' => (string) $order->total,
            'currency' => 'USD',
        ]));

        $this->cardResult($order->reference)
            ->assertOk()
            ->assertDontSee('Pago confirmado')
            ->assertDontSee(route('orders.confirmation', $order->reference), false);

        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
    }

    public function test_webhook_works_without_session(): void
    {
        config(['payment.deuna.enabled' => true, 'payment.deuna.webhook_secret' => 'secreto-de-prueba']);
        $order = $this->checkout();
        $order->payments()->create([
            'gateway' => Payment::GATEWAY_DEUNA,
            'payment_method' => Payment::METHOD_DEUNA,
            'amount' => $order->total,
            'status' => Payment::STATUS_PENDING,
        ]);
        $this->flushSession();
        $body = (string) json_encode([
            'id' => 'evt_ownership',
            'status' => 'paid',
            'metadata' => ['order_reference' => $order->reference],
        ]);

        $this->call('POST', route('payment.webhook', 'deuna'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEUNA_SIGNATURE' => hash_hmac('sha256', $body, 'secreto-de-prueba'),
        ], $body)->assertOk();

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
    }

    public function test_admin_panel_keeps_its_access_to_every_order(): void
    {
        $order = $this->checkout();
        $this->uploadReceipt($order)->assertRedirect(route('orders.confirmation', $order->reference));
        $this->flushSession();
        $this->actingAs($this->admin());

        $this->get(route('admin.orders.show', $order->id))->assertOk()->assertSee($order->customer_email);
        $this->get(route('admin.payments.show', $order->id))->assertOk();
        $this->get(route('admin.payments.receipt.download', $order->id))->assertOk();
        $this->post(route('admin.payments.review', $order->id), ['action' => 'approve'])
            ->assertRedirect(route('admin.payments.index'));
    }

    public function test_every_public_order_route_is_protected_except_the_gateway_return(): void
    {
        $unprotected = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_contains($route->uri(), '{orderReference}'))
            ->reject(fn ($route): bool => in_array('order.owner', $route->gatherMiddleware(), true))
            ->map(fn ($route): ?string => $route->getName())
            ->values()
            ->all();

        $this->assertSame(['orders.payment.datafast.result'], $unprotected);
    }

    private function assertCanUse(Order $order): void
    {
        $this->get(route('orders.confirmation', $order->reference))->assertOk()->assertSee($order->customer_email);
        $this->get(route('orders.payment.show', $order->reference))->assertOk()->assertSee($order->reference);
        $this->post(route('orders.payment.process', $order->reference), ['payment_method' => 'transfer'])
            ->assertRedirect(route('orders.payment.show', $order->reference));
        $this->assertSame(1, $order->payments()->count());
        $this->uploadReceipt($order)->assertRedirect(route('orders.confirmation', $order->reference));
        $this->assertSame(Order::STATUS_VALIDATING, $order->fresh()->status);
        $this->assertSame(1, $order->receipt()->count());
    }

    private function assertCannotUse(Order $order): void
    {
        $payments = $order->payments()->count();

        $this->get(route('orders.confirmation', $order->reference))->assertNotFound()->assertDontSee($order->customer_email);
        $this->get(route('orders.payment.show', $order->reference))->assertNotFound()->assertDontSee($order->customer_email);
        $this->get(route('orders.payment.datafast.widget', [$order->reference, self::CARD_REFERENCE]))->assertNotFound();
        $this->post(route('orders.payment.process', $order->reference), ['payment_method' => 'transfer'])->assertNotFound();
        $this->uploadReceipt($order)->assertNotFound();
        // Without valid data either: the order is checked before the form.
        $this->post(route('orders.payment.upload', $order->reference))->assertNotFound();
        $this->gatewayReturn($order->reference)->assertOk()->assertDontSee('Pendiente de pago');

        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame($payments, $order->payments()->count());
        $this->assertSame(0, $order->receipt()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function uploadReceipt(Order $order)
    {
        return $this->post(route('orders.payment.upload', $order->reference), [
            'receipt' => UploadedFile::fake()->create('comprobante.pdf', 50, 'application/pdf'),
            'payment_method' => 'transfer',
        ]);
    }

    private function gatewayReturn(string $reference)
    {
        return $this->get(route('payment.callback', ['gateway' => 'deuna', 'order_reference' => $reference]));
    }

    private function cardResult(string $reference)
    {
        return $this->get(route('orders.payment.datafast.result', [$reference, self::CARD_REFERENCE])
            .'?resourcePath='.urlencode('/v1/checkouts/checkoutownership1/payment'));
    }

    private function normalized(string|false $content): string
    {
        return (string) preg_replace('/(name="(?:_token|csrf-token)"[^>]*(?:value|content)=")[^"]*/', '$1', (string) $content);
    }

    private function makeCardPayment(Order $order): Payment
    {
        $payment = $order->payments()->create([
            'gateway' => Payment::GATEWAY_DATAFAST,
            'payment_method' => Payment::METHOD_CARD,
            'amount' => $order->total,
            'currency' => 'USD',
            'status' => Payment::STATUS_PENDING,
            'transaction_id' => self::CARD_REFERENCE,
        ]);
        $payment->transactions()->create([
            'event_type' => PaymentTransaction::EVENT_RESPONSE,
            'payload' => ['checkout_id' => 'checkoutownership1'],
        ]);

        return $payment;
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    }

    private function checkout(?User $customer = null): Order
    {
        if ($customer !== null) {
            $this->actingAs($customer);
        }

        $product = Product::factory()->create(['is_active' => true]);
        $product->inventory->update(['stock' => 5]);
        $this->post(route('cart.items.store'), ['product' => $product->slug, 'quantity' => 1]);
        $this->post(route('checkout.review'), [
            'customer_name' => 'Cliente Propietario',
            'customer_email' => 'propietario@example.com',
            'customer_phone' => '0991234567',
            'customer_identification' => '0912345678',
            'billing_province' => 'Guayas',
            'billing_city' => 'Guayaquil',
            'billing_address' => 'Calle 1',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
        ])->assertOk();
        $this->post(route('checkout.store'))->assertRedirect();

        return Order::query()->latest('id')->firstOrFail();
    }
}
