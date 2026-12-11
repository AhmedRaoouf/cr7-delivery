<?php

namespace App\Models;

use App\Support\DeliveryDiscounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A percentage off the delivery fee for some places (or every place) for a while.
 * See the 2026_12_11 migration and {@see DeliveryDiscounts}.
 */
class DeliveryDiscount extends Model
{
    protected $fillable = [
        'title_ar', 'percent', 'restaurant_ids', 'starts_at', 'ends_at',
        'is_active', 'captain_full_pay', 'created_by',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => DeliveryDiscounts::forget());
        static::deleted(fn () => DeliveryDiscounts::forget());
    }

    protected function casts(): array
    {
        return [
            'percent' => 'integer',
            'restaurant_ids' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
            'captain_full_pay' => 'boolean',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeLive(Builder $query, ?\DateTimeInterface $at = null): void
    {
        $at ??= now();
        $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $at));
    }

    public function coversAllPlaces(): bool
    {
        return $this->restaurant_ids === null || $this->restaurant_ids === [];
    }

    public function covers(int $restaurantId): bool
    {
        return $this->coversAllPlaces()
            || in_array($restaurantId, array_map('intval', $this->restaurant_ids), true);
    }

    /** `active` | `scheduled` | `ended` | `off` — what the admin list shows. */
    public function status(?\DateTimeInterface $at = null): string
    {
        $at ??= now();

        return match (true) {
            ! $this->is_active => 'off',
            $this->ends_at !== null && $this->ends_at->lt($at) => 'ended',
            $this->starts_at !== null && $this->starts_at->gt($at) => 'scheduled',
            default => 'active',
        };
    }
}
