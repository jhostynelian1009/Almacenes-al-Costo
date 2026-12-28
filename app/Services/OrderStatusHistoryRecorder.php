<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\User;

class OrderStatusHistoryRecorder
{
    /**
     * Persist an immutable order status transition entry.
     * Must be called inside the same database transaction that updates orders.status.
     */
    public function record(
        Order $order,
        ?string $fromStatus,
        string $toStatus,
        ?User $actor = null,
        ?string $reason = null,
    ): OrderStatusHistory {
        $normalizedReason = $reason === null ? null : trim($reason);

        if ($normalizedReason === '') {
            $normalizedReason = null;
        }

        return OrderStatusHistory::query()->create([
            'order_id' => $order->getKey(),
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'changed_by' => $actor?->getKey(),
            'reason' => $normalizedReason,
        ]);
    }
}
