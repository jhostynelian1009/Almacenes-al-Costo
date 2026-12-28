<?php

namespace Tests\Feature\MySql;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\Product;
use App\Models\Promotion;
use App\Models\User;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConcurrencyCheckout;
use Tests\Support\ConcurrencyTestCase;

class CouponConcurrencyTest extends ConcurrencyTestCase
{
    private const STOCK = 20;

    public function test_a_purchase_waiting_for_the_last_use_is_rejected_once_it_is_taken(): void
    {
        $promotion = $this->makePromotion(1);
        $product = $this->makeProduct();
        $other = $this->makeProduct();

        // The worker starts its transaction before this purchase commits.
        $results = $this->whileLocked(
            $promotion,
            fn () => ConcurrencyCheckout::place([$other->id => 1], $promotion->code),
            [$this->checkout([$product->id => 1], $promotion)],
        );

        $this->assertSame('rejected', $results[0]['outcome'], (string) json_encode($results));
        $this->assertStringContainsString('máximo de usos', $results[0]['message']);
        $this->assertSame(1, $promotion->orders()->count());
        $this->assertSame([0, 1], [$this->reserved($product), $this->reserved($other)]);
    }

    public function test_simultaneous_purchases_never_exceed_the_maximum_uses(): void
    {
        $promotion = $this->makePromotion(2);
        // A product each, so that only the coupon can make them wait.
        $products = array_map(fn (): Product => $this->makeProduct(), range(1, 5));

        $results = $this->whileLocked(
            $promotion,
            fn () => null,
            array_map(fn (Product $product): array => $this->checkout([$product->id => 1], $promotion), $products),
        );

        $outcomes = array_count_values(array_column($results, 'outcome'));
        ksort($outcomes);
        $this->assertSame(['ok' => 2, 'rejected' => 3], $outcomes, (string) json_encode($results));
        $this->assertSame(2, $promotion->orders()->where('total', '9.00')->where('discount_amount', '1.00')->count());

        foreach ($products as $index => $product) {
            $this->assertSame($results[$index]['outcome'] === 'ok' ? 1 : 0, $this->reserved($product));
        }
    }

    public function test_the_same_confirmation_sent_twice_uses_the_coupon_once(): void
    {
        $promotion = $this->makePromotion(1);
        $product = $this->makeProduct();
        $repeated = $this->checkout([$product->id => 1], $promotion, (string) Str::ulid());

        $results = $this->whileLocked($promotion, fn () => null, [$repeated, $repeated]);

        $this->assertSame(['ok', 'ok'], array_column($results, 'outcome'), (string) json_encode($results));
        $this->assertSame(1, $promotion->orders()->count());
        $this->assertSame(1, $this->reserved($product));
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('changes')]
    public function test_a_purchase_waiting_for_a_coupon_edition_does_not_use_the_old_terms(array $change): void
    {
        $promotion = $this->makePromotion(null);
        $product = $this->makeProduct();

        $results = $this->whileLocked(
            $promotion,
            fn () => $promotion->update($change),
            [$this->checkout([$product->id => 1], $promotion)],
        );

        $this->assertSame('rejected', $results[0]['outcome'], (string) json_encode($results));
        $this->assertSame(0, $promotion->orders()->count());
        $this->assertSame(0, $this->reserved($product));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function changes(): array
    {
        return [
            'desactivado' => [['is_active' => false]],
            'descuento menor' => [['value' => '5.00']],
        ];
    }

    #[DataProvider('repetitions')]
    public function test_purchases_and_cancellations_over_the_same_products_finish_without_deadlocks(): void
    {
        $promotion = $this->makePromotion(3);
        $first = $this->makeProduct();
        $second = $this->makeProduct();
        $cart = [$first->id => 1, $second->id => 1];
        $canceled = ConcurrencyCheckout::place($cart, $promotion->code);
        session()->flush();
        $admin = User::factory()->create(['email' => Str::ulid().'@example.com', 'role' => UserRole::Admin, 'is_active' => true]);

        $results = $this->runWhileLocked(
            function () use ($promotion, $canceled): void {
                $this->lock($promotion);
                Order::query()->whereKey($canceled->id)->lockForUpdate()->firstOrFail();
            },
            fn () => null,
            [
                $this->checkout($cart, $promotion),
                $this->checkout(array_reverse($cart, true), $promotion),
                $this->checkout($cart, $promotion),
                ['cancel', ['order' => $canceled->id, 'admin' => $admin->id]],
            ],
        );

        $this->assertNotContains('error', array_column($results, 'outcome'), (string) json_encode($results));
        $this->assertSame('ok', $results[3]['outcome']);

        // The third purchase only fits if the cancellation finished before it.
        $placed = $promotion->orders()->where('status', '!=', Order::STATUS_CANCELED)->count();
        $this->assertContains($placed, [2, 3]);
        $this->assertSame($placed, array_count_values(array_column(array_slice($results, 0, 3), 'outcome'))['ok']);
        $this->assertSame([$placed, $placed], [$this->reserved($first), $this->reserved($second)]);
    }

    /**
     * @return array<string, array{}>
     */
    public static function repetitions(): array
    {
        return ['1' => [], '2' => [], '3' => [], '4' => [], '5' => []];
    }

    /**
     * @param  list<array{string, array<string, mixed>}>  $operations
     * @return list<array{outcome: string, message?: string}>
     */
    private function whileLocked(Promotion $promotion, callable $operation, array $operations): array
    {
        return $this->runWhileLocked(
            fn () => $this->lock($promotion),
            $operation,
            $operations,
        );
    }

    /**
     * By code, as the checkout does: locking by id first would take the indexes in another order.
     */
    private function lock(Promotion $promotion): void
    {
        Promotion::query()->where('code', $promotion->code)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<int, int>  $cart
     * @return array{string, array<string, mixed>}
     */
    private function checkout(array $cart, Promotion $promotion, ?string $token = null): array
    {
        return ['checkout', ['cart' => $cart, 'coupon' => $promotion->code, 'token' => $token]];
    }

    private function reserved(Product $product): int
    {
        return $product->inventory->fresh()->reserved_stock;
    }

    private function makePromotion(?int $maximumUses): Promotion
    {
        return Promotion::factory()->create(['code' => 'CONC-'.Str::ulid(), 'max_uses' => $maximumUses]);
    }

    private function makeProduct(): Product
    {
        $product = Product::factory()->create([
            'sku' => 'CONC-'.Str::ulid(),
            'is_active' => true,
            'price' => '10.00',
        ]);
        $product->inventory->update(['stock' => self::STOCK]);

        return $product;
    }
}
