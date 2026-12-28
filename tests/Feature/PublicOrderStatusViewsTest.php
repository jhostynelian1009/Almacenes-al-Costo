<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GrantsOrderAccess;
use Tests\TestCase;

class PublicOrderStatusViewsTest extends TestCase
{
    use GrantsOrderAccess;
    use RefreshDatabase;

    private const PAYMENT_REFERENCE = 'DFREFERENCE01';

    private const CHECKOUT_ID = 'checkoutviews1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payment.enabled_methods' => ['transfer', 'deuna'],
            'payment.deuna.qr_image_url' => '/images/deuna-qr.png',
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

    /**
     * @return array<string, array{string, string}>
     */
    public static function statuses(): array
    {
        return [
            'pending_payment' => [Order::STATUS_PENDING_PAYMENT, 'Pendiente de pago'],
            'validating' => [Order::STATUS_VALIDATING, 'Comprobante en revisión'],
            'paid' => [Order::STATUS_PAID, 'Pago confirmado'],
            'approved' => [Order::STATUS_APPROVED, 'Pago aprobado'],
            'preparing' => [Order::STATUS_PREPARING, 'En preparación'],
            'shipped' => [Order::STATUS_SHIPPED, 'Enviado'],
            'delivered' => [Order::STATUS_DELIVERED, 'Entregado'],
            'canceled' => [Order::STATUS_CANCELED, 'Cancelado'],
        ];
    }

    #[DataProvider('statuses')]
    public function test_only_pending_orders_offer_payment(string $status): void
    {
        $order = $this->makeOrder($status);
        $response = $this->get(route('orders.payment.show', $order->reference));

        if ($status === Order::STATUS_PENDING_PAYMENT) {
            $response->assertOk()->assertSee('deuna-qr.png', false)->assertSee('value="transfer"', false);

            return;
        }

        $response->assertRedirect(route('orders.confirmation', $order->reference))->assertSessionHas('info');
        $this->post(route('orders.payment.process', $order->reference), ['payment_method' => 'transfer']);
        $this->assertSame(0, $order->payments()->count());
        $this->assertSame($status, $order->fresh()->status);
    }

    #[DataProvider('statuses')]
    public function test_confirmation_shows_the_real_status(string $status, string $label): void
    {
        $order = $this->makeOrder($status);
        $response = $this->get(route('orders.confirmation', $order->reference))->assertOk();

        $this->assertStatusPage($response, $status, $label);
        $this->assertSame(
            $status === Order::STATUS_PENDING_PAYMENT,
            str_contains((string) $response->getContent(), 'completar el pago'),
        );
    }

    #[DataProvider('statuses')]
    public function test_gateway_return_shows_the_real_status(string $status, string $label): void
    {
        $order = $this->makeOrder($status);
        $response = $this->get(route('payment.callback', [
            'gateway' => 'deuna',
            'order_reference' => $order->reference,
            'status' => 'completed',
        ]))->assertOk();

        $this->assertStatusPage($response, $status, $label);
        $response->assertDontSee('Intentar nuevamente')
            ->assertDontSee($order->customer_email)
            ->assertDontSee($order->customer_phone);
        $this->assertSame($status, $order->fresh()->status);
    }

    #[DataProvider('statuses')]
    public function test_card_form_is_only_rendered_for_pending_orders(string $status): void
    {
        $order = $this->makeOrder($status);
        $this->makeCardPayment($order);
        $response = $this->get(route('orders.payment.datafast.widget', [$order->reference, self::PAYMENT_REFERENCE]));

        if ($status === Order::STATUS_PENDING_PAYMENT) {
            $response->assertOk()->assertSee('paymentWidgets.js', false);
        } else {
            $response->assertRedirect(route('orders.confirmation', $order->reference));
        }
    }

    #[DataProvider('statuses')]
    public function test_card_result_reads_the_persisted_order(string $status, string $label): void
    {
        $order = $this->makeOrder($status);
        $payment = $this->makeCardPayment($order);
        $response = $this->cardResult($order, '000.000.000')->assertOk();

        if ($status === Order::STATUS_PENDING_PAYMENT) {
            $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
            $this->assertStatusPage($response, Order::STATUS_PAID, 'Pago confirmado');
            $response->assertDontSee('no se aplicó');

            return;
        }

        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
        $this->assertStatusPage($response, $status, $label);
        $response->assertSee('no se aplicó')->assertDontSee('Intentar nuevamente');
    }

    public function test_card_result_keeps_unverified_and_rejected_payments_apart(): void
    {
        $pending = $this->makeOrder();
        $this->makeCardPayment($pending);
        $this->cardResult($pending, '000.200.100')->assertOk()
            ->assertSee('verificacion', false)
            ->assertDontSee('Pago confirmado')
            ->assertDontSee('Intentar nuevamente');

        Payment::query()->delete();
        $rejected = $this->makeOrder();
        $this->makeCardPayment($rejected);
        $response = $this->cardResult($rejected, '800.100.100')->assertOk()->assertDontSee('Intentar nuevamente');
        $this->assertStatusPage($response, Order::STATUS_CANCELED, 'Cancelado');
    }

    public function test_unknown_order_in_the_gateway_return_reveals_nothing(): void
    {
        $this->get(route('payment.callback', ['gateway' => 'deuna', 'order_reference' => 'NO-EXISTE']))
            ->assertOk()
            ->assertSee('No podemos mostrar la información de este pedido.');
    }

    private function assertStatusPage(TestResponse $response, string $status, string $label): void
    {
        $response->assertSee($label);
        $this->assertSame(1, substr_count((string) $response->getContent(), '<h1'));

        foreach (self::statuses() as [$otherStatus, $otherLabel]) {
            if ($otherStatus !== $status) {
                $response->assertDontSee('>'.$otherLabel.'<', false);
            }
        }

        if ($status !== Order::STATUS_PENDING_PAYMENT) {
            $response->assertDontSee('Pendiente de pago')->assertDontSee('Pago en proceso');
        }

        if ($status === Order::STATUS_CANCELED) {
            $response->assertDontSee('Pago confirmado')->assertDontSee('/pago"', false);
        }
    }

    private function cardResult(Order $order, string $code): TestResponse
    {
        Http::swap(new Factory);
        Http::fake(['https://datafast.test/*' => Http::response([
            'id' => 'provider-id',
            'result' => ['code' => $code],
            'merchantTransactionId' => self::PAYMENT_REFERENCE,
            'amount' => '30.00',
            'currency' => 'USD',
        ])]);

        return $this->get(route('orders.payment.datafast.result', [$order->reference, self::PAYMENT_REFERENCE])
            .'?resourcePath='.urlencode('/v1/checkouts/'.self::CHECKOUT_ID.'/payment'));
    }

    private function makeCardPayment(Order $order): Payment
    {
        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => Payment::GATEWAY_DATAFAST,
            'payment_method' => Payment::METHOD_CARD,
            'amount' => $order->total,
            'currency' => 'USD',
            'status' => Payment::STATUS_PENDING,
            'transaction_id' => self::PAYMENT_REFERENCE,
        ]);
        $payment->transactions()->create([
            'event_type' => PaymentTransaction::EVENT_RESPONSE,
            'payload' => ['checkout_id' => self::CHECKOUT_ID],
        ]);

        return $payment;
    }

    private function makeOrder(string $status = Order::STATUS_PENDING_PAYMENT): Order
    {
        return $this->asOrderOwner(Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Vistas',
            'customer_email' => 'vistas@example.com',
            'customer_phone' => '0987654321',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => $status,
        ]));
    }
}
