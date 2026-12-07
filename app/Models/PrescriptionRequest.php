<?php

namespace App\Models;

use App\Enums\PrescriptionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * doc 112 — «ابعت الروشتة للصيدلية»: the photos a customer sent one pharmacy, the
 * pharmacy's quote or refusal, and the ordinary order an accepted quote became.
 *
 * `images` are paths on the private `local` disk and never leave the server as such: each
 * audience streams them through its own authorised route (D-184).
 *
 * @property PrescriptionStatus $status
 */
class PrescriptionRequest extends Model
{
    public const DECLINED_BY_PHARMACY = 'pharmacy';

    public const DECLINED_BY_CUSTOMER = 'customer';

    protected $fillable = [
        'reference', 'user_id', 'restaurant_id', 'address_id', 'city_id', 'service_zone_id',
        'address_snapshot', 'delivery_address_text', 'status', 'images', 'note', 'expires_at',
        'quote_total', 'quote_items', 'quote_note', 'quote_prep_minutes', 'quoted_at', 'quoted_by',
        'declined_by', 'decline_reason_code', 'decline_note',
        'order_group_id', 'order_id', 'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => PrescriptionStatus::class,
            'images' => 'array',
            'address_snapshot' => 'array',
            'quote_items' => 'array',
            'quote_total' => 'decimal:2',
            'quote_prep_minutes' => 'integer',
            'expires_at' => 'datetime',
            'quoted_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public static function referenceFor(int $id): string
    {
        return 'RX-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class)->withTrashed();
    }

    public function address(): BelongsTo
    {
        return $this->belongsTo(UserAddress::class, 'address_id');
    }

    public function serviceZone(): BelongsTo
    {
        return $this->belongsTo(ServiceZone::class);
    }

    public function orderGroup(): BelongsTo
    {
        return $this->belongsTo(OrderGroup::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withTrashed();
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }

    public function secondsLeft(): int
    {
        if (! $this->isOpen() || $this->expires_at === null) {
            return 0;
        }

        return max(0, (int) now()->diffInSeconds($this->expires_at, false));
    }

    /** @return array{path: string, mime: string|null, bytes: int|null, width: int|null, height: int|null}|null */
    public function image(int $index): ?array
    {
        $images = $this->images ?? [];

        return $images[$index] ?? null;
    }
}
