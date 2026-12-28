<?php

namespace App\Services;

use App\Exceptions\InventoryOperationException;
use App\Exceptions\OrderOperationException;
use App\Jobs\ReleaseReservedStock;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrderStatusService
{
    /**
     * Explicit matrix of allowed operational transitions in EP-009.
     *
     * @var array<string, list<string>>
     */
    private const OPERATIONAL_TRANSITIONS = [
        Order::STATUS_APPROVED => [Order::STATUS_PREPARING],
        Order::STATUS_PAID => [Order::STATUS_PREPARING],
        Order::STATUS_PREPARING => [Order::STATUS_SHIPPED],
        Order::STATUS_SHIPPED => [Order::STATUS_DELIVERED],
    ];

    /**
     * Payment statuses that represent money effectively captured at some point.
     *
     * @var list<string>
     */
    private const CAPTURED_PAYMENT_STATUSES = [
        Payment::STATUS_COMPLETED,
        Payment::STATUS_REFUNDED,
    ];

    public function __construct(
        private readonly OrderStatusHistoryRecorder $statusHistoryRecorder,
        private readonly InventoryService $inventoryService,
    ) {}

    /**
     * @return list<string>
     */
    public function allowedNextStatuses(Order $order): array
    {
        return self::OPERATIONAL_TRANSITIONS[$order->status] ?? [];
    }

    /**
     * Transition an order through allowed operational fulfillment statuses atomically.
     *
     * @throws OrderOperationException
     */
    public function transition(
        Order $order,
        string $toStatus,
        ?User $actor = null,
        ?string $reason = null,
    ): Order {
        $lockedOrder = DB::transaction(function () use ($order, $toStatus, $actor, $reason): Order {
            $lockedOrder = Order::query()
                ->whereKey($order->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $fromStatus = $lockedOrder->status;
            $allowedTargets = self::OPERATIONAL_TRANSITIONS[$fromStatus] ?? [];

            if (! in_array($toStatus, $allowedTargets, true)) {
                throw OrderOperationException::invalidStatusTransition($fromStatus, $toStatus);
            }

            $lockedOrder->update(['status' => $toStatus]);

            $this->statusHistoryRecorder->record(
                $lockedOrder,
                $fromStatus,
                $toStatus,
                $actor,
                $reason,
            );

            return $lockedOrder;
        });

        $order->refresh();

        return $lockedOrder;
    }

    /**
     * Whether the loaded order can be offered for cancellation. The definitive check
     * is repeated on the locked records by cancelPendingOrder().
     */
    public function canBeCanceled(Order $order): bool
    {
        return $order->isPendingPayment() && ! $this->hasCapturedPayment($order->payments);
    }

    /**
     * Cancel an order pending payment and release its reservations atomically.
     * Pending payments are left untouched so a late capture can still be detected.
     *
     * @throws OrderOperationException
     */
    public function cancelPendingOrder(Order $order, User $actor, string $reason): Order
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw OrderOperationException::cancellationReasonRequired();
        }

        try {
            $lockedOrder = DB::transaction(function () use ($order, $actor, $reason): Order {
                // Same lock order as PaymentService: order, payments and then inventory.
                $lockedOrder = Order::query()
                    ->whereKey($order->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $lockedOrder->isPendingPayment()) {
                    throw OrderOperationException::notCancelable();
                }

                if ($this->hasCapturedPayment($lockedOrder->payments()->lockForUpdate()->get())) {
                    throw OrderOperationException::paymentAlreadyCaptured();
                }

                $this->releaseReservations($lockedOrder, $actor);

                $fromStatus = $lockedOrder->status;
                $lockedOrder->update(['status' => Order::STATUS_CANCELED]);
                $this->statusHistoryRecorder->record(
                    $lockedOrder,
                    $fromStatus,
                    Order::STATUS_CANCELED,
                    $actor,
                    $reason,
                );

                return $lockedOrder;
            });
        } catch (InventoryOperationException $exception) {
            Log::warning('Order cancellation reverted: reservations could not be released', [
                'order_reference' => $order->reference,
                'error' => $exception->getMessage(),
            ]);

            throw OrderOperationException::reservationNotReleasable($exception);
        }

        $order->refresh();

        return $lockedOrder;
    }

    /**
     * @param  Collection<int, Payment>  $payments
     */
    private function hasCapturedPayment(Collection $payments): bool
    {
        return $payments->whereIn('status', self::CAPTURED_PAYMENT_STATUSES)->isNotEmpty();
    }

    /**
     * Release the reservations through InventoryService, by ascending product like the
     * checkout does. Any inconsistency aborts the whole cancellation.
     */
    private function releaseReservations(Order $order, User $actor): void
    {
        $items = $order->items()->with('product.inventory')->get()->sortBy('product_id');

        foreach ($items as $item) {
            /** @var OrderItem $item */
            $inventory = $item->product?->inventory;

            if ($inventory === null || ! $this->reservationIsIntact($order, $inventory, $item->quantity)) {
                throw OrderOperationException::reservationNotReleasable();
            }

            $this->inventoryService->release(
                $inventory,
                $item->quantity,
                reason: "Liberación de reserva por cancelación administrativa {$order->reference}",
                actor: $actor,
                idempotencyKey: ReleaseReservedStock::idempotencyKey($order->reference, (int) $item->product_id),
                referenceType: 'order',
                referenceId: $order->id,
            );
        }
    }

    /**
     * The movements referenced to the order must still hold exactly the item quantity.
     */
    private function reservationIsIntact(Order $order, Inventory $inventory, int $quantity): bool
    {
        $reserved = InventoryMovement::query()
            ->where('inventory_id', $inventory->id)
            ->where('reference_type', 'order')
            ->where('reference_id', $order->id)
            ->sum('reserved_delta');

        return (int) $reserved === $quantity;
    }
}
