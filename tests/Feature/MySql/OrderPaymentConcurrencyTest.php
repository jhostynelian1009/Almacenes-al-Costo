<?php

namespace Tests\Feature\MySql;

use App\DTOs\PaymentResponse;
use App\Enums\UserRole;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\OrderStatusService;
use App\Services\Payments\PaymentService;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\ConcurrencyTestCase;

class OrderPaymentConcurrencyTest extends ConcurrencyTestCase
{
    private const STOCK = 10;

    private const QUANTITY = 3;

    private const OTHER_RESERVED = 4;

    private Order $order;

    private Payment $payment;

    private Inventory $inventory;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createScenario();
    }

    public function test_payment_initialization_waits_for_a_cancellation_and_is_rejected(): void
    {
        $results = $this->whileHolding(fn () => $this->cancel(), ['initialize']);

        $this->assertSame('rejected', $results[0]['outcome']);
        $this->assertCanceled();
        $this->assertSame(1, $this->order->payments()->count());
    }

    public function test_cancellation_waits_for_a_payment_initialization_and_keeps_it_pending(): void
    {
        $results = $this->whileHolding(
            fn () => app(PaymentService::class)
                ->initialize($this->order, Payment::GATEWAY_MANUAL, Payment::METHOD_TRANSFER),
            ['cancel'],
        );

        $this->assertSame('ok', $results[0]['outcome']);
        $this->assertCanceled();
        $this->assertSame(
            [Payment::STATUS_PENDING, Payment::STATUS_PENDING],
            $this->order->payments()->pluck('status')->all(),
        );
    }

    public function test_confirmation_waiting_for_a_cancellation_does_not_reactivate_the_order(): void
    {
        $results = $this->whileHolding(fn () => $this->cancel(), ['completed']);

        $this->assertSame('ok', $results[0]['outcome']);
        $this->assertCanceled();
        $this->assertSame(Payment::STATUS_PENDING, $this->payment->fresh()->status);
        $this->assertSame(1, $this->anomalies());
    }

    public function test_cancellation_waiting_for_a_confirmation_is_rejected(): void
    {
        $results = $this->whileHolding(fn () => $this->gatewayResult(PaymentResponse::completed('tx_1')), ['cancel']);

        $this->assertSame('rejected', $results[0]['outcome']);
        $this->assertPaid();
    }

    public function test_rejection_waiting_for_a_confirmation_does_not_use_a_stale_payment(): void
    {
        $results = $this->whileHolding(fn () => $this->gatewayResult(PaymentResponse::completed('tx_1')), ['failed']);

        $this->assertSame('ok', $results[0]['outcome']);
        $this->assertPaid();
        $this->assertSame(1, $this->anomalies());
    }

    public function test_confirmation_waiting_for_a_rejection_does_not_reactivate_the_order(): void
    {
        $results = $this->whileHolding(fn () => $this->gatewayResult(PaymentResponse::failed('No')), ['completed']);

        $this->assertSame('ok', $results[0]['outcome']);
        $this->assertCanceled();
        $this->assertSame(Payment::STATUS_FAILED, $this->payment->fresh()->status);
        $this->assertSame(1, $this->anomalies());
    }

    /**
     * @param  list<string>  $operations
     */
    #[DataProvider('races')]
    public function test_simultaneous_operations_leave_a_single_consistent_result(array $operations): void
    {
        // Every worker is queued on the order row before the lock is released.
        $results = $this->whileHolding(fn () => null, $operations);

        $this->assertNotContains('error', array_column($results, 'outcome'), (string) json_encode($results));

        if ($this->order->fresh()->status === Order::STATUS_PAID) {
            $this->assertContains('completed', $operations);
            $this->assertPaid();
        } else {
            $this->assertCanceled();
        }

        if ($operations === ['cancel', 'cancel']) {
            $this->assertEqualsCanonicalizing(['ok', 'rejected'], array_column($results, 'outcome'));
        }

        if (array_unique($operations) === ['completed']) {
            $this->assertPaid();
            $this->assertSame(0, $this->anomalies());
        }
    }

    /**
     * @return array<string, array{list<string>}>
     */
    public static function races(): array
    {
        return [
            'confirmación y rechazo' => [['completed', 'failed']],
            'cancelación y confirmación' => [['cancel', 'completed']],
            'cancelación y rechazo' => [['cancel', 'failed']],
            'cancelación duplicada' => [['cancel', 'cancel']],
            'confirmación duplicada' => [['completed', 'completed']],
            'todas a la vez' => [['initialize', 'cancel', 'completed', 'failed']],
        ];
    }

    /**
     * Run an operation while holding the order lock, with the workers already blocked on it.
     *
     * @param  list<string>  $operations
     * @return list<array{outcome: string, message?: string}>
     */
    private function whileHolding(callable $operation, array $operations): array
    {
        $arguments = ['order' => $this->order->id, 'payment' => $this->payment->id, 'admin' => $this->admin->id];

        return $this->runWhileLocked(
            fn () => Order::query()->whereKey($this->order->id)->lockForUpdate()->firstOrFail(),
            $operation,
            array_map(fn (string $name): array => [$name, $arguments], $operations),
        );
    }

    private function cancel(): void
    {
        app(OrderStatusService::class)->cancelPendingOrder($this->order, $this->admin, 'Cancelación concurrente');
    }

    private function gatewayResult(PaymentResponse $response): void
    {
        $service = app(PaymentService::class);
        (new ReflectionMethod($service, 'applyGatewayResult'))->invoke($service, $this->payment, $response);
    }

    private function assertCanceled(): void
    {
        $this->assertFinalState(Order::STATUS_CANCELED, self::STOCK, [InventoryMovement::TYPE_RELEASE]);
        $this->assertNotSame(Payment::STATUS_COMPLETED, $this->payment->fresh()->status);
    }

    private function assertPaid(): void
    {
        $this->assertFinalState(
            Order::STATUS_PAID,
            self::STOCK - self::QUANTITY,
            [InventoryMovement::TYPE_RELEASE, InventoryMovement::TYPE_EXIT],
        );
        $this->assertSame(Payment::STATUS_COMPLETED, $this->payment->fresh()->status);
    }

    /**
     * @param  list<string>  $movements
     */
    private function assertFinalState(string $status, int $stock, array $movements): void
    {
        $this->assertSame($status, $this->order->fresh()->status);
        $this->assertSame([$status], $this->order->statusHistories()->pluck('to_status')->all());

        $inventory = $this->inventory->fresh();
        $this->assertSame($stock, $inventory->stock);
        $this->assertSame(self::OTHER_RESERVED, $inventory->reserved_stock);
        $this->assertSame($movements, InventoryMovement::query()
            ->where('reference_type', 'order')
            ->where('reference_id', $this->order->id)
            ->where('type', '!=', InventoryMovement::TYPE_RESERVE)
            ->orderBy('id')
            ->pluck('type')
            ->all());
    }

    private function anomalies(): int
    {
        return $this->payment->transactions()->where('event_type', PaymentTransaction::EVENT_ERROR)->count();
    }

    private function createScenario(): void
    {
        $this->admin = User::factory()->create([
            'email' => Str::ulid().'@example.com',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
        $product = Product::factory()->create(['sku' => 'CONC-'.Str::ulid()]);
        $this->inventory = $product->inventory;
        $this->inventory->update(['stock' => self::STOCK]);

        $this->order = Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Concurrente',
            'customer_email' => 'concurrente@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]);
        $this->order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_sku' => $product->sku,
            'quantity' => self::QUANTITY,
            'unit_price' => '10.00',
            'subtotal' => '30.00',
        ]);
        $this->payment = Payment::query()->create([
            'order_id' => $this->order->id,
            'gateway' => Payment::GATEWAY_DEUNA,
            'payment_method' => Payment::METHOD_DEUNA,
            'amount' => '30.00',
            'status' => Payment::STATUS_PENDING,
        ]);

        $inventoryService = app(InventoryService::class);
        $inventoryService->reserve(
            $this->inventory, self::QUANTITY, referenceType: 'order', referenceId: $this->order->id,
        );
        // Reservation that belongs to someone else: a double release would consume it.
        $inventoryService->reserve($this->inventory, self::OTHER_RESERVED);
    }
}
