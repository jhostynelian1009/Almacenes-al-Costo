<?php

namespace App\Services;

use App\Models\Order;
use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * Decides who may use the public pages of an order: the account that placed it or, for
 * guests, the session of the browser where the checkout was completed.
 */
class OrderAccessService
{
    public const SESSION_KEY = 'orders.guest_access';

    public function __construct(private readonly Session $session) {}

    /**
     * Must only be called with the order that this session has just placed, or whose email
     * address it has just verified through OrderRecoveryService.
     */
    public function grantToSession(Order $order): void
    {
        if ($order->user_id === null && ! $this->isGranted($order)) {
            $this->session->push(self::SESSION_KEY, $order->reference);
        }
    }

    public function allows(Order $order, ?User $user): bool
    {
        if ($order->user_id !== null) {
            return $user !== null && (int) $order->user_id === (int) $user->getKey();
        }

        return $this->isGranted($order);
    }

    private function isGranted(Order $order): bool
    {
        return in_array($order->reference, (array) $this->session->get(self::SESSION_KEY, []), true);
    }
}
