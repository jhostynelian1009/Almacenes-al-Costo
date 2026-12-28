<?php

namespace Tests\Support;

use App\Models\Order;
use App\Services\OrderAccessService;

/**
 * For tests that create orders directly instead of completing the checkout.
 */
trait GrantsOrderAccess
{
    protected function asOrderOwner(Order $order): Order
    {
        $this->withSession([]);
        app(OrderAccessService::class)->grantToSession($order);

        return $order;
    }
}
