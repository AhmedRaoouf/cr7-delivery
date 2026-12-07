<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Enums\PromoCostBearer;
use App\Enums\PromoType;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\PromoCode;
use App\Models\Referral;
use App\Models\User;
use App\Support\Notifications\NotificationDispatcher;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * doc 111 D-182 — «مشاركة الكود من العميل لحد من اصحابه وياخد خصم».
 *
 * Every customer has a personal code. A friend types it in the promo field at checkout;
 * when no promo code has that text, `CheckoutPricer` asks here. The friend's first basket
 * takes `referral.friend_discount` off the food (the platform pays it), and when that basket
 * is delivered the inviter receives a personal one-use promo code worth
 * `referral.referrer_reward`. A cancelled basket voids the referral and frees the friend to
 * use a code again.
 */
final class Referrals
{
    /** Upper-case letters and digits without the four that read as each other (0 O 1 I). */
    public const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const string DISABLED = 'referral_disabled';

    public const string OWN_CODE = 'referral_own_code';

    public const string NOT_FIRST_ORDER = 'referral_not_first_order';

    public const string MIN_ORDER = 'promo_min_order';

    /** doc 111 — the reward code's title: generic, never the friend's name. */
    public const string REWARD_TITLE_AR = 'مكافأة دعوة صديق';

    public const string REWARD_TITLE_EN = 'Invite reward';

    public static function enabled(): bool
    {
        return SettingsCatalog::bool('referral.enabled');
    }

    public static function friendDiscount(): float
    {
        return round(SettingsCatalog::float('referral.friend_discount'), 2);
    }

    public static function minOrderValue(): float
    {
        return round(SettingsCatalog::float('referral.min_order_value'), 2);
    }

    public static function referrerReward(): float
    {
        return round(SettingsCatalog::float('referral.referrer_reward'), 2);
    }

    public static function rewardValidDays(): int
    {
        return SettingsCatalog::int('referral.reward_valid_days');
    }

    /** The customer's own code, written the first time anything asks for it. */
    public static function codeFor(User $user): string
    {
        if (filled($user->referral_code)) {
            return $user->referral_code;
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = self::randomCode($attempt < 10 ? 6 : 8);

            if (self::codeIsTaken($code)) {
                continue;
            }

            try {
                // Only while it is still empty: two first reads at once keep the first.
                User::query()->whereKey($user->id)->whereNull('referral_code')->update(['referral_code' => $code]);
            } catch (QueryException) {
                continue; // another account took it between the check and the write
            }

            $stored = User::query()->whereKey($user->id)->value('referral_code');

            if (filled($stored)) {
                $user->forceFill(['referral_code' => $stored])->syncOriginalAttribute('referral_code');

                return $stored;
            }
        }

        throw new \RuntimeException('could not allocate a referral code');
    }

    /** The account whose code this is, when it is one. */
    public static function referrerFor(string $code): ?User
    {
        $code = strtoupper(trim($code));

        if ($code === '' || strlen($code) > 12) {
            return null;
        }

        return User::query()->where('referral_code', $code)->where('type', 'customer')->first();
    }

    /**
     * Why `$friend` may not use `$referrer`'s code on a basket of `$subtotal`, or null.
     *
     * @return self::DISABLED|self::OWN_CODE|self::NOT_FIRST_ORDER|self::MIN_ORDER|null
     */
    public static function refusal(User $friend, User $referrer, float $subtotal): ?string
    {
        return match (true) {
            ! self::enabled() => self::DISABLED,
            (int) $friend->id === (int) $referrer->id => self::OWN_CODE,
            // Already referred — by this inviter on a basket still open, or by someone else.
            $friend->referred_by_user_id !== null, FirstOrderPerk::hasBeenServed($friend) => self::NOT_FIRST_ORDER,
            round($subtotal, 2) < self::minOrderValue() => self::MIN_ORDER,
            default => null,
        };
    }

    public static function message(string $reason): string
    {
        return match ($reason) {
            self::DISABLED => 'أكواد الدعوة غير متاحة حاليًا',
            self::OWN_CODE => 'لا يمكنك استخدام كود الدعوة الخاص بك',
            self::NOT_FIRST_ORDER => 'كود الدعوة لأول طلب فقط',
            self::MIN_ORDER => 'أقل قيمة للطلب لاستخدام كود الدعوة ‪'.self::money(self::minOrderValue()).'‬ ج.م',
            default => 'كود الخصم غير صالح',
        };
    }

    /** The friend's discount on this food: the setting, never more than the food. */
    public static function discountOn(float $subtotal): float
    {
        return round(max(0.0, min(self::friendDiscount(), $subtotal)), 2);
    }

    /** At order creation: the friend is stamped and the basket is tracked. */
    public static function record(User $friend, User $referrer, string $code, OrderGroup $group, float $discount): Referral
    {
        $friend->forceFill(['referred_by_user_id' => $referrer->id])->save();

        // `referred_id` is unique: a friend whose earlier basket was voided is re-pointed.
        return Referral::query()->updateOrCreate(
            ['referred_id' => $friend->id],
            [
                'referrer_id' => $referrer->id,
                'code' => strtoupper(trim($code)),
                'order_group_id' => $group->id,
                'friend_discount' => $discount,
                'status' => Referral::PENDING,
                'reward_promo_code_id' => null,
                'rewarded_at' => null,
                'voided_at' => null,
            ],
        );
    }

    /**
     * Called by `OrderObserver` — after the status write is committed — when a sub-order is
     * delivered or cancelled: once every sub-order of the basket is over, a delivered one
     * rewards the inviter and an all-cancelled basket voids the referral. A basket already
     * rewarded that ends up all cancelled (a forced status) takes the reward back while it
     * is still unused. Idempotent.
     *
     * Serialised: the referral row is locked first and the basket's statuses are read with a
     * locking read, so two sub-orders delivered at the same moment cannot each see the
     * other still on its way and leave the referral `pending` for good.
     */
    public static function settle(Order $order): void
    {
        if ($order->order_group_id === null) {
            return;
        }

        DB::transaction(function () use ($order) {
            $referral = Referral::query()
                ->where('order_group_id', $order->order_group_id)
                ->whereIn('status', [Referral::PENDING, Referral::REWARDED])
                ->lockForUpdate()
                ->first();

            if ($referral === null) {
                return;
            }

            $statuses = Order::query()->where('order_group_id', $order->order_group_id)->lockForUpdate()->pluck('status')
                ->map(fn ($s) => $s instanceof OrderStatus ? $s : OrderStatus::from($s));

            if ($statuses->contains(fn (OrderStatus $s) => ! in_array($s, [OrderStatus::Delivered, OrderStatus::Cancelled], true))) {
                return;
            }

            $delivered = $statuses->contains(OrderStatus::Delivered);

            if ($referral->status === Referral::PENDING) {
                $delivered ? self::reward($referral) : self::void($referral);
            } elseif (! $delivered) {
                self::revoke($referral);
            }
        });
    }

    public static function reward(Referral $referral): void
    {
        $moved = Referral::query()->whereKey($referral->id)->where('status', Referral::PENDING)
            ->update(['status' => Referral::REWARDED, 'rewarded_at' => now()]);

        if ($moved === 0) {
            return;
        }

        $amount = self::referrerReward();
        $referrer = User::query()->find($referral->referrer_id);

        if ($amount <= 0 || $referrer === null) {
            return;
        }

        $promo = PromoCode::query()->create([
            'code' => self::uniquePromoCode(),
            // Generic: the inviter's code list is no place for the friend's name.
            'title_ar' => self::REWARD_TITLE_AR,
            'title_en' => self::REWARD_TITLE_EN,
            'type' => PromoType::Fixed,
            'value' => $amount,
            'min_order_value' => 0,
            'usage_limit_total' => 1,
            'usage_limit_per_user' => 1,
            'first_order_only' => false,
            'cost_bearer' => PromoCostBearer::Platform,
            'owner_user_id' => $referrer->id,
            'starts_at' => now(),
            'ends_at' => now()->addDays(self::rewardValidDays())->endOfDay(),
            'is_active' => true,
        ]);

        Referral::query()->whereKey($referral->id)->update(['reward_promo_code_id' => $promo->id]);

        $send = function () use ($referrer, $amount, $promo) {
            try {
                app(NotificationDispatcher::class)->send(
                    $referrer,
                    'referral.rewarded',
                    ['amount' => self::money($amount), 'code' => $promo->code],
                    deepLink: 'cr7://referral',
                    data: ['promo_code' => $promo->code],
                );
            } catch (Throwable $e) {
                report($e);
            }
        };

        // Nothing is announced before the reward is committed.
        DB::transactionLevel() > 0 ? DB::afterCommit($send) : $send();
    }

    public static function void(Referral $referral): void
    {
        $moved = Referral::query()->whereKey($referral->id)->where('status', Referral::PENDING)
            ->update(['status' => Referral::VOID, 'voided_at' => now()]);

        if ($moved === 0) {
            return;
        }

        self::freeFriend($referral);
    }

    /**
     * A rewarded basket that was cancelled after all (a forced status): the reward is taken
     * back — the code switched off, the referral void — but only while the inviter has not
     * spent it. A spent code stays spent and the referral stays `rewarded`. A void referral
     * is never settled again, so a basket re-delivered later is not rewarded twice.
     */
    public static function revoke(Referral $referral): void
    {
        $promo = $referral->reward_promo_code_id === null
            ? null
            : PromoCode::withTrashed()->whereKey($referral->reward_promo_code_id)->lockForUpdate()->first();

        if ($promo !== null && ((int) $promo->used_count > 0 || $promo->usages()->exists())) {
            return;
        }

        $moved = Referral::query()->whereKey($referral->id)->where('status', Referral::REWARDED)
            ->update(['status' => Referral::VOID, 'voided_at' => now()]);

        if ($moved === 0) {
            return;
        }

        $promo?->forceFill(['is_active' => false])->save();

        self::freeFriend($referral);
    }

    /** The friend never had a first order on it, so they may use a code again. */
    private static function freeFriend(Referral $referral): void
    {
        User::query()->whereKey($referral->referred_id)->where('referred_by_user_id', $referral->referrer_id)
            ->update(['referred_by_user_id' => null]);
    }

    /**
     * `GET /me/referral`.
     *
     * @return array<string, mixed>
     */
    public static function summary(User $user): array
    {
        $code = self::codeFor($user);
        $friendDiscount = self::friendDiscount();

        $counts = Referral::query()->where('referrer_id', $user->id)
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        // A reward taken back unused (its basket cancelled after all) is not listed.
        $rewards = PromoCode::query()->where('owner_user_id', $user->id)
            ->where(fn ($q) => $q->where('is_active', true)->orWhere('used_count', '>', 0))
            ->orderByDesc('id')->limit(50)->get()
            ->map(fn (PromoCode $promo) => [
                'code' => $promo->code,
                'amount' => (float) $promo->value,
                'ends_at' => $promo->ends_at?->toIso8601String(),
                'used' => $promo->usage_limit_total !== null && (int) $promo->used_count >= (int) $promo->usage_limit_total,
                'expired' => $promo->ends_at !== null && $promo->ends_at->isPast(),
            ])->values()->all();

        return [
            'enabled' => self::enabled(),
            'code' => $code,
            'share_text' => self::shareText($code, $friendDiscount),
            'friend_discount' => $friendDiscount,
            'referrer_reward' => self::referrerReward(),
            'min_order_value' => self::minOrderValue(),
            'reward_valid_days' => self::rewardValidDays(),
            'invited_count' => (int) $counts->except(Referral::VOID)->sum(),
            'rewarded_count' => (int) ($counts[Referral::REWARDED] ?? 0),
            'rewards' => $rewards,
        ];
    }

    public static function shareText(string $code, float $friendDiscount): string
    {
        return 'جرب CR Delivery واستخدم كودي '.$code.' وخد خصم '.self::money($friendDiscount).' ج.م على أول أوردر 🎁'
            ."\n".self::storeLink();
    }

    /** No smart `/app` link exists on the web routes, so the landing page (it carries both store badges). */
    public static function storeLink(): string
    {
        return rtrim(url('/'), '/');
    }

    private static function money(float $amount): string
    {
        return fmod($amount, 1.0) === 0.0 ? (string) (int) $amount : number_format($amount, 2, '.', '');
    }

    private static function randomCode(int $length): string
    {
        $code = '';
        $max = strlen(self::ALPHABET) - 1;

        for ($i = 0; $i < $length; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }

    /** Neither another customer's code nor any promo code, deleted ones included. */
    private static function codeIsTaken(string $code): bool
    {
        return User::query()->where('referral_code', $code)->exists()
            || PromoCode::withTrashed()->where('code', $code)->exists();
    }

    private static function uniquePromoCode(): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = 'GIFT'.self::randomCode(6);

            if (! self::codeIsTaken($code)) {
                return $code;
            }
        }

        throw new \RuntimeException('could not allocate a reward code');
    }
}
