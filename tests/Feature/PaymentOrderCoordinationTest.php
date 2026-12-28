<?php

namespace Tests\Feature;

use App\Events\PaymentCompleted;
use App\Events\PaymentFailed;
use App\Events\PaymentInitiated;
use App\Exceptions\PaymentOperationException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Services\Payments\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentOrderCoordinationTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'test_webhook_secret_value';

    protected function setUp(): void
    {
        parent::setUp();

        config(['payment.deuna.enabled' => true, 'payment.deuna.webhook_secret' => self::WEBHOOK_SECRET]);
    }

    public function test_late_gateway_results_never_overwrite_orders_that_left_pending_payment(): void
    {
        Event::fake([PaymentCompleted::class, PaymentFailed::class]);

        foreach ([
            Order::STATUS_VALIDATING,
            Order::STATUS_APPROVED,
            Order::STATUS_PAID,
            Order::STATUS_PREPARING,
            Order::STATUS_SHIPPED,
            Order::STATUS_DELIVERED,
        ] as $status) {
            foreach (['paid', 'failed'] as $result) {
                $order = $this->makeOrder($status);
                $payment = $this->makePayment($order);

                $this->sendWebhook($order, $result, "evt_{$status}_{$result}");

                $this->assertSame($status, $order->fresh()->status, "{$status} / {$result}");
                $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
                $this->assertCount(0, $order->statusHistories()->get());

                $anomaly = $this->anomalies($payment)->sole()->payload;
                $this->assertSame('gateway_result_incompatible_with_order_status', $anomaly['reason']);
                $this->assertSame($status, $anomaly['order_status']);
                $this->assertSame($result === 'paid' ? 'completed' : 'failed', $anomaly['response_status']);
            }
        }

        Event::assertNotDispatched(PaymentCompleted::class);
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function test_canceled_order_ignores_late_results_and_records_only_captured_money_as_anomaly(): void
    {
        Event::fake([PaymentCompleted::class, PaymentFailed::class]);

        $order = $this->makeOrder(Order::STATUS_CANCELED);
        $payment = $this->makePayment($order);

        $this->sendWebhook($order, 'failed', 'evt_canceled_failed');
        $this->assertCount(0, $this->anomalies($payment));

        $this->sendWebhook($order, 'paid', 'evt_canceled_paid');
        $this->sendWebhook($order, 'paid', 'evt_canceled_paid_again');

        $this->assertSame(
            'late_completed_notification_on_canceled_order',
            $this->anomalies($payment)->sole()->payload['reason'],
        );
        $this->assertSame(Order::STATUS_CANCELED, $order->fresh()->status);
        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentCompleted::class);
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function test_repeated_confirmations_are_idempotent_and_a_later_rejection_is_an_anomaly(): void
    {
        Event::fake([PaymentCompleted::class, PaymentFailed::class]);

        $order = $this->makeOrder();
        $payment = $this->makePayment($order);

        $this->sendWebhook($order, 'paid', 'evt_ok');
        $this->sendWebhook($order, 'paid', 'evt_ok');
        $this->sendWebhook($order, 'paid', 'evt_ok_other_id');
        $this->assertCount(0, $this->anomalies($payment));

        $this->sendWebhook($order, 'failed', 'evt_contradiction');

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        $this->assertSame(Payment::STATUS_COMPLETED, $payment->fresh()->status);
        $this->assertCount(1, $order->statusHistories()->get());
        $this->assertCount(1, $this->anomalies($payment));
        Event::assertDispatchedTimes(PaymentCompleted::class, 1);
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function test_initialize_uses_the_current_order_status_instead_of_the_loaded_one(): void
    {
        Event::fake([PaymentInitiated::class]);

        $staleOrder = $this->makeOrder();
        Order::query()->whereKey($staleOrder->id)->update(['status' => Order::STATUS_CANCELED]);
        $this->assertTrue($staleOrder->isPayable());

        try {
            app(PaymentService::class)->initialize($staleOrder, Payment::GATEWAY_MANUAL, Payment::METHOD_TRANSFER);
            $this->fail('Expected PaymentOperationException was not thrown.');
        } catch (PaymentOperationException) {
            // Expected
        }

        $this->assertSame(0, Payment::query()->count());
        Event::assertNotDispatched(PaymentInitiated::class);
    }

    private function anomalies(Payment $payment)
    {
        return $payment->transactions()->where('event_type', PaymentTransaction::EVENT_ERROR)->get();
    }

    private function sendWebhook(Order $order, string $status, string $eventId): void
    {
        $body = (string) json_encode([
            'id' => $eventId,
            'type' => 'payment.result',
            'status' => $status,
            'transaction_id' => 'deuna_tx_'.$order->id,
            'metadata' => ['order_reference' => $order->reference],
        ]);

        $this->call('POST', route('payment.webhook', 'deuna'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_DEUNA_SIGNATURE' => hash_hmac('sha256', $body, self::WEBHOOK_SECRET),
        ], $body)->assertOk();
    }

    private function makePayment(Order $order): Payment
    {
        return Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => Payment::GATEWAY_DEUNA,
            'payment_method' => Payment::METHOD_DEUNA,
            'amount' => $order->total,
            'status' => Payment::STATUS_PENDING,
        ]);
    }

    private function makeOrder(string $status = Order::STATUS_PENDING_PAYMENT): Order
    {
        return Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Coordinacion',
            'customer_email' => 'coordinacion@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => $status,
        ]);
    }
}
