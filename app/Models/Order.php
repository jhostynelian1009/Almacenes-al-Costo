<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    public const STATUS_PENDING_PAYMENT = 'pending_payment';

    public const STATUS_VALIDATING = 'validating';

    public const STATUS_PAID = 'paid';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_PREPARING = 'preparing';

    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_CANCELED = 'canceled';

    /** Statuses of an order whose payment is confirmed. */
    public const SOLD_STATUSES = [
        self::STATUS_PAID,
        self::STATUS_APPROVED,
        self::STATUS_PREPARING,
        self::STATUS_SHIPPED,
        self::STATUS_DELIVERED,
    ];

    public const DELIVERY_STORE_PICKUP = 'store_pickup';

    public const DELIVERY_HOME = 'home_delivery';

    protected $fillable = [
        'user_id',
        'promotion_id',
        'reference',
        'checkout_idempotency_key',
        'customer_name',
        'customer_email',
        'customer_phone',
        'customer_identification',
        'delivery_method',
        'province',
        'city',
        'address',
        'billing_province',
        'billing_city',
        'billing_address',
        'delivery_reference',
        'notes',
        'subtotal',
        'coupon_code',
        'discount_amount',
        'shipping_cost',
        'tax_base_zero',
        'tax_base_taxable',
        'tax_amount',
        'total',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'shipping_cost' => 'decimal:2',
            'tax_base_zero' => 'decimal:2',
            'tax_base_taxable' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(PaymentReceipt::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }

    /**
     * Keep only the latest order of each buyer. Buyers have no table of their own: they are
     * identified by the email address of their orders, whatever its letter case.
     */
    public function scopeLatestPerCustomer(Builder $query): void
    {
        $query->whereIn('id', self::query()->selectRaw('MAX(id)')->groupByRaw('LOWER(customer_email)'));
    }

    /**
     * Keep only the sales confirmed from $from up to, but not including, $until. The date of
     * a sale is when its payment was confirmed (paid or approved), not when it was ordered.
     */
    public function scopeSoldBetween(Builder $query, DateTimeInterface $from, DateTimeInterface $until): void
    {
        $query
            ->whereIn('status', self::SOLD_STATUSES)
            ->whereHas('statusHistories', fn (Builder $history): Builder => $history
                ->whereIn('to_status', [self::STATUS_PAID, self::STATUS_APPROVED])
                ->where('created_at', '>=', $from)
                ->where('created_at', '<', $until));
    }

    public function isPendingPayment(): bool
    {
        return $this->status === self::STATUS_PENDING_PAYMENT;
    }

    public function isValidating(): bool
    {
        return $this->status === self::STATUS_VALIDATING;
    }

    public function isPaid(): bool
    {
        return $this->status === self::STATUS_PAID;
    }

    public function isPayable(): bool
    {
        return $this->status === self::STATUS_PENDING_PAYMENT;
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    public function isHomeDelivery(): bool
    {
        return $this->delivery_method === self::DELIVERY_HOME;
    }

    public function isStorePickup(): bool
    {
        return $this->delivery_method === self::DELIVERY_STORE_PICKUP;
    }
}
