<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\OrderStatusService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProductDeletionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private Inventory $inventory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => UserRole::Admin, 'is_active' => true]);
        $this->product = Product::factory()->create(['name' => 'Nombre original']);
        $this->inventory = $this->product->inventory;
        $this->inventory->update(['stock' => 10]);
    }

    public function test_product_reserved_by_an_order_is_deleted_only_after_the_reservation_ends(): void
    {
        $order = $this->orderReserving(3);
        $snapshot = $order->items()->sole()->getAttributes();

        $this->assertDeletionRejected();
        $this->assertSame([10, 3], $this->balances());

        app(OrderStatusService::class)->cancelPendingOrder($order, $this->admin, 'Prueba');
        $this->assertDeleted();

        $this->assertSame($snapshot, $order->items()->sole()->getAttributes());
        $this->assertSame([10, 0], $this->balances());
    }

    public function test_product_with_a_manual_reservation_cannot_be_deleted(): void
    {
        app(InventoryService::class)->reserve($this->inventory, 1);
        $this->assertDeletionRejected();

        app(InventoryService::class)->release($this->inventory, 1);
        $this->assertDeleted();
    }

    public function test_order_commitment_protects_the_product_even_when_the_balance_was_consumed(): void
    {
        $this->orderReserving(3);
        DB::table('inventories')->where('id', $this->inventory->id)->update(['reserved_stock' => 0]);

        $this->assertDeletionRejected();
    }

    public function test_product_without_reservations_or_inventory_can_be_deleted(): void
    {
        $this->assertDeleted();

        $this->product = Product::factory()->create();
        $this->product->inventory()->delete();
        $this->assertDeleted();
    }

    private function assertDeletionRejected(): void
    {
        $this->actingAs($this->admin)
            ->followingRedirects()
            ->delete(route('admin.products.destroy', $this->product))
            ->assertOk()
            ->assertSee('No se puede eliminar el producto porque tiene unidades reservadas');

        $this->assertNotSoftDeleted($this->product);
    }

    private function assertDeleted(): void
    {
        $this->actingAs($this->admin)
            ->delete(route('admin.products.destroy', $this->product))
            ->assertRedirect(route('admin.products.index'))
            ->assertSessionHas('success', 'Producto eliminado correctamente.');

        $this->assertSoftDeleted($this->product);
    }

    /**
     * @return array{int, int}
     */
    private function balances(): array
    {
        $inventory = $this->inventory->fresh();

        return [$inventory->stock, $inventory->reserved_stock];
    }

    private function orderReserving(int $quantity): Order
    {
        $order = Order::query()->create([
            'reference' => (string) Str::ulid(),
            'checkout_idempotency_key' => (string) Str::ulid(),
            'customer_name' => 'Cliente Producto',
            'customer_email' => 'producto@example.com',
            'customer_phone' => '0999999999',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
            'subtotal' => '30.00',
            'shipping_cost' => '0.00',
            'total' => '30.00',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]);
        $order->items()->create([
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
            'product_sku' => $this->product->sku,
            'quantity' => $quantity,
            'unit_price' => '10.00',
            'subtotal' => '30.00',
        ]);
        app(InventoryService::class)->reserve(
            $this->inventory, $quantity, referenceType: 'order', referenceId: $order->id,
        );

        return $order;
    }
}
