<?php

namespace App\Support;

use App\Models\DeliveryDiscount;
use Illuminate\Support\Collection;

/**
 * Operator, 2026-12-11 — «الخصم على الدليفري مش على المنتجات».
 *
 * The live delivery discount for a basket or a place card. No code is typed: the best
 * live discount covering any place in the basket applies by itself. It takes a
 * percentage off the area fee and the extra stops; a far place's surcharge (doc 97) is
 * the captain's trip out there and stays whole, exactly as every free-delivery offer
 * leaves it.
 */
class DeliveryDiscounts
{
    /** @var array{request: int, at: int, list: Collection<int, DeliveryDiscount>}|null */
    private static ?array $memo = null;

    /** @return Collection<int, DeliveryDiscount> */
    public static function live(): Collection
    {
        // One query per request, not one per place card: a home page lists dozens. Keyed
        // on the request (a queue worker or a test runs many) and on the clock, so a
        // discount that starts or ends is seen within the minute.
        $request = spl_object_id(request());
        $now = now()->getTimestamp();
        $memo = self::$memo;
        if ($memo === null || $memo['request'] !== $request || abs($memo['at'] - $now) > 30) {
            $memo = self::$memo = ['request' => $request, 'at' => $now, 'list' => DeliveryDiscount::query()->live()->get()];
        }

        return $memo['list'];
    }

    public static function forget(): void
    {
        self::$memo = null;
    }

    /**
     * The best live discount covering any of these places.
     *
     * @param  iterable<int|string>  $restaurantIds
     */
    public static function bestFor(iterable $restaurantIds): ?DeliveryDiscount
    {
        $ids = collect($restaurantIds)->map(fn ($id) => (int) $id)->unique();
        if ($ids->isEmpty()) {
            return null;
        }

        return self::live()
            ->filter(fn (DeliveryDiscount $d) => $ids->contains(fn (int $id) => $d->covers($id)))
            ->sortByDesc('percent')
            ->first();
    }

    public static function percentFor(int $restaurantId): int
    {
        return self::bestFor([$restaurantId])?->percent ?? 0;
    }

    /** What is left of a fee after `$percent` off, to the piastre. */
    public static function after(float $fee, int $percent): float
    {
        return round($fee - self::off($fee, $percent), 2);
    }

    public static function off(float $fee, int $percent): float
    {
        return round($fee * max(0, min(100, $percent)) / 100, 2);
    }
}
