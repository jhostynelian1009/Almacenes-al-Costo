<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Events\PaymentFailed;
use App\Exceptions\InventoryOperationException;
use App\Exceptions\OrderOperationException;
use App\Http\Requests\Admin\IndexOrderRequest;
use App\Jobs\ReleaseReservedStock;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class OrderCancellationTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Cliente solicitó anular el pedido';

    public function test_unauthorized_users_cannot_cancel_orders(): void
    {
        $order = $this->makeOrder();
        $url = route('admin.orders.cancel', $order->id);

        $this->post($url, ['reason' => self::REASON])->assertRedirect(route('login'));

        $employee = User::factory()->create(['role' => UserRole::Employee, 'is_active' => true]);
        $this->actingAs($employee)->post($url, ['reason' => self::REASON])->assertForbidden();

        $inactiveAdmin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => false]);
        $this->actingAs($inactiveAdmin)->post($url, ['reason' => self::REASON])->assertRedirect(route('login'));

        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
    }

    public function test_nonexistent_order_returns_404(): void
    {
        $this->actingAs($this->makeAdmin())
            ->post(route('admin.orders.cancel', 999999), ['reason' => self::REASON])
            ->assertNotFound();
    }

    public function test_reason_is_required_and_limited(): void
    {
        $order = $this->makeOrder();
        $admin = $this->makeAdmin();

        foreach ([[], ['cancel_reason' => 'x'], ['reason' => '   '], ['reason' => ['x']], ['reason' => str_repeat('a', 501)]] as $payload) {
            $this->actingAs($admin)
                ->from(route('admin.orders.show', $order->id))
                ->post(route('admin.orders.cancel', $order->id), $payload)
                ->assertRedirect(route('admin.orders.show', $order->id))
                ->assertSessionHasErrors(['reason']);
        }

        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
        $this->assertCount(0, $order->statusHistories()->get());

        $this->expectException(OrderOperationException::class);
        app(OrderStatusService::class)->cancelPendingOrder($order, $admin, '  ');
    }

    public function test_order_page_still_renders_after_the_reason_is_sent_as_a_list(): void
    {
        $order = $this->makeOrder();
        $show = route('admin.orders.show', $order->id);

        $this->actingAs($this->makeAdmin())
            ->from($show)
            ->post(route('admin.orders.cancel', $order->id), ['reason' => ['x']])
            ->assertRedirect($show)
            ->assertSessionHasErrors('reason');

        $this->get($show)->assertOk()->assertSee('order-cancel-error', false);
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
    }

    public function test_admin_cancels_pending_order_releasing_every_reservation_and_recording_history(): void
    {
        Event::fake([PaymentFailed::class]);

        $admin = $this->makeAdmin();
        $order = $this->makeOrder();
        $first = $this->reserveItem($order, stock: 10, quantity: 3);
        $second = $this->reserveItem($order, stock: 5, quantity: 5);
        $payment = $this->makePayment($order, Payment::STATUS_PENDING);

        $otherOrder = $this->makeOrder();
        $this->reserveItem($otherOrder, stock: 10, quantity: 2, inventory: $first);

        $this->actingAs($admin)
            ->post(route('admin.orders.cancel', $order->id), ['reason' => '  '.self::REASON.'  '])
            ->assertRedirect(route('admin.orders.show', $order->id))
            ->assertSessionHas('success');

        $this->assertSame(Order::STATUS_CANCELED, $order->fresh()->status);
        $this->assertSame([10, 2], $this->balances($first));
        $this->assertSame([5, 0], $this->balances($second));

        $history = $order->statusHistories()->sole();
        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $history->from_status);
        $this->assertSame(Order::STATUS_CANCELED, $history->to_status);
        $this->assertSame($admin->id, $history->changed_by);
        $this->assertSame(self::REASON, $history->reason);

        $releases = $this->releases($order);
        $this->assertCount(2, $releases);
        $this->assertSame([$admin->id], $releases->pluck('created_by')->unique()->values()->all());

        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
        Event::assertNotDispatched(PaymentFailed::class);
    }

    public function test_only_pending_payment_orders_can_be_canceled(): void
    {
        $admin = $this->makeAdmin();

        foreach ([
            Order::STATUS_VALIDATING,
            Order::STATUS_PAID,
            Order::STATUS_APPROVED,
            Order::STATUS_PREPARING,
            Order::STATUS_SHIPPED,
            Order::STATUS_DELIVERED,
            Order::STATUS_CANCELED,
        ] as $status) {
            $order = $this->makeOrder($status);
            $inventory = $this->reserveItem($order, stock: 4, quantity: 2);

            $this->actingAs($admin)
                ->from(route('admin.orders.show', $order->id))
                ->post(route('admin.orders.cancel', $order->id), ['reason' => self::REASON])
                ->assertRedirect(route('admin.orders.show', $order->id))
                ->assertSessionHas('error');

            $this->assertUntouched($order, $inventory, [4, 2], $status);
        }
    }

    public function test_orders_with_captured_money_cannot_be_canceled(): void
    {
        foreach ([Payment::STATUS_COMPLETED, Payment::STATUS_REFUNDED] as $status) {
            $order = $this->makeOrder();
            $inventory = $this->reserveItem($order, stock: 4, quantity: 2);
            $this->makePayment($order, $status);
            $this->makePayment($order, Payment::STATUS_PENDING);

            $this->assertCancellationRejected($order);
            $this->assertUntouched($order, $inventory, [4, 2]);
        }
    }

    public function test_repeated_cancellation_does_not_release_or_record_twice(): void
    {
        $order = $this->makeOrder();
        $inventory = $this->reserveItem($order, stock: 10, quantity: 3);
        $this->reserveItem($this->makeOrder(), stock: 10, quantity: 4, inventory: $inventory);

        app(OrderStatusService::class)->cancelPendingOrder($order, $this->makeAdmin(), self::REASON);
        $this->assertCancellationRejected($order);

        $this->assertSame([10, 4], $this->balances($inventory));
        $this->assertCount(1, $this->releases($order));
        $this->assertCount(1, $order->statusHistories()->get());
    }

    public function test_release_job_cannot_release_again_after_a_cancellation(): void
    {
        $order = $this->makeOrder();
        $inventory = $this->reserveItem($order, stock: 10, quantity: 3);
        $this->reserveItem($this->makeOrder(), stock: 10, quantity: 4, inventory: $inventory);

        app(OrderStatusService::class)->cancelPendingOrder($order, $this->makeAdmin(), self::REASON);

        try {
            (new ReleaseReservedStock($order->fresh()))->handle(app(InventoryService::class));
            $this->fail('The duplicated release should have been rejected.');
        } catch (InventoryOperationException) {
            // Expected: the idempotency key already belongs to the cancellation.
        }

        $this->assertSame([10, 4], $this->balances($inventory));
        $this->assertCount(1, $this->releases($order));
    }

    public function test_cancellation_is_rejected_when_the_reservation_was_already_released(): void
    {
        $order = $this->makeOrder();
        $inventory = $this->reserveItem($order, stock: 10, quantity: 3);
        $this->reserveItem($this->makeOrder(), stock: 10, quantity: 4, inventory: $inventory);

        app(InventoryService::class)->release(
            $inventory, 3, idempotencyKey: 'otra-clave', referenceType: 'order', referenceId: $order->id,
        );

        $this->assertCancellationRejected($order);
        $this->assertUntouched($order, $inventory, [10, 4]);
    }

    public function test_insufficient_reservation_reverts_the_items_already_released(): void
    {
        $order = $this->makeOrder();
        $first = $this->reserveItem($order, stock: 10, quantity: 3);
        $second = $this->reserveItem($order, stock: 5, quantity: 5);

        // Balance left by a manual release recorded before they were restricted.
        DB::table('inventories')->where('id', $second->id)->update(['reserved_stock' => 4]);

        $this->assertCancellationRejected($order);

        $this->assertUntouched($order, $first, [10, 3]);
        $this->assertSame([5, 4], $this->balances($second));
        $this->assertCount(0, $this->releases($order));
    }

    public function test_deleted_or_missing_products_revert_the_cancellation(): void
    {
        $deletedOrder = $this->makeOrder();
        $first = $this->reserveItem($deletedOrder, stock: 10, quantity: 3);
        $deleted = $this->reserveItem($deletedOrder, stock: 5, quantity: 2);
        $deleted->product->delete();

        $this->assertCancellationRejected($deletedOrder);
        $this->assertUntouched($deletedOrder, $first, [10, 3]);
        $this->assertSame([5, 2], $this->balances($deleted));

        $missingOrder = $this->makeOrder();
        $inventory = $this->reserveItem($missingOrder, stock: 10, quantity: 3);
        $missingOrder->items()->update(['product_id' => null]);

        $this->assertCancellationRejected($missingOrder);
        $this->assertUntouched($missingOrder, $inventory, [10, 3]);
    }

    public function test_cancellation_is_atomic_when_history_insertion_fails(): void
    {
        $order = $this->makeOrder();
        $inventory = $this->reserveItem($order, stock: 10, quantity: 3);

        $eventName = 'eloquent.creating: '.OrderStatusHistory::class;
        Event::listen($eventName, function (): void {
            throw new RuntimeException('Simulated history failure');
        });

        try {
            app(OrderStatusService::class)->cancelPendingOrder($order, $this->makeAdmin(), self::REASON);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated history failure', $exception->getMessage());
        } finally {
            Event::forget($eventName);
        }

        $this->assertUntouched($order, $inventory, [10, 3]);
        $this->assertCount(0, $this->releases($order));
    }

    public function test_status_update_endpoint_cannot_cancel(): void
    {
        $order = $this->makeOrder();

        $this->actingAs($this->makeAdmin())
            ->patch(route('admin.orders.status.update', $order->id), ['status' => Order::STATUS_CANCELED, 'reason' => 'x'])
            ->assertSessionHasErrors(['status']);

        $this->assertSame(Order::STATUS_PENDING_PAYMENT, $order->fresh()->status);
    }

    public function test_show_view_renders_cancellation_form_only_when_pending_and_without_captured_money(): void
    {
        $admin = $this->makeAdmin();
        $order = $this->makeOrder();
        $action = route('admin.orders.cancel', $order->id);

        $this->actingAs($admin)->get(route('admin.orders.show', $order->id))
            ->assertOk()
            ->assertSee('action="'.$action.'"', false)
            ->assertSee('for="order-cancel-reason"', false)
            ->assertSee('id="order-cancel-reason"', false);

        $this->actingAs($admin)
            ->from(route('admin.orders.show', $order->id))
            ->followingRedirects()
            ->post($action, ['reason' => ''])
            ->assertSee('Debe indicar el motivo de la cancelación.')
            ->assertSee('aria-describedby="order-cancel-help  order-cancel-error "', false);

        $this->makePayment($order, Payment::STATUS_COMPLETED);
        $this->actingAs($admin)->get(route('admin.orders.show', $order->id))
            ->assertOk()
            ->assertDontSee('order-cancel-reason', false);

        foreach (array_diff(IndexOrderRequest::STATUSES, [Order::STATUS_PENDING_PAYMENT]) as $status) {
            $this->actingAs($admin)->get(route('admin.orders.show', $this->makeOrder($status)->id))
                ->assertOk()
                ->assertDontSee('order-cancel-reason', false);
        }
    }

    private function assertCancellationRejected(Order $order): void
    {
        try {
            app(OrderStatusService::class)->cancelPendingOrder($order, $this->makeAdmin(), self::REASON);
        } catch (OrderOperationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected OrderOperationException was not thrown.');
    }

    /**
     * @param  array{int, int}  $balances
     */
    private function assertUntouched(
        Order $order,
        Inventory $inventory,
        array $balances,
        string $status = Order::STATUS_PENDING_PAYMENT,
    ): void {
        $this->assertSame($status, $order->fresh()->status);
        $this->assertSame($balances, $this->balances($inventory));
        $this->assertCount(0, $order->statusHistories()->get());
    }

    /**
     * @return array{int, int}
     */
    private function balances(Inventory $inventory): array
    {
        $fresh = $inventory->fresh();

        return [$fresh->stock, $fresh->reserved_stock];
    }

    private function releases(Order $order)
    {
        return InventoryMovement::query()
            ->where('type', InventoryMovement::TYPE_RELEASE)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->get();
    }

    private function reserveItem(Order $order, int $stock, int $quantity, ?Inventory $inventory = null): Inventory
    {
        if ($inventory === null) {
            $inventory = Product::factory()->create()->inventory;
            $inventory->update(['stock' => $stock]);
        }

        $order->items()->create([
            'product_id' => $inventory->product_id,
            'product_name' => $inventory->product->name,
            'product_sku' => $inventory->product->sku,
            'quantity' => $quantity,
            'unit_price' => '10.00',
            'subtotal' => '10.00',
        ]);
        app(InventoryService::class)->reserve(
            $inventory,
            $quantity,
            idempotencyKey: "order:{$order->reference}:product:{$inventory->product_id}:reserve",
            referenceType: 'order',
            referenceId: $order->id,
        );

        return $inventory;
    }

    private function makePayment(Order $order, string $status): Payment
    {
        return Payment::query()->create([
            'order_id' => $order->id,
            'gateway' => Payment::GATEWAY_MANUAL,
            'payment_method' => Payment::METHOD_TRANSFER,
            'amount' => $order->total,
            'status' => $status,
        ]);
    }

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    }

    private function makeOrder(string $status = Order::STATUS_PENDING_PAYMENT): Order
    {
        return Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Cancelacion',
            'customer_email' => 'cancelacion@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => $status,
        ]);
    }
}
