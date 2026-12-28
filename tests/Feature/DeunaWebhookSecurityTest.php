<?php

namespace Tests\Feature;

use App\Exceptions\PaymentOperationException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\WebhookLog;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GrantsOrderAccess;
use Tests\TestCase;

class DeunaWebhookSecurityTest extends TestCase
{
    use GrantsOrderAccess;
    use RefreshDatabase;

    private const SECRET = 'configured_webhook_secret';

    /**
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('rejectedWebhooks')]
    public function test_rejected_webhook_never_reaches_the_payment_service_nor_changes_the_order(
        array $config,
        ?string $signingKey,
        int $expectedStatus,
    ): void {
        $this->configureDeuna($config);
        [$order, $payment] = $this->orderWithPayment();
        $this->mock(PaymentService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('handleWebhook');
        });

        $this->sendPaidWebhook($order, $signingKey)->assertStatus($expectedStatus);

        $this->assertUntouched($order, $payment);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    #[DataProvider('rejectedWebhooks')]
    public function test_the_payment_service_repeats_the_validation(
        array $config,
        ?string $signingKey,
        int $expectedStatus,
    ): void {
        $this->configureDeuna($config);
        [$order, $payment] = $this->orderWithPayment();

        $request = Request::create('/webhook', 'POST', content: $this->paidBody($order));

        if ($signingKey !== null) {
            $request->headers->set('X-Deuna-Signature', hash_hmac('sha256', $request->getContent(), $signingKey));
        }

        try {
            app(PaymentService::class)->handleWebhook($request, 'deuna');
            $this->fail('The webhook should have been rejected.');
        } catch (PaymentOperationException $exception) {
            $this->assertSame($expectedStatus === 401, str_contains($exception->getMessage(), 'firma'));
        }

        $this->assertUntouched($order, $payment);
    }

    /**
     * @return array<string, array{array<string, mixed>, ?string, int}>
     */
    public static function rejectedWebhooks(): array
    {
        return [
            'secreto vacío' => [['enabled' => true, 'webhook_secret' => ''], '', 401],
            'secreto solo con espacios' => [['enabled' => true, 'webhook_secret' => "  \t "], "  \t ", 401],
            'secreto nulo' => [['enabled' => true, 'webhook_secret' => null], '', 401],
            'secreto ausente' => [['enabled' => true], '', 401],
            'API deshabilitada con secreto vacío' => [['enabled' => false, 'webhook_secret' => ''], '', 400],
            'API deshabilitada con firma válida' => [['enabled' => false, 'webhook_secret' => self::SECRET], self::SECRET, 400],
            'configuración inexistente' => [[], '', 400],
            'firma incorrecta' => [['enabled' => true, 'webhook_secret' => self::SECRET], 'otra_clave', 401],
            'firma con clave vacía' => [['enabled' => true, 'webhook_secret' => self::SECRET], '', 401],
            'sin firma' => [['enabled' => true, 'webhook_secret' => self::SECRET], null, 401],
        ];
    }

    public function test_valid_signature_with_the_api_enabled_is_processed(): void
    {
        $this->configureDeuna(['enabled' => true, 'webhook_secret' => self::SECRET]);
        [$order, $payment] = $this->orderWithPayment(Payment::GATEWAY_DEUNA, Payment::METHOD_DEUNA);

        $this->sendPaidWebhook($order, self::SECRET)->assertOk();

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertSame(1, WebhookLog::query()->where('processed', true)->count());
    }

    public function test_rejection_is_logged_without_secrets_signature_or_payload(): void
    {
        $this->configureDeuna(['enabled' => true, 'webhook_secret' => self::SECRET]);
        [$order] = $this->orderWithPayment();
        $logged = [];
        Log::listen(function ($message) use (&$logged): void {
            $logged[] = $message->message.' '.json_encode($message->context);
        });

        $this->sendPaidWebhook($order, 'otra_clave')->assertUnauthorized();
        $this->configureDeuna(['enabled' => false, 'webhook_secret' => self::SECRET]);
        $this->sendPaidWebhook($order, self::SECRET)->assertStatus(400);

        $output = implode("\n", $logged);
        $this->assertStringContainsString('invalid_signature', $output);
        $this->assertStringContainsString('webhooks_disabled', $output);
        $this->assertStringNotContainsString(self::SECRET, $output);
        $this->assertStringNotContainsString(hash_hmac('sha256', $this->paidBody($order), 'otra_clave'), $output);
        $this->assertStringNotContainsString($order->reference, $output);
    }

    public function test_manual_qr_flow_works_with_the_api_disabled_and_without_secret(): void
    {
        $this->configureDeuna(['enabled' => false, 'webhook_secret' => '', 'qr_image_url' => '/images/deuna-qr.png']);
        config(['payment.enabled_methods' => ['transfer', 'deuna']]);
        $order = $this->makeOrder();

        $this->get(route('orders.payment.show', $order->reference))->assertOk()->assertSee('/images/deuna-qr.png', false);
        $this->post(route('orders.payment.process', $order->reference), ['payment_method' => 'deuna'])
            ->assertRedirect(route('orders.payment.show', $order->reference));

        $payment = $order->payments()->sole();
        $this->assertSame(Payment::GATEWAY_MANUAL, $payment->gateway);
        $this->assertSame(Payment::METHOD_DEUNA, $payment->payment_method);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function configureDeuna(array $config): void
    {
        config(['payment.deuna' => $config]);
    }

    private function assertUntouched(Order $order, Payment $payment): void
    {
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertSame(0, WebhookLog::query()->count());
        $this->assertSame(0, PaymentTransaction::query()->count());
        $this->assertSame(0, $order->statusHistories()->count());
    }

    private function sendPaidWebhook(Order $order, ?string $signingKey): TestResponse
    {
        $body = $this->paidBody($order);
        $server = ['CONTENT_TYPE' => 'application/json'];

        if ($signingKey !== null) {
            $server['HTTP_X_DEUNA_SIGNATURE'] = hash_hmac('sha256', $body, $signingKey);
        }

        return $this->call('POST', route('payment.webhook', 'deuna'), [], [], [], $server, $body);
    }

    private function paidBody(Order $order): string
    {
        return (string) json_encode([
            'id' => 'evt_forged',
            'type' => 'payment.completed',
            'status' => 'paid',
            'metadata' => ['order_reference' => $order->reference],
        ]);
    }

    /**
     * @return array{Order, Payment}
     */
    private function orderWithPayment(
        string $gateway = Payment::GATEWAY_MANUAL,
        string $method = Payment::METHOD_TRANSFER,
    ): array {
        $order = $this->makeOrder();

        return [$order, Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => $gateway,
            'payment_method' => $method,
            'amount' => $order->total,
            'status' => Payment::STATUS_PENDING,
        ])];
    }

    private function makeOrder(): Order
    {
        return $this->asOrderOwner(Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Webhook',
            'customer_email' => 'webhook@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]));
    }
}
