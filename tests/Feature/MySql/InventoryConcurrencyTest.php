<?php

namespace Tests\Feature\MySql;

use App\Enums\UserRole;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\OrderStatusService;
use App\Services\ProductDeletionService;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConcurrencyCheckout;
use Tests\Support\ConcurrencyTestCase;

class InventoryConcurrencyTest extends ConcurrencyTestCase
{
    private User $admin;

    private Product $product;

    private Product $otherProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'email' => Str::ulid().'@example.com',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);
        $this->product = $this->makeProduct();
        $this->otherProduct = $this->makeProduct();
    }

    public function test_manual_release_sees_the_reservation_of_a_checkout_that_was_still_open(): void
    {
        app(InventoryService::class)->reserve($this->product->inventory, 3);

        // The worker starts its transaction before the checkout commits.
        $results = $this->whileLocked(
            fn () => ConcurrencyCheckout::place([$this->product->id => 3]),
            [$this->release(4)],
        );

        $this->assertOutcomes(['rejected'], $results);
        $this->assertBalances($this->product, 20, 6);
    }

    public function test_deletion_waits_for_an_open_checkout_and_is_rejected(): void
    {
        $results = $this->whileLocked(
            fn () => ConcurrencyCheckout::place([$this->product->id => 3]),
            [$this->deletion($this->product)],
        );

        $this->assertOutcomes(['rejected'], $results);
        $this->assertNotSoftDeleted($this->product);
        $this->assertBalances($this->product, 20, 3);
    }

    public function test_checkout_waiting_for_a_deletion_does_not_reserve_the_deleted_product(): void
    {
        $orders = Order::query()->count();

        $results = $this->whileLocked(
            fn () => app(ProductDeletionService::class)->delete($this->product),
            [$this->checkout([$this->product->id => 3])],
        );

        $this->assertOutcomes(['rejected'], $results);
        $this->assertSoftDeleted($this->product);
        $this->assertBalances($this->product, 20, 0);
        $this->assertSame($orders, Order::query()->count());
    }

    public function test_deletion_waiting_for_a_cancellation_succeeds_once_the_reservation_ends(): void
    {
        $order = ConcurrencyCheckout::place([$this->product->id => 3]);

        $results = $this->whileLocked(
            fn () => app(OrderStatusService::class)->cancelPendingOrder($order, $this->admin, 'Prueba'),
            [$this->deletion($this->product)],
        );

        $this->assertOutcomes(['ok'], $results);
        $this->assertSoftDeleted($this->product);
        $this->assertBalances($this->product, 20, 0);
    }

    public function test_simultaneous_releases_cancellations_and_settlement_only_touch_their_own_units(): void
    {
        $canceled = $this->placeOrder([$this->product->id => 3]);
        $settled = $this->placeOrder([$this->product->id => 2]);
        $pending = $this->placeOrder([$this->product->id => 4]);
        app(InventoryService::class)->reserve($this->product->inventory, 5);

        $results = $this->whileLocked(fn () => null, [
            $this->release(3),
            $this->release(3),
            ['cancel', ['order' => $canceled->id, 'admin' => $this->admin->id]],
            ['settle', ['order' => $settled->id]],
        ]);

        $this->assertNotContains('error', array_column($results, 'outcome'), (string) json_encode($results));
        $this->assertEqualsCanonicalizing(['ok', 'rejected'], [$results[0]['outcome'], $results[1]['outcome']]);
        $this->assertSame(['ok', 'ok'], [$results[2]['outcome'], $results[3]['outcome']]);
        // 4 units of the pending order plus the 2 manual ones left.
        $this->assertBalances($this->product, 18, 6);
        $this->assertSame([$canceled->id => 0, $settled->id => 0, $pending->id => 4], $this->orderBalances());
        $this->assertSame(3, $this->countMovements(InventoryMovement::TYPE_RELEASE));
        $this->assertSame(1, $this->countMovements(InventoryMovement::TYPE_EXIT));
    }

    public function test_the_same_manual_release_sent_twice_is_recorded_once(): void
    {
        $this->placeOrder([$this->product->id => 4]);
        app(InventoryService::class)->reserve($this->product->inventory, 3);
        $key = (string) Str::uuid();

        $results = $this->whileLocked(fn () => null, [$this->release(3, $key), $this->release(3, $key)]);

        $this->assertOutcomes(['ok', 'ok'], $results);
        $this->assertBalances($this->product, 20, 4);
        $this->assertSame(1, $this->countMovements(InventoryMovement::TYPE_RELEASE));
    }

    #[DataProvider('repetitions')]
    public function test_mixed_operations_over_two_products_finish_without_deadlocks(): void
    {
        $cart = [$this->product->id => 2, $this->otherProduct->id => 2];
        $order = $this->placeOrder($cart);
        app(InventoryService::class)->reserve($this->otherProduct->inventory, 1);

        $results = $this->whileLocked(fn () => null, [
            $this->checkout($cart),
            $this->checkout(array_reverse($cart, true)),
            ['cancel', ['order' => $order->id, 'admin' => $this->admin->id]],
            $this->deletion($this->product),
            $this->release(1),
        ]);

        $this->assertNotContains('error', array_column($results, 'outcome'), (string) json_encode($results));
        $this->assertSame('ok', $results[2]['outcome']);
        $this->assertSame('rejected', $results[4]['outcome']);

        $placed = count(array_keys(array_column(array_slice($results, 0, 2), 'outcome'), 'ok', true));
        $this->assertBalances($this->product, 20, 2 * $placed);
        $this->assertBalances($this->otherProduct, 20, 2 * $placed + 1);

        if ($results[3]['outcome'] === 'ok') {
            $this->assertSame(0, $placed);
            $this->assertSoftDeleted($this->product);
        } else {
            $this->assertNotSoftDeleted($this->product);
        }
    }

    /**
     * @return array<string, array{}>
     */
    public static function repetitions(): array
    {
        return ['1' => [], '2' => [], '3' => [], '4' => [], '5' => []];
    }

    /**
     * @param  list<array{string, array<string, mixed>}>  $operations
     * @return list<array{outcome: string, message?: string}>
     */
    private function whileLocked(callable $operation, array $operations): array
    {
        return $this->runWhileLocked(
            function (): void {
                Product::query()->whereKey($this->product->id)->lockForUpdate()->firstOrFail();
                $this->product->inventory()->lockForUpdate()->firstOrFail();
            },
            $operation,
            $operations,
        );
    }

    /**
     * @return array{string, array<string, mixed>}
     */
    private function release(int $quantity, ?string $key = null): array
    {
        return ['release', ['inventory' => $this->product->inventory->id, 'quantity' => $quantity, 'key' => $key ?? (string) Str::uuid()]];
    }

    /**
     * @return array{string, array<string, mixed>}
     */
    private function deletion(Product $product): array
    {
        return ['delete', ['product' => $product->id]];
    }

    /**
     * @param  array<int, int>  $cart
     * @return array{string, array<string, mixed>}
     */
    private function checkout(array $cart): array
    {
        return ['checkout', ['cart' => $cart]];
    }

    /**
     * @param  array<int, int>  $cart
     */
    private function placeOrder(array $cart): Order
    {
        session()->flush();

        return ConcurrencyCheckout::place($cart);
    }

    /**
     * @param  list<string>  $expected
     * @param  list<array{outcome: string, message?: string}>  $results
     */
    private function assertOutcomes(array $expected, array $results): void
    {
        $this->assertSame($expected, array_column($results, 'outcome'), (string) json_encode($results));
    }

    private function assertBalances(Product $product, int $stock, int $reserved): void
    {
        $inventory = $product->inventory->fresh();
        $this->assertSame([$stock, $reserved], [$inventory->stock, $inventory->reserved_stock]);
    }

    private function countMovements(string $type): int
    {
        return $this->product->inventory->movements()->where('type', $type)->count();
    }

    /**
     * @return array<int, int>
     */
    private function orderBalances(): array
    {
        return $this->product->inventory->movements()
            ->where('reference_type', 'order')
            ->selectRaw('reference_id, sum(reserved_delta) as balance')
            ->groupBy('reference_id')
            ->orderBy('reference_id')
            ->pluck('balance', 'reference_id')
            ->map(fn ($balance): int => (int) $balance)
            ->all();
    }

    private function makeProduct(): Product
    {
        $product = Product::factory()->create([
            'sku' => 'CONC-'.Str::ulid(),
            'is_active' => true,
            'price' => '10.00',
        ]);
        $product->inventory->update(['stock' => 20]);

        return $product;
    }
}
