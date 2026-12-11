<?php

namespace App\Actions\Customer;

use App\Enums\OrderStatus;
use App\Enums\OrderStatusActorType;
use App\Enums\PromoCostBearer;
use App\Exceptions\ApiException;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\UserAddress;
use App\Support\BusinessTime;
use App\Support\Catalog\LinePrice;
use App\Support\CheckoutAddress;
use App\Support\CheckoutPricer;
use App\Support\OrderNumber;
use App\Support\Otp;
use App\Support\Referrals;
use App\Support\ReviewAccess;
use App\Support\SettingsCatalog;
use Illuminate\Support\Facades\DB;

/**
 * doc 08 §4 — POST /orders. doc 04 §7 — every order is created `pending`, cash or
 * online alike; the payment gate stays closed until every restaurant answers.
 */
class CreateOrderAction
{
    public function __construct(private readonly CheckoutPricer $pricer) {}

    /**
     * @param  Cart|null  $cart  the basket to place. Defaults to the customer's live one;
     *                           a scheduled order passes the scratch cart it was rebuilt
     *                           into, so releasing one at 18:00 cannot consume whatever
     *                           the customer happens to be shopping for at 18:00.
     */
    public function execute(User $user, array $data, string $idempotencyKey, ?Cart $cart = null): OrderGroup
    {
        ReviewAccess::refuseRealWork($user);

        $existing = OrderGroup::query()->where('idempotency_key', $idempotencyKey)->where('user_id', $user->id)->first();
        if ($existing) {
            return $existing->load(['orders.restaurant', 'payment']);
        }

        $cart ??= $user->cart()->firstOrCreate([]);
        if ($cart->items()->count() === 0) {
            throw new ApiException('cart_empty', 'السلة فارغة', 422);
        }

        // D-83 — the two names ride into the snapshot, so the relations are
        // loaded with the row rather than lazily inside the transaction.
        $address = CheckoutAddress::find($user, $data['address_id'], ['city', 'serviceZone']);

        $quote = $this->pricer->price($user, $cart, $address, $data['promo_code'] ?? null, $data['payment_method']);

        if ($quote['blockers'] !== []) {
            throw CheckoutPricer::refusal($quote['blockers']);
        }

        // doc 111 — a typed code that does not apply is refused, not silently dropped.
        if (($promoRefusal = CheckoutPricer::promoRefusal($quote)) !== null) {
            throw $promoRefusal;
        }

        $addressSnapshot = self::addressSnapshot($address);

        return DB::transaction(function () use ($user, $cart, $data, $idempotencyKey, $address, $quote, $addressSnapshot) {
            $group = OrderGroup::create([
                'group_number' => OrderNumber::pending($idempotencyKey),
                'idempotency_key' => $idempotencyKey,
                'origin' => 'app',
                'user_id' => $user->id,
                'address_id' => $address->id,
                'city_id' => $address->city_id,
                'service_zone_id' => $address->service_zone_id,
                'payment_method' => $data['payment_method'],
                'restaurant_count' => $quote['restaurant_count'],
                'dispatch_mode' => $quote['dispatch_mode'],
                'delivery_address_text' => $address->composeText(),
                'delivery_contact_phone' => $address->resolvedContactPhone($user),
                'delivery_latitude' => $address->latitude,
                'delivery_longitude' => $address->longitude,
                'max_distance_km' => $quote['max_distance_km'],
                'delivery_pricing_rule_id' => $quote['delivery_pricing_rule_id'],
                'subtotal' => $quote['subtotal'],
                'discount_amount' => $quote['discount_amount'],
                'promo_code_id' => $quote['promo_code_id'],
                'delivery_base_fee' => $quote['delivery_base_fee'],
                'extra_stop_fee_total' => $quote['extra_stop_fee_total'],
                'delivery_fee' => $quote['delivery_fee'],
                'delivery_discount_id' => $quote['delivery_discount_id'] ?? null,
                'delivery_discount_amount' => $quote['delivery_discount_amount'] ?? 0,
                // D-63 — snapshot. Changing `platform.order_fee` afterwards must not
                // re-price an order already placed.
                'platform_fee' => $quote['platform_fee'],
                // The balance this basket is collecting, snapshotted with the
                // rest of the money. It is cleared on the account below, in the
                // same transaction, so the fee is carried by exactly one order.
                'outstanding_fees' => $quote['outstanding_fees'],
                'total' => $quote['total'],
                'rollup_status' => 'pending',
                'customer_note' => $data['customer_note'] ?? null,
                'delivery_instructions' => $data['delivery_instructions'] ?? null,
                'placed_at' => now(),
            ]);

            $groupNumber = OrderNumber::forGroup($group->id);
            $group->update(['group_number' => $groupNumber]);

            // doc 111 D-182 — the friend's first basket on an invite code. Checked again under
            // the row lock: two baskets a second apart must not both take the discount.
            if (($referral = $quote['referral'] ?? null) !== null) {
                $friend = User::query()->whereKey($user->id)->lockForUpdate()->first();

                if ($friend->referred_by_user_id !== null) {
                    throw new ApiException(Referrals::NOT_FIRST_ORDER, Referrals::message(Referrals::NOT_FIRST_ORDER), 422);
                }

                Referrals::record($user, User::query()->findOrFail($referral['referrer_id']), $referral['code'], $group, $referral['discount']);
            }

            // doc 103 — a code whose cost the place agreed to bear.
            $placeBearsDiscount = $quote['promo_code_id'] !== null
                && PromoCode::query()->find($quote['promo_code_id'])?->cost_bearer === PromoCostBearer::Restaurant;

            $cartItemsByRestaurant = $cart->items()->with(['product', 'restaurant', 'options.productOption.group'])->get()->groupBy('restaurant_id');

            foreach ($quote['groups'] as $sequence => $groupQuote) {
                $restaurantId = $groupQuote['restaurant_id'];
                $lines = $cartItemsByRestaurant[$restaurantId];
                $restaurant = $lines->first()->restaurant;

                $groupSequence = $sequence + 1;
                $orderNumber = OrderNumber::forSubOrder($groupNumber, $groupSequence);

                $subOrder = Order::create([
                    'order_group_id' => $group->id,
                    'origin' => 'app',
                    'order_number' => $orderNumber,
                    'group_sequence' => $groupSequence,
                    'idempotency_key' => $idempotencyKey.'-'.$groupSequence,
                    'user_id' => $user->id,
                    'restaurant_id' => $restaurant->id,
                    'city_id' => $address->city_id,
                    'service_zone_id' => $address->service_zone_id,
                    'status' => OrderStatus::Pending,
                    'payment_method' => $data['payment_method'],
                    'restaurant_name_snapshot' => $restaurant->name_ar,
                    // DRV-13 names the person the captain is delivering to.
                    'customer_name_snapshot' => $user->name,
                    'delivery_address_text' => $address->composeText(),
                    'delivery_contact_phone' => $address->resolvedContactPhone($user),
                    'delivery_latitude' => $address->latitude,
                    'delivery_longitude' => $address->longitude,
                    'distance_km' => $groupQuote['distance_km'],
                    'delivery_pricing_rule_id' => $quote['delivery_pricing_rule_id'],
                    'subtotal' => $groupQuote['subtotal'],
                    'discount_share' => $groupQuote['discount_share'],
                    'delivery_fee_share' => $groupQuote['delivery_fee_share'],
                    // Operator, 2026-12-11 — the delivery discount the captain is still paid on.
                    'delivery_discount_share' => $groupQuote['delivery_discount_share'] ?? 0,
                    'platform_fee_share' => $groupQuote['platform_fee_share'],
                    'total' => round(
                        $groupQuote['subtotal']
                        - $groupQuote['discount_share']
                        + $groupQuote['delivery_fee_share']
                        + $groupQuote['platform_fee_share'],
                        2,
                    ),
                    'min_order_value_snapshot' => $restaurant->min_order_value,
                    /*
                     * doc 103 — the place's commission on its food, at the rate its row
                     * holds now. D-75 had zeroed every rate and pinned the snapshot to 0;
                     * the owners now sign a rate per place (قرية الناقر: 5 %), so the row
                     * is read again. A place with no contract stays on 0.
                     */
                    'commission_rate_snapshot' => round((float) $restaurant->commission_rate, 2),
                    'commission_amount' => Order::commissionOn((float) $groupQuote['subtotal'], (float) $restaurant->commission_rate),
                    // doc 103 — the part of the discount the place pays for.
                    'place_discount' => $placeBearsDiscount ? $groupQuote['discount_share'] : 0,
                    // doc 05 §8 — pickup_otp is generated now; delivery_otp is generated later,
                    // at picked_up, so the customer's code cannot leak before the driver has the food.
                    'pickup_otp' => Otp::orderCode(),
                    // D-108 — the two switches as they stand now. A switch flipped on
                    // `ADM-46` mid-shift must not strand an order already on the road.
                    'pickup_code_required' => SettingsCatalog::bool('orders.pickup_code_required'),
                    'delivery_code_required' => SettingsCatalog::bool('orders.delivery_code_required'),
                    // D-105 — why the fee is zero, when it is, so every screen can say it.
                    'free_delivery_reason' => $quote['free_delivery_reason'] ?? ($quote['first_order_free_applied'] ? 'first_order' : ($quote['free_delivery_applied'] ? 'threshold' : null)),
                    // D-101 — the address as it was typed, not the live row the customer
                    // may edit or delete before the captain arrives.
                    'delivery_address_snapshot' => $addressSnapshot,
                    'business_date' => BusinessTime::date(),
                    'customer_note' => $data['customer_note'] ?? null,
                    'delivery_instructions' => $data['delivery_instructions'] ?? null,
                    'placed_at' => now(),
                ]);

                foreach ($lines as $item) {
                    // doc 78 — a `final` choice is the unit; the snapshot keeps that, so
                    // `unit_price + Σ price_delta` stays the line for every reader.
                    ['unit' => $unitPrice, 'options_total' => $optionsTotal] = LinePrice::ofCartOptions($item->product, $item->options);

                    $orderItem = $subOrder->items()->create([
                        'product_id' => $item->product->id,
                        'product_name_ar_snapshot' => $item->product->name_ar,
                        'product_name_en_snapshot' => $item->product->name_en,
                        'product_image_snapshot' => $item->product->image,
                        'unit_price_snapshot' => $unitPrice,
                        'options_total' => $optionsTotal,
                        'quantity' => $item->quantity,
                        'line_total' => ($unitPrice + $optionsTotal) * $item->quantity,
                        'note' => $item->note,
                    ]);

                    foreach ($item->options as $option) {
                        $orderItem->options()->create([
                            'product_option_id' => $option->productOption->id,
                            'group_name_snapshot' => $option->productOption->group->name_ar,
                            'group_name_en_snapshot' => $option->productOption->group->name_en,
                            'option_name_ar_snapshot' => $option->productOption->name_ar,
                            'option_name_en_snapshot' => $option->productOption->name_en,
                            'price_delta_snapshot' => LinePrice::lineDelta($option->productOption),
                            'price_mode_snapshot' => $option->productOption->group->price_mode->value,
                            'option_price_snapshot' => LinePrice::shownPrice($option->productOption, $option->productOption->group, LinePrice::effective($item->product)),
                        ]);
                    }
                }

                $subOrder->statusHistory()->create([
                    'from_status' => null,
                    'to_status' => OrderStatus::Pending->value,
                    'actor_type' => OrderStatusActorType::Customer,
                    'actor_id' => $user->id,
                ]);

                if ($group->promo_code_id) {
                    $group->promoCode->usages()->create([
                        'user_id' => $user->id,
                        'order_id' => $subOrder->id,
                        'discount_amount' => $groupQuote['discount_share'],
                    ]);
                }
            }

            if ($group->promo_code_id) {
                $group->promoCode->increment('used_count');
            }

            $group->payment()->create([
                'user_id' => $user->id,
                'method' => $data['payment_method'],
                'provider' => 'manual',
                'status' => 'pending',
                'amount' => 0,
            ]);

            // The balance is now this order's problem, not the account's. Cleared
            // inside the same transaction as the row that carries it, so there is
            // no window where a second checkout could charge it twice.
            // `forceFill`, because `outstanding_fees` is deliberately **not**
            // fillable: it is money the server owns, and a column a request
            // could mass-assign is a column a customer could zero.
            if ($quote['outstanding_fees'] > 0) {
                $user->forceFill(['outstanding_fees' => 0])->save();
            }

            $cart->items()->delete();

            return $group->load(['orders.restaurant', 'payment']);
        });
    }

    /**
     * D-101 — the address as it was typed, frozen onto the order. Shared with a
     * prescription's order (doc 112), so both read the same on every screen.
     *
     * @param  UserAddress  $address  with `serviceZone` and `city` loaded
     * @return array<string, mixed>
     */
    public static function addressSnapshot(UserAddress $address): array
    {
        return [
            'address_id' => $address->id,
            'label' => $address->label?->value ?? $address->label,
            'title' => $address->title,
            'street' => $address->street,
            'building' => $address->building,
            'floor' => $address->floor,
            'apartment' => $address->apartment,
            'landmark' => $address->landmark,
            'area' => $address->serviceZone?->name_ar,
            'area_en' => $address->serviceZone?->name_en,
            'city' => $address->city?->name_ar,
            'zone_id' => $address->service_zone_id,
            'city_id' => $address->city_id,
        ];
    }
}
