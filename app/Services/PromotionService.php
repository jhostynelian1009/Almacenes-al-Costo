<?php

namespace App\Services;

use App\Exceptions\PromotionOperationException;
use App\Models\Order;
use App\Models\Promotion;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

class PromotionService
{
    /**
     * Validate a coupon and calculate its discount over the products subtotal, without
     * shipping. It reserves nothing: the coupon is used when an order is linked to it.
     *
     * To place an order, lock the coupon inside its transaction and before any other read:
     * the uses are then counted after the simultaneous purchases have finished.
     *
     * @return array{promotion: Promotion, discount: string}
     *
     * @throws PromotionOperationException
     */
    public function quote(string $code, string $subtotal, bool $lock = false): array
    {
        $promotion = Promotion::query()
            ->where('code', Promotion::normalizeCode($code))
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->first();

        if ($promotion === null || ! $promotion->is_active || $promotion->starts_at?->isFuture()) {
            throw PromotionOperationException::invalid();
        }

        if ($promotion->ends_at !== null && $promotion->ends_at->lt(now()->startOfSecond())) {
            throw PromotionOperationException::expired();
        }

        if ($promotion->max_uses !== null && $this->uses($promotion) >= $promotion->max_uses) {
            throw PromotionOperationException::exhausted();
        }

        $discount = $this->discount($promotion, $subtotal);

        if (bccomp($discount, $subtotal, 2) >= 0) {
            throw PromotionOperationException::nothingLeftToPay();
        }

        return ['promotion' => $promotion, 'discount' => $discount];
    }

    /**
     * Uses are counted from the orders, so canceling one gives its use back by itself.
     */
    private function uses(Promotion $promotion): int
    {
        return $promotion->orders()->where('status', '!=', Order::STATUS_CANCELED)->count();
    }

    private function discount(Promotion $promotion, string $subtotal): string
    {
        if ($promotion->type === Promotion::TYPE_FIXED) {
            return Money::normalize($promotion->value);
        }

        // Exact product of two amounts with two decimals, rounded half up to cents.
        $exact = bcdiv(bcmul($subtotal, (string) $promotion->value, 4), '100', 6);

        return bcadd($exact, '0.005', 2);
    }
}
