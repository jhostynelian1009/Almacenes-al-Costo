<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Exceptions\InventoryOperationException;
use App\Exceptions\OrderOperationException;
use App\Jobs\ReleaseReservedStock;
use App\Jobs\UpdateInventoryOnPayment;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventoryReservationProtectionTest extends TestCase
{
    use RefreshDatabase;

    private Inventory $inventory;

    private InventoryService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(InventoryService::class);
        $this->inventory = Product::factory()->create()->inventory;
        $this->inventory->update(['stock' => 20]);
    }

    public function test_manual_release_cannot_consume_units_committed_to_orders(): void
    {
        $first = $this->orderReserving(3);
        $second = $this->orderReserving(4);

        foreach ([1, 3, 7] as $quantity) {
            $this->assertReleaseRejected($quantity);
        }

        $this->assertBalances(20, 7);

        $this->cancel($first);
        $this->assertBalances(20, 4);
        $this->cancel($second);
        $this->assertBalances(20, 0);
        $this->assertSame(4, $this->inventory->movements()->count());
    }

    public function test_manual_release_only_reaches_the_units_reserved_without_an_order(): void
    {
        $first = $this->orderReserving(3);
        $this->service->reserve($this->inventory, 5, 'Apartado en tienda');
        $second = $this->orderReserving(4);

        $this->service->release($this->inventory, 2, 'Parcial');
        $this->assertBalances(20, 10);
        $this->assertReleaseRejected(4);
        $this->service->release($this->inventory, 3, 'Resto');
        $this->assertReleaseRejected(1);

        $this->cancel($second);
        $this->assertBalances(20, 3);
        $this->cancel($first);
        $this->assertBalances(20, 0);
    }

    public function test_settled_and_released_orders_no_longer_count_as_committed(): void
    {
        $paid = $this->orderReserving(3);
        $rejected = $this->orderReserving(2);
        $pending = $this->orderReserving(4);
        $this->service->reserve($this->inventory, 1);

        (new UpdateInventoryOnPayment($paid))->handle($this->service);
        (new ReleaseReservedStock($rejected))->handle($this->service);
        $this->assertBalances(17, 5);

        $this->assertReleaseRejected(2);
        $this->service->release($this->inventory, 1);
        $this->cancel($pending);
        $this->assertBalances(17, 0);
    }

    public function test_release_never_exceeds_the_reserved_stock(): void
    {
        $this->service->reserve($this->inventory, 2);

        $this->assertReleaseRejected(3);
        $this->assertBalances(20, 2);
    }

    public function test_orders_do_not_consume_each_other_when_an_old_manual_release_left_a_deficit(): void
    {
        $first = $this->orderReserving(3);
        $second = $this->orderReserving(4);
        $this->recordLegacyRelease(3);

        try {
            $this->cancel($first);
            $this->fail('The cancellation should have been rejected.');
        } catch (OrderOperationException) {
            $this->assertSame(Order::STATUS_PENDING_PAYMENT, $first->fresh()->status);
        }

        foreach ([UpdateInventoryOnPayment::class, ReleaseReservedStock::class] as $job) {
            try {
                (new $job($first->fresh()))->handle($this->service);
                $this->fail("{$job} should have been rejected.");
            } catch (InventoryOperationException) {
                $this->assertBalances(20, 4);
            }
        }

        // Restoring the missing units by hand unblocks both orders.
        $this->service->reserve($this->inventory, 3, 'Corrección de reserva');
        $this->cancel($first);
        $this->assertBalances(20, 4);
        (new UpdateInventoryOnPayment($second))->handle($this->service);
        $this->assertBalances(16, 0);
    }

    public function test_repeated_manual_release_returns_the_same_movement(): void
    {
        $this->orderReserving(4);
        $this->service->reserve($this->inventory, 3);

        $movement = $this->service->release($this->inventory, 3, idempotencyKey: 'manual-1');
        $repeated = $this->service->release($this->inventory, 3, idempotencyKey: 'manual-1');

        $this->assertTrue($movement->is($repeated));
        $this->assertBalances(20, 4);
        $this->assertSame(1, $this->releases());
    }

    public function test_admin_receives_a_clear_message_when_the_units_belong_to_orders(): void
    {
        $this->orderReserving(3);
        $this->service->reserve($this->inventory, 1);
        $url = route('admin.inventory.movements.create', $this->inventory);

        $this->actingAs($this->admin())->from($url)
            ->post(route('admin.inventory.movements.store', $this->inventory), [
                'type' => InventoryMovement::TYPE_RELEASE,
                'quantity' => 2,
                'reason' => 'Prueba',
                'idempotency_key' => (string) Str::uuid(),
            ])
            ->assertRedirect($url)
            ->assertSessionHas('error', fn (string $message): bool => str_contains($message, 'pedidos')
                && str_contains($message, '1'));

        $this->assertBalances(20, 4);
    }

    private function assertReleaseRejected(int $quantity): void
    {
        $before = $this->inventory->fresh()->only(['stock', 'reserved_stock']);
        $movements = $this->inventory->movements()->count();

        try {
            $this->service->release($this->inventory, $quantity, 'Manual');
        } catch (InventoryOperationException) {
            $this->assertSame($before, $this->inventory->fresh()->only(['stock', 'reserved_stock']));
            $this->assertSame($movements, $this->inventory->movements()->count());

            return;
        }

        $this->fail("Releasing {$quantity} units should have been rejected.");
    }

    private function assertBalances(int $stock, int $reserved): void
    {
        $inventory = $this->inventory->fresh();
        $this->assertSame([$stock, $reserved], [$inventory->stock, $inventory->reserved_stock]);
    }

    private function releases(): int
    {
        return $this->inventory->movements()->where('type', InventoryMovement::TYPE_RELEASE)->count();
    }

    /**
     * Reproduce data written before manual releases were restricted.
     */
    private function recordLegacyRelease(int $quantity): void
    {
        $inventory = $this->inventory->fresh();
        DB::table('inventories')->where('id', $inventory->id)->decrement('reserved_stock', $quantity);
        $inventory->movements()->create([
            'type' => InventoryMovement::TYPE_RELEASE,
            'reserved_delta' => -$quantity,
            'stock_before' => $inventory->stock,
            'stock_after' => $inventory->stock,
            'reserved_before' => $inventory->reserved_stock,
            'reserved_after' => $inventory->reserved_stock - $quantity,
        ]);
    }

    private function cancel(Order $order): void
    {
        app(OrderStatusService::class)->cancelPendingOrder($order, $this->admin(), 'Prueba');
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
    }

    private function orderReserving(int $quantity): Order
    {
        $order = Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Reserva',
            'customer_email' => 'reserva@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]);
        $order->items()->create([
            'product_id' => $this->inventory->product_id,
            'product_name' => 'Producto',
            'product_sku' => 'SKU',
            'quantity' => $quantity,
            'unit_price' => '10.00',
            'subtotal' => '10.00',
        ]);
        $this->service->reserve($this->inventory, $quantity, referenceType: 'order', referenceId: $order->id);

        return $order;
    }
}
