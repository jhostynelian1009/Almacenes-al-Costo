<?php

namespace App\Services;

use App\Exceptions\ProductDeletionException;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

class ProductDeletionService
{
    /**
     * Soft delete a product that nobody has reserved. It locks the product and then its
     * inventory, the same order used by InventoryService and the checkout.
     *
     * @throws ProductDeletionException
     */
    public function delete(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            $lockedProduct = Product::query()
                ->whereKey($product->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $inventory = $lockedProduct->inventory()->lockForUpdate()->first();

            if ($inventory !== null
                && ($inventory->reserved_stock > 0 || $inventory->lockedOrderReservations()->isNotEmpty())) {
                throw ProductDeletionException::hasActiveReservations();
            }

            $lockedProduct->delete();
        });
    }
}
