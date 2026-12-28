<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Inventory extends Model
{
    public const STOCK_STATUS_OUT_OF_STOCK = 'out_of_stock';

    public const STOCK_STATUS_LOW = 'low_stock';

    public const STOCK_STATUS_SUFFICIENT = 'sufficient';

    public const CREATED_AT = null;

    public const UPDATED_AT = 'updated_at';

    protected $table = 'inventories';

    protected $fillable = [
        'product_id',
        'stock',
        'reserved_stock',
        'min_stock',
    ];

    protected static function booted(): void
    {
        static::saving(function (Inventory $inventory): void {
            $quantities = collect(['stock', 'reserved_stock', 'min_stock'])
                ->mapWithKeys(fn (string $attribute): array => [
                    $attribute => $inventory->validatedQuantity($attribute),
                ]);

            if ($quantities['reserved_stock'] > $quantities['stock']) {
                throw new DomainException('El stock reservado no puede superar el stock físico.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stock' => 'integer',
            'reserved_stock' => 'integer',
            'min_stock' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }

    /**
     * Units still reserved by each order, rebuilt from its movements and keyed by order id.
     *
     * Must run inside a transaction that already locked this inventory. It is a locking
     * read because a plain one would use the transaction snapshot and could miss movements
     * committed while waiting for that lock. The index is forced so that InnoDB only locks
     * ranges of this inventory, never the ones where other orders insert their movements.
     *
     * @return Collection<int, int>
     */
    public function lockedOrderReservations(): Collection
    {
        return $this->movements()
            ->toBase()
            ->forceIndex('inventory_movements_inventory_id_created_at_index')
            ->where('reference_type', 'order')
            ->selectRaw('reference_id, SUM(reserved_delta) AS reserved')
            ->groupBy('reference_id')
            ->havingRaw('SUM(reserved_delta) > 0')
            ->lockForUpdate()
            ->pluck('reserved', 'reference_id')
            ->map(fn (mixed $reserved): int => (int) $reserved);
    }

    public function scopeAlerting(Builder $query): Builder
    {
        return $query->whereRaw(
            '(inventories.stock - inventories.reserved_stock) <= inventories.min_stock'
        );
    }

    protected function availableStock(): Attribute
    {
        return Attribute::get(
            fn (): int => $this->stock - $this->reserved_stock,
        );
    }

    protected function stockStatus(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->available_stock === 0) {
                return self::STOCK_STATUS_OUT_OF_STOCK;
            }

            if ($this->available_stock <= $this->min_stock) {
                return self::STOCK_STATUS_LOW;
            }

            return self::STOCK_STATUS_SUFFICIENT;
        });
    }

    private function validatedQuantity(string $attribute): int
    {
        $value = $this->getAttributes()[$attribute] ?? 0;

        if (! is_int($value) && (! is_string($value) || preg_match('/\A\d+\z/', $value) !== 1)) {
            throw new DomainException('Las cantidades de inventario deben ser números enteros no negativos.');
        }

        $quantity = (int) $value;

        if ($quantity < 0) {
            throw new DomainException('Las cantidades de inventario no pueden ser negativas.');
        }

        return $quantity;
    }
}
