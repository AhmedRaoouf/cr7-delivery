<?php

namespace App\Support;

use App\Models\Cart;
use App\Models\City;
use App\Models\Restaurant;
use App\Models\ServiceZone;
use App\Support\Catalog\LinePrice;
use App\Support\Catalog\OptionSelection;
use App\Support\Catalog\RatingBadge;
use Illuminate\Http\Request;

/** doc 08 §4 — GET /cart response shape: always grouped by restaurant, even for one restaurant. */
class CartFormatter
{
    public static function format(Cart $cart, Request $request): array
    {
        $locale = Locale::current($request);
        // D-114 — through {@see BasketLimit}, which is the one reader of the limit. This
        // line used to query the row itself and fall back to **3** where the catalogue,
        // the seeder and `BasketLimit` all say **2**, so a deployment that had never
        // written the row let a basket hold three places here while every other screen
        // refused the third. A raw read with its own literal is a second source of truth.
        $maxRestaurants = BasketLimit::maxRestaurants();

        $items = $cart->items()->with(['product.optionGroups.options', 'restaurant.serviceZone', 'options.productOption.group'])->get();
        $itemsByRestaurant = $items->groupBy('restaurant_id');

        $basketIssues = [];
        $groups = $itemsByRestaurant->map(function ($restaurantItems) use ($locale, &$basketIssues) {
            $restaurant = $restaurantItems->first()->restaurant;
            $groupIssues = [];

            if ($restaurant->trashed() || ! $restaurant->is_active || ! $restaurant->isOpenNow()) {
                $groupIssues[] = ['code' => 'restaurant_closed', 'message' => 'المطعم مغلق حاليًا'];
            }

            $lines = $restaurantItems->map(function ($item) use ($locale, &$groupIssues) {
                $product = $item->product;
                // doc 78 — a `final` choice is the unit price; the rest are extras on it.
                ['unit' => $unitPrice, 'options_total' => $optionsTotal] = LinePrice::ofCartOptions($product, $item->options);
                $lineTotal = ($unitPrice + $optionsTotal) * $item->quantity;

                $orderable = $product->isOrderable();

                if (! $orderable) {
                    $groupIssues[] = ['code' => 'product_unavailable', 'message' => 'بعض المنتجات لم تعد متاحة', 'product_id' => $product->id];
                }

                // D-167 — the menu may have moved since the line was added: an option
                // switched off, a required size added. Said on the line, so the basket
                // can reopen that dish's sheet instead of checkout refusing blind.
                $optionIds = $item->options->pluck('product_option_id')->map(fn ($id) => (int) $id)->values()->all();
                $optionsProblem = OptionSelection::problem($product, $optionIds);

                if ($optionsProblem !== null) {
                    $groupIssues[] = [
                        'code' => 'options_invalid',
                        'message' => $optionsProblem['message'],
                        'product_id' => $product->id,
                        'cart_item_id' => $item->id,
                    ];
                }

                return [
                    'id' => $item->id,
                    'product_id' => $product->id,
                    'name' => $product->{"name_{$locale}"},
                    'image' => $product->image,
                    'unit_price' => $unitPrice,
                    'option_ids' => $optionIds,
                    'options' => $item->options->map(fn ($o) => [
                        'id' => $o->productOption->id,
                        'name' => $o->productOption->{"name_{$locale}"},
                        'price_delta' => LinePrice::lineDelta($o->productOption),
                        'price' => LinePrice::shownPrice($o->productOption, $o->productOption->group, LinePrice::effective($product)),
                        'price_mode' => $o->productOption->group?->price_mode?->value ?? 'add',
                        'group_id' => $o->productOption->product_option_group_id,
                        'group_name' => $o->productOption->group?->{"name_{$locale}"},
                        'is_available' => (bool) $o->productOption->is_available,
                    ]),
                    'options_valid' => $optionsProblem === null,
                    'options_issue' => $optionsProblem === null ? null : [
                        'code' => $optionsProblem['code'],
                        'message' => $optionsProblem['message'],
                    ],
                    'options_total' => $optionsTotal,
                    'quantity' => $item->quantity,
                    'line_total' => $lineTotal,
                    'note' => $item->note,
                    'is_available' => $orderable,
                    'price_changed' => false,
                ];
            });

            $subtotal = $lines->sum('line_total');
            $meetsMinOrder = $subtotal >= (float) $restaurant->min_order_value;

            if (! $meetsMinOrder) {
                $groupIssues[] = ['code' => 'below_min_order', 'message' => 'الحد الأدنى للطلب لم يتحقق بعد'];
            }

            return [
                'restaurant' => [
                    'id' => $restaurant->id,
                    'name' => $restaurant->{"name_{$locale}"},
                    'logo' => $restaurant->logo,
                    // doc 99 §6 — the rating beside the name, in the basket too.
                    'rating_badge' => RatingBadge::for($restaurant),
                    'is_open_now' => $restaurant->isOpenNow(),
                    // The basket's «التوصيل خلال …» — the same window the menu prints.
                    'delivery_time_min' => $restaurant->etaWindow()[0],
                    'delivery_time_max' => $restaurant->etaWindow()[1],
                ],
                'items' => $lines->values(),
                'subtotal' => $subtotal,
                'min_order_value' => (float) $restaurant->min_order_value,
                'meets_min_order' => $meetsMinOrder,
                'prep_minutes_estimate' => $restaurant->avg_prep_minutes,
                'issues' => $groupIssues,
            ];
        })->values();

        if ($groups->count() > $maxRestaurants) {
            $basketIssues[] = [
                'code' => 'too_many_restaurants',
                'message' => 'الحد الأقصى لعدد المطاعم في السلة الواحدة '.$maxRestaurants,
            ];
        }

        return [
            'groups' => $groups,
            'restaurant_count' => $groups->count(),
            'max_restaurants' => $maxRestaurants,
            'subtotal' => $groups->sum('subtotal'),
            'line_count' => $items->count(),
            'unit_count' => $items->sum('quantity'),
            // A late-cancellation fee this basket will collect. It has to be
            // visible here rather than only in the quote: a total that jumps by
            // 20 EGP between the basket and the checkout screen, with no line
            // naming it, reads as a bug or a swindle.
            'outstanding_fees' => (float) $cart->user->outstanding_fees,
            // D-81 — the delivery price of the area this basket is heading to.
            //
            // Operator, 2026-09-11: «لما اختار المنطقه … يجدد السعر علي اساسها».
            // The app computed `20 + 10 × (n − 1)` on the device with the zone
            // nowhere in it, so a basket bound for an area priced at 30 said 20
            // until the last screen of checkout. The quote is still what bills;
            // this is the same arithmetic from the same source, published early
            // enough that the basket cannot disagree with it.
            ...self::deliveryEstimate($cart, Restaurant::surchargeOf($itemsByRestaurant->map(fn ($lines) => $lines->first()->restaurant)), DeliveryDiscounts::bestFor($itemsByRestaurant->keys())?->percent ?? 0),
            'issues' => $basketIssues,
        ];
    }

    /**
     * The base fee of the account's default address, with the extra-stop line
     * beside it so the client adds rather than invents.
     *
     * With no address saved yet — every first basket — it is the **cheapest
     * selectable area of the launch city**, which is the lowest true price on
     * the operator's list rather than a number chosen to look good.
     *
     * @return array<string, mixed>
     */
    private static function deliveryEstimate(Cart $cart, float $surcharge, int $discountPercent = 0): array
    {
        // Through the catalogue, so a stored `0` reads as zero rather than as «unset», and
        // the fallback is the declared default rather than a second copy of it here.
        // Operator, 2026-12-11 — a live delivery discount on a place in the basket: the
        // estimate is the price checkout will quote (area fee and stops, not surcharge).
        $extraStopFee = DeliveryDiscounts::after(SettingsCatalog::float('delivery.extra_stop_fee'), $discountPercent);

        $address = $cart->user->defaultAddress()->with('serviceZone')->first()
            ?? $cart->user->addresses()->with('serviceZone')->latest()->first();

        if ($address?->serviceZone !== null) {
            return [
                'delivery_address_id' => $address->id,
                // doc 97 — a far place's surcharge rides on the base, as the quote's does.
                'delivery_base_fee' => round(DeliveryDiscounts::after((float) $address->serviceZone->delivery_fee, $discountPercent) + $surcharge, 2),
                'delivery_surcharge' => $surcharge,
                'extra_stop_fee' => $extraStopFee,
                'delivery_discount_percent' => $discountPercent,
            ];
        }

        $city = City::query()->where('is_active', true)->orderBy('sort_order')->first();
        $cheapest = $city === null
            ? null
            : ZoneLocator::selectableFor($city->id)->sortBy(fn (ServiceZone $zone) => (float) $zone->delivery_fee)->first();

        return [
            'delivery_address_id' => null,
            'delivery_base_fee' => round(DeliveryDiscounts::after((float) ($cheapest?->delivery_fee ?? 0), $discountPercent) + $surcharge, 2),
            'delivery_surcharge' => $surcharge,
            'extra_stop_fee' => $extraStopFee,
            'delivery_discount_percent' => $discountPercent,
        ];
    }
}
