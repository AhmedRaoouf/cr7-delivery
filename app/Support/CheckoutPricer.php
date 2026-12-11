<?php

namespace App\Support;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\ApiException;
use App\Models\Cart;
use App\Models\DeliveryDiscount;
use App\Models\DeliveryPricingRule;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\PromoCode;
use App\Models\Referral;
use App\Models\Restaurant;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserAddress;
use App\Support\Catalog\LinePrice;
use App\Support\Catalog\OptionSelection;
use Illuminate\Support\Collection;

/**
 * doc 08 §4 — POST /checkout/quote. Also the pricing core CreateOrderAction reuses
 * so the numbers placed on an order are exactly the numbers the customer was quoted.
 * doc 16 D-63 — the platform service fee is added here and nowhere else, so the number
 * quoted is provably the number charged.
 * doc 16 §9 — multi-restaurant delivery fee = farthest restaurant's fee + extra_stop_fee
 * per extra stop; discount and delivery fee split pro-rata by subtotal, remainder to
 * the largest subtotal (doc 08 §4 checkout/quote note).
 */
class CheckoutPricer
{
    public function price(User $user, Cart $cart, UserAddress $address, ?string $promoCode, string $paymentMethod): array
    {
        $items = $cart->items()->with(['product.optionGroups.options', 'restaurant.serviceZone', 'options.productOption.group'])->get();
        $byRestaurant = $items->groupBy('restaurant_id');

        $blockers = [];

        $restaurantSubtotals = $byRestaurant->map(function (Collection $lines) {
            return $lines->sum(function ($item) {
                // doc 78 — one pricing rule for the basket, the quote and the order.
                ['unit' => $unitPrice, 'options_total' => $optionsTotal] = LinePrice::ofCartOptions($item->product, $item->options);

                return ($unitPrice + $optionsTotal) * $item->quantity;
            });
        });

        $subtotal = round($restaurantSubtotals->sum(), 2);
        $restaurantCount = $byRestaurant->count();

        [
            'distances' => $distances,
            'max_distance_km' => $maxDistanceKm,
            'pricing_rule' => $pricingRule,
            'delivery_base_fee' => $deliveryBaseFee,
            'surcharge' => $surcharge,
            'extra_stop_fee' => $extraStopFee,
            'extra_stop_fee_total' => $extraStopFeeTotal,
            'free_delivery_applied' => $freeDeliveryApplied,
            'first_order_free' => $firstOrderFree,
            'delivery_fee' => $deliveryFee,
            'delivery_discount' => $deliveryDiscount,
            'delivery_discount_amount' => $deliveryDiscountAmount,
        ] = $this->delivery($user, $address, $byRestaurant->map(fn (Collection $lines) => $lines->first()->restaurant), $subtotal);

        // D-63 — the platform service fee. Charged **once per order group**, whatever
        // the basket spans: three restaurants pay it once, exactly like the delivery
        // fee (D-30..D-35). It is neither delivery nor commission, so `free_delivery`,
        // `free_delivery_over` and every discount below leave it alone on purpose.
        $platformFee = $restaurantCount === 0
            ? 0.0
            : round((float) (Setting::query()->where('key', 'platform.order_fee')->value('value') ?? 0), 2);

        $promo = null;
        $discountAmount = 0.0;
        $promoModel = null;
        $promoFreeDelivery = false;
        // doc 111 D-182 — a friend's invite code typed in the same field.
        $referral = null;
        // doc 96 — the places the discount is taken from. Every place in the basket
        // unless the code names its own; a code for تكة in a basket with معروف takes its
        // percentage from تكة's dishes and only تكة's share carries it.
        $discountedIds = $restaurantSubtotals->keys()->map(fn ($id) => (int) $id)->all();

        if ($promoCode) {
            [$promoModel, $promoValid, $promoReason] = $this->resolvePromo($promoCode, $user, $address, $restaurantSubtotals);

            // doc 111 D-182 — no promo code has this text: it may be a customer's invite
            // code. The discount is the platform's (`cost_bearer = platform`), off the food
            // of every place in the basket, and it reads on every screen as a promo does.
            $referrer = $promoModel === null ? Referrals::referrerFor($promoCode) : null;

            if ($referrer !== null) {
                $refusal = Referrals::refusal($user, $referrer, $subtotal);

                if ($refusal === null) {
                    $discountAmount = Referrals::discountOn($subtotal);
                    $referral = ['referrer_id' => $referrer->id, 'code' => $referrer->referral_code, 'discount' => $discountAmount];
                    $promo = [
                        'code' => $referrer->referral_code,
                        'title' => 'خصم كود الدعوة',
                        'valid' => true,
                        'restaurant_ids' => [],
                        'kind' => 'referral',
                    ];
                } else {
                    $promo = ['code' => $promoCode, 'title' => null, 'valid' => false, 'reason' => $refusal, 'kind' => 'referral'];
                }
            } elseif ($promoModel && $promoValid) {
                $discountedIds = self::discountedIds($promoModel, $restaurantSubtotals);

                if ($promoModel->type->value === 'free_delivery') {
                    $deliveryFee = $surcharge;
                    $promoFreeDelivery = true;
                    // The code waives the whole fee; a live delivery discount has
                    // nothing left to take off.
                    $deliveryDiscount = null;
                    $deliveryDiscountAmount = 0.0;
                } else {
                    $discountAmount = self::discountOn($promoModel, $restaurantSubtotals);
                }

                $promo = [
                    'code' => $promoModel->code,
                    'title' => $promoModel->title_ar,
                    'valid' => true,
                    'restaurant_ids' => $promoModel->restaurantIds(),
                    'kind' => 'promo',
                ];
            } else {
                $promo = ['code' => $promoCode, 'title' => null, 'valid' => false, 'reason' => $promoReason, 'kind' => 'promo'];
            }
        }

        // The money each place carries — one rule, shared with an amendment's re-price
        // (doc 99 D-172) so a changed order is priced exactly as it was checked out.
        $shares = $this->shares($restaurantSubtotals, $discountAmount, $discountedIds, $deliveryFee, $platformFee);

        // Operator, 2026-12-11 — the part of the delivery discount each place's captain is
        // still paid on, split as the fee is. Zero when the captain shares the discount.
        $captainCover = $deliveryDiscount !== null && $deliveryDiscount->captain_full_pay
            ? $this->shares($restaurantSubtotals, 0.0, [], $deliveryDiscountAmount, 0.0)
            : null;

        $groups = $byRestaurant->map(function (Collection $lines, $restaurantId) use ($shares, $distances, $captainCover) {
            $restaurant = $lines->first()->restaurant;
            $share = $shares[(int) $restaurantId];

            return [
                'restaurant_id' => $restaurant->id,
                'restaurant_name' => $restaurant->name_ar,
                'distance_km' => round($distances[$restaurantId], 2),
                'subtotal' => $share['subtotal'],
                'discount_share' => $share['discount_share'],
                'delivery_fee_share' => $share['delivery_fee_share'],
                'delivery_discount_share' => $captainCover === null ? 0.0 : $captainCover[(int) $restaurantId]['delivery_fee_share'],
                'platform_fee_share' => $share['platform_fee_share'],
                'meets_min_order' => $share['subtotal'] >= (float) $restaurant->min_order_value,
                // The place's own window first, its zone's average after — the
                // same numbers the menu and the basket print. Zone-only left a
                // place with no zone promising «خلال 0–0 دقيقة» at checkout.
                'eta_minutes_min' => $restaurant->etaWindow()[0],
                'eta_minutes_max' => $restaurant->etaWindow()[1],
                'is_open_now' => $restaurant->isOpenNow(),
            ];
        })->values();

        foreach ($groups as $group) {
            if (! $group['meets_min_order']) {
                $blockers[] = ['code' => 'below_min_order', 'message' => 'الحد الأدنى للطلب لم يتحقق', 'restaurant_id' => $group['restaurant_id']];
            }
            if (! $group['is_open_now']) {
                $blockers[] = ['code' => 'restaurant_closed', 'message' => 'المطعم مغلق حاليًا', 'restaurant_id' => $group['restaurant_id']];
            }
        }

        if ($restaurantCount === 0) {
            $blockers[] = ['code' => 'cart_empty', 'message' => 'السلة فارغة'];
        }

        // D-167 — the basket is re-read against today's menu. A dish switched off, an
        // option switched off, or a required size added after the line went in used to
        // reach the order unchallenged; each is refused by name and line, so the app can
        // reopen that dish rather than guess.
        foreach ($items as $item) {
            if (! $item->product->isOrderable()) {
                $blockers[] = [
                    'code' => 'product_unavailable',
                    'message' => "لم يعد متاحًا: {$item->product->name_ar}",
                    'product_id' => $item->product_id,
                    'cart_item_id' => $item->id,
                ];

                continue;
            }

            $problem = OptionSelection::problem(
                $item->product,
                $item->options->pluck('product_option_id')->map(fn ($id) => (int) $id)->all(),
            );

            if ($problem !== null) {
                $blockers[] = [
                    'code' => 'options_invalid',
                    'message' => "{$item->product->name_ar}: {$problem['message']}",
                    'product_id' => $item->product_id,
                    'cart_item_id' => $item->id,
                ];
            }
        }

        // D-114 — a basket filled before the operator lowered the limit is not trimmed
        // behind the customer's back: it is refused by name, and the basket screen asks
        // them to remove a place.
        $maxRestaurants = BasketLimit::maxRestaurants();

        if ($restaurantCount > $maxRestaurants) {
            $blockers[] = [
                'code' => 'too_many_restaurants',
                'message' => BasketLimit::sentence($maxRestaurants),
                'max' => $maxRestaurants,
            ];
        }

        // D-111 — an address may be saved incomplete (the first-launch address usually
        // has no street) and may not be ordered to. Said here, with the missing fields
        // named, so the customer is told what to add before the order is taken rather
        // than the captain finding out at the door.
        $missing = AddressCompleteness::missing($address);

        if ($missing !== []) {
            $blockers[] = [
                'code' => 'address_incomplete',
                'message' => AddressCompleteness::sentence($missing),
                'address_id' => $address->id,
                'missing_fields' => $missing,
            ];
        }

        // D-109 — a method the operator switched off is refused by name. The request
        // rules still accept all three values: the app that sent a stale one is told
        // *why*, in the customer's words, instead of being told the field is invalid.
        if (! PaymentMethods::isEnabled($paymentMethod)) {
            $blockers[] = [
                'code' => 'payment_method_disabled',
                'message' => PaymentMethods::disabledMessage(),
                'payment_method' => $paymentMethod,
            ];
        }

        if ($paymentMethod !== 'cash' && $user->cash_only_until && $user->cash_only_until->isFuture()) {
            $blockers[] = ['code' => 'cash_only_restricted', 'message' => 'حسابك مقيّد بالدفع نقدًا فقط حاليًا'];
        }

        // «رسوم إلغاء سابقة» — a late-cancellation fee from an earlier basket that
        // had no refund to come out of (`LateCancellationFee`). It is collected
        // by the next order rather than chased separately, and it is added to
        // the total *after* every discount: a promo code is a reason to charge
        // less for food, not a reason to forgive a fee.
        $outstandingFees = round((float) $user->outstanding_fees, 2);

        $total = round($subtotal - $discountAmount + $deliveryFee + $platformFee + $outstandingFees, 2);

        // Operator, 2026-09-18 — «فوق الالف جنيه لازم تحويل». Compared with the total the
        // customer is about to be charged, all of it: every place in the basket, the
        // delivery and service fees, a carried fee, less the discount. Only for a cash
        // basket the operator still takes cash for — a switched-off cash is already
        // `payment_method_disabled` above, and one refusal is enough.
        // Operator, 2026-10-29 — and with the cash this customer still owes on orders under
        // way, or two baskets a minute apart pay ‪1,230‬ in cash (doc 98).
        $openCash = CashLimit::openCashTotal($user);

        if ($paymentMethod === PaymentMethod::Cash->value && PaymentMethods::isEnabled(PaymentMethod::Cash) && ! CashLimit::allows($total, $openCash)) {
            $blockers[] = CashLimit::blocker($total, $user, $openCash);
        }

        return [
            'restaurant_count' => $restaurantCount,
            'groups' => $groups,
            'max_distance_km' => round($maxDistanceKm, 3),
            'delivery_base_fee' => round($deliveryBaseFee, 2),
            'delivery_surcharge' => $surcharge,
            'extra_stop_fee' => $extraStopFee,
            'extra_stop_fee_total' => $extraStopFeeTotal,
            'delivery_fee' => $deliveryFee,
            // Operator, 2026-12-11 — «الدليفري نص السعر»: what came off the delivery fee,
            // and the offer that took it, so the app can print «خصم التوصيل ٥٠٪».
            'delivery_discount' => $deliveryDiscount === null ? null : [
                'id' => $deliveryDiscount->id,
                'title' => $deliveryDiscount->title_ar,
                'percent' => $deliveryDiscount->percent,
                'amount' => $deliveryDiscountAmount,
                'fee_before' => round($deliveryFee + $deliveryDiscountAmount, 2),
            ],
            'delivery_discount_id' => $deliveryDiscount?->id,
            'delivery_discount_amount' => $deliveryDiscountAmount,
            'platform_fee' => $platformFee,
            'outstanding_fees' => $outstandingFees,
            'delivery_pricing_rule_id' => $pricingRule?->id,
            'free_delivery_applied' => $freeDeliveryApplied,
            'first_order_free_applied' => $firstOrderFree,
            // D-105 — why the fee is zero, so a zero never reads as a defect: the
            // account's first order, the area's threshold, or a free-delivery code.
            // The first order wins when several are true — it is the one the
            // captain's card and the customer's summary name.
            'free_delivery_reason' => match (true) {
                $firstOrderFree => 'first_order',
                $freeDeliveryApplied => 'threshold',
                $promoFreeDelivery => 'promo',
                default => null,
            },
            'subtotal' => $subtotal,
            'discount_amount' => $discountAmount,
            'promo' => $promo,
            'promo_code_id' => $promoModel?->id,
            // doc 111 D-182 — why `discount_amount` is not zero: `promo` or `referral`.
            'discount_reason' => $discountAmount > 0 ? ($referral !== null ? 'referral' : 'promo') : null,
            'referral' => $referral,
            'total' => $total,
            'dispatch_mode' => 'driver_per_restaurant',
            'separate_deliveries_warning' => $restaurantCount > 1,
            'eta_minutes_min' => $groups->min('eta_minutes_min'),
            'eta_minutes_max' => $groups->max('eta_minutes_max'),
            // D-109 — the switched-on methods only, each with its own destination.
            // `enabled` stays on every row for the clients that filtered on it;
            // `available` and `reason` say whether *this* basket may use it
            // (`above_cash_limit`, `cash_only_restricted`), so no client re-prices.
            'payment_methods' => PaymentMethods::offeredFor($total, $user, $openCash),
            // `payment.cash_max_total` — cash pays a basket up to this, 0 = no limit.
            'cash_max_total' => CashLimit::max(),
            'blockers' => $blockers,
        ];
    }

    /**
     * The delivery half of a price, for any set of places and a food subtotal — the
     * basket's (`price()`) and a pharmacy's quoted prescription (doc 112 D-186), so a
     * prescription order pays exactly the area fee, surcharge and free-delivery rules a
     * basket would.
     *
     * @param  Collection<int|string, Restaurant>  $restaurants  keyed by restaurant id
     * @return array{distances: Collection<int|string, float>, max_distance_km: float, pricing_rule: DeliveryPricingRule|null, delivery_base_fee: float, surcharge: float, extra_stop_fee: float, extra_stop_fee_total: float, free_delivery_applied: bool, first_order_free: bool, delivery_fee: float, delivery_discount: DeliveryDiscount|null, delivery_discount_amount: float}
     */
    public function delivery(User $user, UserAddress $address, Collection $restaurants, float $subtotal): array
    {
        $city = $address->city;

        $distances = $restaurants->map(fn (Restaurant $restaurant) => Geo::haversineKm(
            (float) $restaurant->latitude,
            (float) $restaurant->longitude,
            (float) $address->latitude,
            (float) $address->longitude,
        ));

        $maxDistanceKm = $distances->max() ?? 0;
        $restaurantCount = $restaurants->count();

        $pricingRule = null;
        if ($city->pricing_type->value === 'distance_based') {
            $pricingRule = DeliveryPricingRule::query()
                ->where('city_id', $city->id)
                ->where('is_active', true)
                ->where(fn ($q) => $q->whereNull('service_zone_id')->orWhere('service_zone_id', $address->service_zone_id))
                ->where('min_distance_km', '<=', $maxDistanceKm)
                ->where('max_distance_km', '>=', $maxDistanceKm)
                ->orderByDesc('service_zone_id')
                ->first();
            $deliveryBaseFee = (float) ($pricingRule->fee ?? $address->serviceZone->delivery_fee ?? 0);
        } else {
            $deliveryBaseFee = (float) ($address->serviceZone->delivery_fee ?? 0);
        }

        // doc 97 — a place in another town (New Damietta, ordered from Gamasa) adds its
        // surcharge on top of the area fee. It is the captain's trip out there, so no
        // free-delivery offer waives it: those waive the area fee and the extra stops.
        $surcharge = Restaurant::surchargeOf($restaurants);
        $deliveryBaseFee = round($deliveryBaseFee + $surcharge, 2);

        $extraStopFee = (float) (Setting::query()->where('key', 'delivery.extra_stop_fee')->value('value') ?? 10);
        $extraStopFeeTotal = round($extraStopFee * max(0, $restaurantCount - 1), 2);

        // doc 107 — 0 is «no offer», never «free from 0»: it made every basket free.
        $freeDeliveryOver = FreeDeliveryThreshold::of($pricingRule->free_delivery_over ?? null)
            ?? FreeDeliveryThreshold::of($address->serviceZone->free_delivery_over ?? null);
        $freeDeliveryApplied = $freeDeliveryOver !== null && $subtotal >= $freeDeliveryOver;

        // «خلي اول اورد للحساب توصيل مجاني» — operator, 2026-09-08. The platform's
        // own welcome offer, so it sits here beside the zone's own threshold and not
        // in the promo branch: there is no code to type and nothing to enter wrong. It
        // is reported separately from `free_delivery_applied` because the two are
        // different sentences on `CUS-21` — «طلبك تعدّى الحد» and «أول طلب لك» — and
        // because only one of them can be true again next week.
        $firstOrderFree = FirstOrderPerk::appliesTo($user);

        // Operator, 2026-12-11 — a live delivery discount takes its percentage off the area
        // fee and the extra stops (never the far-place surcharge, never the food). A fee
        // already waived has nothing to take off.
        $deliveryDiscount = null;
        $deliveryDiscountAmount = 0.0;

        if (! $freeDeliveryApplied && ! $firstOrderFree) {
            $deliveryDiscount = DeliveryDiscounts::bestFor($restaurants->map(fn (Restaurant $r) => $r->id));

            if ($deliveryDiscount !== null) {
                $areaOff = DeliveryDiscounts::off(max(0.0, $deliveryBaseFee - $surcharge), $deliveryDiscount->percent);
                $stopsOff = DeliveryDiscounts::off($extraStopFeeTotal, $deliveryDiscount->percent);
                $deliveryBaseFee = round($deliveryBaseFee - $areaOff, 2);
                $extraStopFeeTotal = round($extraStopFeeTotal - $stopsOff, 2);
                $deliveryDiscountAmount = round($areaOff + $stopsOff, 2);

                if ($deliveryDiscountAmount <= 0) {
                    $deliveryDiscount = null;
                    $deliveryDiscountAmount = 0.0;
                }
            }
        }

        $deliveryFee = $freeDeliveryApplied || $firstOrderFree
            ? $surcharge
            : round($deliveryBaseFee + $extraStopFeeTotal, 2);

        return [
            'distances' => $distances,
            'max_distance_km' => (float) $maxDistanceKm,
            'pricing_rule' => $pricingRule,
            'delivery_base_fee' => $deliveryBaseFee,
            'surcharge' => $surcharge,
            'extra_stop_fee' => $extraStopFee,
            'extra_stop_fee_total' => $extraStopFeeTotal,
            'free_delivery_applied' => $freeDeliveryApplied,
            'first_order_free' => $firstOrderFree,
            'delivery_fee' => $deliveryFee,
            'delivery_discount' => $deliveryDiscount,
            'delivery_discount_amount' => $deliveryDiscountAmount,
        ];
    }

    /**
     * The 422 `POST /orders` and `POST /scheduled-orders` answer with: the first blocker's
     * code and sentence, every blocker in `meta.blockers` — and, for `cash_not_allowed`,
     * the limit and the total it was compared with beside them.
     *
     * @param  non-empty-list<array<string, mixed>>  $blockers
     */
    public static function refusal(array $blockers): ApiException
    {
        $first = $blockers[0];
        $meta = ['blockers' => $blockers];

        if ($first['code'] === CashLimit::CODE) {
            $meta += ['cash_max_total' => $first['cash_max_total'], 'total' => $first['total'], 'open_cash_total' => $first['open_cash_total'] ?? 0.0];
        }

        return new ApiException($first['code'], $first['message'], 422, meta: $meta);
    }

    /** doc 08 §4 — POST /promo/validate: strict, throws on any invalidity. */
    public function validatePromo(User $user, Cart $cart, UserAddress $address, string $code): PromoCode
    {
        $restaurantSubtotals = $this->restaurantSubtotals($cart);

        [$promo, $valid, $reason] = $this->resolvePromo($code, $user, $address, $restaurantSubtotals);

        if (! $promo) {
            throw new ApiException('promo_invalid', 'كود الخصم غير صحيح', 422);
        }

        if (! $valid) {
            throw new ApiException($reason, self::promoMessage($reason, $promo), 422);
        }

        return $promo;
    }

    /** The sentence for a promo refusal; `$promo` is null when no code has that text. */
    public static function promoMessage(?string $reason, ?PromoCode $promo): string
    {
        if ($promo === null) {
            return 'كود الخصم غير صحيح';
        }

        return match ($reason) {
            'promo_expired' => 'انتهت صلاحية كود الخصم',
            'promo_usage_exceeded' => 'تم استخدام كود الخصم للحد الأقصى المسموح',
            'promo_no_longer_applicable' => self::placesSentence($promo),
            'below_min_order' => 'السلة لم تصل بعد للحد الأدنى لاستخدام الكود',
            'promo_invalid' => 'كود الخصم غير صالح لهذا الطلب',
            default => 'كود الخصم غير صالح',
        };
    }

    /**
     * doc 111 — `POST /orders` and `POST /scheduled-orders` with a code the quote could not
     * apply: refused with the same code and sentence `POST /promo/validate` gives, for a
     * promo code and an invite code alike. Before, both were dropped without a word and the
     * order went through at full price — and an existing promo code that was not valid was
     * still stamped on the basket and counted as used.
     *
     * @param  array<string, mixed>  $quote  what {@see price()} returned
     */
    public static function promoRefusal(array $quote): ?ApiException
    {
        $promo = $quote['promo'] ?? null;

        if ($promo === null || ($promo['valid'] ?? false) === true) {
            return null;
        }

        $reason = $promo['reason'] ?? 'promo_invalid';

        $message = ($promo['kind'] ?? 'promo') === 'referral'
            ? Referrals::message($reason)
            : self::promoMessage($reason, $quote['promo_code_id'] === null ? null : PromoCode::query()->find($quote['promo_code_id']));

        return new ApiException($reason, $message, 422, meta: ['promo_code' => $promo['code'] ?? null]);
    }

    /**
     * doc 111 D-182 — `POST /promo/validate` for an invite code: null when the text is a
     * promo code or nobody's invite code (the promo path answers then), the discount when it
     * applies, and the refusal — in the promo error shape — when it does not.
     *
     * @return array{code: string, discount: float}|null
     *
     * @throws ApiException
     */
    public function validateReferral(User $user, Cart $cart, string $code): ?array
    {
        if (PromoCode::query()->where('code', trim($code))->where('is_active', true)->exists()) {
            return null;
        }

        $referrer = Referrals::referrerFor($code);

        if ($referrer === null) {
            return null;
        }

        $subtotal = round($this->restaurantSubtotals($cart)->sum(), 2);
        $refusal = Referrals::refusal($user, $referrer, $subtotal);

        if ($refusal !== null) {
            throw new ApiException($refusal, Referrals::message($refusal), 422);
        }

        return ['code' => (string) $referrer->referral_code, 'discount' => Referrals::discountOn($subtotal)];
    }

    /** @return array{0: ?PromoCode, 1: bool, 2: ?string} */
    private function resolvePromo(string $code, User $user, UserAddress $address, Collection $restaurantSubtotals): array
    {
        $promo = PromoCode::query()->where('code', trim($code))->where('is_active', true)->first();

        if (! $promo) {
            return [null, false, 'promo_invalid'];
        }

        // doc 111 D-182 — an inviter's reward code is theirs alone.
        if (! $promo->isUsableBy($user)) {
            return [$promo, false, 'promo_invalid'];
        }

        if (($promo->starts_at && $promo->starts_at->isFuture()) || ($promo->ends_at && $promo->ends_at->isPast())) {
            return [$promo, false, 'promo_expired'];
        }

        $discountedIds = self::discountedIds($promo, $restaurantSubtotals);

        // doc 96 — checked before the minimum, so a code for another place says whose
        // it is rather than «لم تصل للحد الأدنى».
        if ($discountedIds === []) {
            return [$promo, false, 'promo_no_longer_applicable'];
        }

        // …and the minimum is judged on the dishes the code discounts.
        if (round($restaurantSubtotals->only($discountedIds)->sum(), 2) < (float) $promo->min_order_value) {
            return [$promo, false, 'below_min_order'];
        }

        if ($promo->usage_limit_total !== null && $promo->used_count >= $promo->usage_limit_total) {
            return [$promo, false, 'promo_usage_exceeded'];
        }

        if ($promo->usage_limit_per_user !== null) {
            $usedByUser = $promo->usages()->where('user_id', $user->id)->count();
            if ($usedByUser >= $promo->usage_limit_per_user) {
                return [$promo, false, 'promo_usage_exceeded'];
            }
        }

        if ($promo->first_order_only && $user->orderGroups()->exists()) {
            return [$promo, false, 'promo_usage_exceeded'];
        }

        if ($promo->restrict_city_ids && ! in_array($address->city_id, $promo->restrict_city_ids, true)) {
            return [$promo, false, 'promo_invalid'];
        }

        if ($promo->restrict_zone_ids && ! in_array($address->service_zone_id, $promo->restrict_zone_ids, true)) {
            return [$promo, false, 'promo_invalid'];
        }

        return [$promo, true, null];
    }

    /**
     * Each place's share of the basket, options included (doc 78) — the same numbers
     * `price()` charges, keyed by restaurant id.
     *
     * @return Collection<int, float>
     */
    public function restaurantSubtotals(Cart $cart): Collection
    {
        return $cart->items()->with(['product', 'options.productOption.group'])->get()
            ->groupBy('restaurant_id')
            ->map(fn (Collection $lines) => $lines->sum(function ($item) {
                ['unit' => $unit, 'options_total' => $extras] = LinePrice::ofCartOptions($item->product, $item->options);

                return ($unit + $extras) * $item->quantity;
            }));
    }

    /**
     * doc 96 — the basket's places the code discounts.
     *
     * @param  Collection<int, float>  $restaurantSubtotals
     * @return list<int>
     */
    public static function discountedIds(PromoCode $promo, Collection $restaurantSubtotals): array
    {
        return $restaurantSubtotals->keys()
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $promo->appliesToRestaurant($id))
            ->values()
            ->all();
    }

    /**
     * The amount a percent or fixed code takes off, from the dishes of the places it
     * covers only. Zero for free delivery — that code waives the fee instead.
     *
     * @param  Collection<int, float>  $restaurantSubtotals
     */
    public static function discountOn(PromoCode $promo, Collection $restaurantSubtotals): float
    {
        if ($promo->type->value === 'free_delivery') {
            return 0.0;
        }

        $base = round($restaurantSubtotals->only(self::discountedIds($promo, $restaurantSubtotals))->sum(), 2);

        $amount = $promo->type->value === 'percent'
            ? round($base * ((float) $promo->value / 100), 2)
            : round((float) $promo->value, 2);

        if ($promo->max_discount !== null) {
            $amount = min($amount, (float) $promo->max_discount);
        }

        return min($amount, $base);
    }

    /** «هذا الكود خاص بـ تكة ومعروف» — the customer is told where the code works. */
    private static function placesSentence(PromoCode $promo): string
    {
        $names = Restaurant::query()->whereIn('id', $promo->restaurantIds())->orderBy('name_ar')->pluck('name_ar');

        if ($names->isEmpty()) {
            return 'كود الخصم لا ينطبق على مطاعم السلة الحالية';
        }

        $list = $names->count() > 3
            ? $names->take(3)->implode('، ').' وأماكن أخرى'
            : $names->join('، ', ' و');

        return 'هذا الكود خاص بـ '.$list.' فقط';
    }

    /**
     * Each place's share of the discount, the delivery fee and the service fee, split
     * pro-rata by subtotal with every rounding remainder on the largest subtotal (doc 08
     * §4) — the discount's only among the places the code covers (doc 96).
     *
     * Pure: no query, no setting. `price()` and an amendment's re-price (doc 99 D-172) both
     * read it, so there is one piece of arithmetic for the money on a sub-order.
     *
     * @param  Collection<int|string, float>  $restaurantSubtotals  keyed by restaurant id, in the basket's order
     * @param  list<int>  $discountedIds
     * @return Collection<int, array{restaurant_id: int, subtotal: float, discount_share: float, delivery_fee_share: float, platform_fee_share: float}> keyed by restaurant id
     */
    public function shares(Collection $restaurantSubtotals, float $discountAmount, array $discountedIds, float $deliveryFee, float $platformFee): Collection
    {
        $subtotal = round($restaurantSubtotals->sum(), 2);
        $discountBase = round($restaurantSubtotals->only($discountedIds)->sum(), 2);

        $groups = $restaurantSubtotals->map(function ($value, $restaurantId) use ($subtotal, $discountAmount, $discountedIds, $discountBase, $deliveryFee, $platformFee) {
            $lineSubtotal = round((float) $value, 2);
            $share = $subtotal > 0 ? $lineSubtotal / $subtotal : 0;
            $discountShare = $discountBase > 0 && in_array((int) $restaurantId, $discountedIds, true)
                ? $lineSubtotal / $discountBase
                : 0;

            return [
                'restaurant_id' => (int) $restaurantId,
                'subtotal' => $lineSubtotal,
                'discount_share' => round($discountAmount * $discountShare, 2),
                'delivery_fee_share' => round($deliveryFee * $share, 2),
                'platform_fee_share' => round($platformFee * $share, 2),
            ];
        })->values();

        $groups = $this->assignRoundingRemainder($groups, 'discount_share', $discountAmount, $discountedIds);
        $groups = $this->assignRoundingRemainder($groups, 'delivery_fee_share', $deliveryFee);
        $groups = $this->assignRoundingRemainder($groups, 'platform_fee_share', $platformFee);

        return $groups->keyBy('restaurant_id');
    }

    /**
     * doc 99 D-172 — a placed basket re-priced after a place changed one of its sub-orders.
     *
     * The same rules as checkout, applied to what checkout already fixed: the delivery fee,
     * the far-place surcharge in it, the service fee and a carried fee stay exactly as they
     * were stored (the customer was quoted them and nothing about the trip changed); the
     * discount is taken again by the code's own rules and places (doc 96) — a code whose
     * places' dishes fall below its minimum no longer discounts; and every share is split
     * by {@see shares()}.
     *
     * A basket that carried no discount gets none: `promo_code_id` is also written for a
     * code that was refused at checkout, and re-pricing must never grant one.
     *
     * @param  array<int, float>  $newSubtotals  sub-order id => its subtotal after the change; the others keep theirs
     * @return array{group: array{subtotal: float, discount_amount: float, delivery_fee: float, platform_fee: float, outstanding_fees: float, total: float}, orders: array<int, array{subtotal: float, discount_share: float, delivery_fee_share: float, platform_fee_share: float, total: float}>}
     */
    public function repriceGroup(OrderGroup $group, array $newSubtotals): array
    {
        $all = $group->orders()->orderBy('group_sequence')->orderBy('id')
            ->get(['id', 'restaurant_id', 'subtotal', 'discount_share', 'status']);

        // doc 102 — a cancelled sub-order carries only its food ({@see BasketFees}); the
        // fees are spread over the places still on the basket, and the cancelled food stays
        // in the basket's subtotal and total exactly as the cancellation left it.
        $cancelled = $all->filter(fn (Order $order) => $order->status === OrderStatus::Cancelled);
        $orders = $all->diff($cancelled)->values();
        $cancelledSubtotal = round((float) $cancelled->sum('subtotal'), 2);
        $cancelledDiscount = round((float) $cancelled->sum('discount_share'), 2);

        $byRestaurant = $orders->mapWithKeys(fn (Order $order) => [
            (int) $order->restaurant_id => round((float) ($newSubtotals[$order->id] ?? $order->subtotal), 2),
        ]);

        $discountAmount = 0.0;
        $discountedIds = $byRestaurant->keys()->map(fn ($id) => (int) $id)->all();

        if ((float) $group->discount_amount > 0 && $group->promo_code_id !== null && ($promo = PromoCode::query()->find($group->promo_code_id)) !== null) {
            $discountedIds = self::discountedIds($promo, $byRestaurant);
            $base = round($byRestaurant->only($discountedIds)->sum(), 2);

            if ($discountedIds !== [] && $base >= (float) $promo->min_order_value) {
                $discountAmount = self::discountOn($promo, $byRestaurant);
            }
        } elseif ((float) $group->discount_amount > 0
            && ($referral = Referral::query()->where('order_group_id', $group->id)->where('status', '!=', Referral::VOID)->first()) !== null) {
            // doc 111 D-182 — the friend's discount as it was given, never more than the food.
            $discountAmount = round(max(0.0, min((float) $referral->friend_discount, $byRestaurant->sum())), 2);
        }

        $deliveryFee = round((float) $group->delivery_fee, 2);
        $platformFee = round((float) $group->platform_fee, 2);
        $outstanding = round((float) $group->outstanding_fees, 2);
        $subtotal = round($byRestaurant->sum() + $cancelledSubtotal, 2);

        $shares = $this->shares($byRestaurant, $discountAmount, $discountedIds, $deliveryFee, $platformFee);
        $discountAmount = round($discountAmount + $cancelledDiscount, 2);

        $perOrder = [];
        foreach ($orders as $order) {
            $share = $shares[(int) $order->restaurant_id];
            $perOrder[$order->id] = [
                'subtotal' => $share['subtotal'],
                'discount_share' => $share['discount_share'],
                'delivery_fee_share' => $share['delivery_fee_share'],
                'platform_fee_share' => $share['platform_fee_share'],
                'total' => round($share['subtotal'] - $share['discount_share'] + $share['delivery_fee_share'] + $share['platform_fee_share'], 2),
            ];
        }

        return [
            'group' => [
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'delivery_fee' => $deliveryFee,
                'platform_fee' => $platformFee,
                'outstanding_fees' => $outstanding,
                'total' => round($subtotal - $discountAmount + $deliveryFee + $platformFee + $outstanding, 2),
            ],
            'orders' => $perOrder,
        ];
    }

    /** @param  list<int>|null  $onlyIds  the groups allowed to carry it — doc 96, a code's own places */
    private function assignRoundingRemainder(Collection $groups, string $field, float $total, ?array $onlyIds = null): Collection
    {
        $candidates = $onlyIds === null
            ? $groups
            : $groups->filter(fn ($group) => in_array((int) $group['restaurant_id'], $onlyIds, true));

        if ($candidates->isEmpty()) {
            return $groups;
        }

        $sum = round($groups->sum($field), 2);
        $remainder = round($total - $sum, 2);

        if (abs($remainder) < 0.01) {
            return $groups;
        }

        $largestId = $candidates->sortByDesc('subtotal')->first()['restaurant_id'];

        return $groups->map(function ($group) use ($largestId, $field, $remainder) {
            if ($group['restaurant_id'] === $largestId) {
                $group[$field] = round($group[$field] + $remainder, 2);
            }

            return $group;
        });
    }
}
