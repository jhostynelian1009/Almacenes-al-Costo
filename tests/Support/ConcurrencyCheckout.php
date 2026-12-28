<?php

namespace Tests\Support;

use App\Models\Order;
use App\Models\Product;
use App\Services\CartService;
use App\Services\CheckoutService;

/**
 * Places an order through the real cart and checkout services.
 */
class ConcurrencyCheckout
{
    /**
     * @param  array<int, int>  $cart  Quantity by product id.
     */
    public static function place(array $cart): Order
    {
        foreach ($cart as $productId => $quantity) {
            app(CartService::class)->add(Product::query()->findOrFail($productId), $quantity);
        }

        $checkout = app(CheckoutService::class);
        $checkout->storeCheckoutData([
            'customer_name' => 'Cliente Concurrente',
            'customer_email' => 'concurrente@example.com',
            'customer_phone' => '0991234567',
            'customer_identification' => '0912345678',
            'billing_province' => 'Guayas',
            'billing_city' => 'Guayaquil',
            'billing_address' => 'Calle 1',
            'delivery_method' => Order::DELIVERY_STORE_PICKUP,
        ]);

        return $checkout->placeOrder();
    }
}
