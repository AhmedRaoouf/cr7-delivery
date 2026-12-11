<?php

namespace App\Support\Prescriptions;

use App\Enums\PaymentMethod;
use App\Models\Restaurant;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserAddress;
use App\Support\AddressCompleteness;
use App\Support\CashLimit;
use App\Support\CheckoutPricer;
use App\Support\PaymentMethods;

/**
 * doc 112 D-186 — what a quoted prescription costs the customer, delivered.
 *
 * The food subtotal is the pharmacy's quoted total; everything after it is the checkout's
 * own: the delivery comes from {@see CheckoutPricer::delivery()} (area fee, far-place
 * surcharge, the zone's free-delivery threshold, the first order's free delivery), the
 * service fee is `platform.order_fee` once, a carried late-cancellation fee is added last,
 * and the blockers are the checkout's for the address and the payment method. There is no
 * promo or invite code on a prescription order.
 */
class PrescriptionPricer
{
    public function __construct(private readonly CheckoutPricer $pricer) {}

    /**
     * @param  string|null  $paymentMethod  the method chosen; null on the quote screen, where
     *                                      `payment_methods` says which are available
     * @return array<string, mixed>
     */
    public function price(User $user, Restaurant $place, ?UserAddress $address, float $subtotal, ?string $paymentMethod = null): array
    {
        $subtotal = round($subtotal, 2);
        $outstandingFees = round((float) $user->outstanding_fees, 2);
        $platformFee = round((float) (Setting::query()->where('key', 'platform.order_fee')->value('value') ?? 0), 2);

        if ($address === null) {
            return [
                'subtotal' => $subtotal,
                'delivery_fee' => null,
                'platform_fee' => $platformFee,
                'outstanding_fees' => $outstandingFees,
                'total' => null,
                'free_delivery_reason' => null,
                'payment_methods' => [],
                'cash_max_total' => CashLimit::max(),
                'blockers' => [['code' => 'address_missing', 'message' => 'عنوان التوصيل المحدد لم يعد موجودًا']],
            ];
        }

        $address->loadMissing(['city', 'serviceZone']);

        $delivery = $this->pricer->delivery($user, $address, collect([$place->id => $place]), $subtotal);
        $deliveryFee = round((float) $delivery['delivery_fee'], 2);
        $total = round($subtotal + $deliveryFee + $platformFee + $outstandingFees, 2);

        $blockers = [];

        $missing = AddressCompleteness::missing($address);
        if ($missing !== []) {
            $blockers[] = [
                'code' => 'address_incomplete',
                'message' => AddressCompleteness::sentence($missing),
                'address_id' => $address->id,
                'missing_fields' => $missing,
            ];
        }

        $openCash = CashLimit::openCashTotal($user);

        if ($paymentMethod !== null) {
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

            if ($paymentMethod === PaymentMethod::Cash->value && PaymentMethods::isEnabled(PaymentMethod::Cash) && ! CashLimit::allows($total, $openCash)) {
                $blockers[] = CashLimit::blocker($total, $user, $openCash);
            }
        }

        return [
            'subtotal' => $subtotal,
            'delivery_fee' => $deliveryFee,
            'delivery_base_fee' => $delivery['delivery_base_fee'],
            'delivery_surcharge' => $delivery['surcharge'],
            // Operator, 2026-12-11 — a live delivery discount on this pharmacy.
            'delivery_discount' => $delivery['delivery_discount'] === null ? null : [
                'id' => $delivery['delivery_discount']->id,
                'title' => $delivery['delivery_discount']->title_ar,
                'percent' => $delivery['delivery_discount']->percent,
                'amount' => $delivery['delivery_discount_amount'],
                'fee_before' => round($deliveryFee + $delivery['delivery_discount_amount'], 2),
            ],
            'delivery_discount_id' => $delivery['delivery_discount']?->id,
            'delivery_discount_amount' => $delivery['delivery_discount_amount'],
            'delivery_discount_captain_share' => $delivery['delivery_discount']?->captain_full_pay ? $delivery['delivery_discount_amount'] : 0.0,
            'platform_fee' => $platformFee,
            'outstanding_fees' => $outstandingFees,
            'total' => $total,
            'free_delivery_reason' => match (true) {
                $delivery['first_order_free'] => 'first_order',
                $delivery['free_delivery_applied'] => 'threshold',
                default => null,
            },
            'payment_methods' => PaymentMethods::offeredFor($total, $user, $openCash),
            'cash_max_total' => CashLimit::max(),
            'blockers' => $blockers,
            // For the order row, not the screen.
            'distance_km' => round((float) ($delivery['distances'][$place->id] ?? 0), 2),
            'max_distance_km' => round($delivery['max_distance_km'], 3),
            'delivery_pricing_rule_id' => $delivery['pricing_rule']?->id,
        ];
    }

    /** The money block the customer's screen draws — the row-only keys dropped. */
    public static function forScreen(array $priced): array
    {
        return array_diff_key($priced, array_flip(['distance_km', 'max_distance_km', 'delivery_pricing_rule_id', 'delivery_base_fee']));
    }
}
