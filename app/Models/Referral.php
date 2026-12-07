<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * doc 111 D-182 — one friend's first basket on an inviter's code: `pending` until it is
 * delivered, then `rewarded` (the inviter's promo code is `reward_promo_code_id`), or `void`
 * when the basket is cancelled.
 */
class Referral extends Model
{
    public const string PENDING = 'pending';

    public const string REWARDED = 'rewarded';

    public const string VOID = 'void';

    protected $fillable = [
        'referrer_id', 'referred_id', 'code', 'order_group_id', 'friend_discount',
        'status', 'reward_promo_code_id', 'rewarded_at', 'voided_at',
    ];

    protected function casts(): array
    {
        return [
            'friend_discount' => 'decimal:2',
            'rewarded_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }

    public function referred(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referred_id');
    }

    public function orderGroup(): BelongsTo
    {
        return $this->belongsTo(OrderGroup::class);
    }

    public function rewardPromoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class, 'reward_promo_code_id')->withTrashed();
    }
}
