<?php

namespace App\Http\Resources\Customer;

use App\Models\StoreCategory;
use App\Support\Catalog\RatingBadge;
use App\Support\DeliveryDiscounts;
use App\Support\FreeDeliveryThreshold;
use App\Support\Geo;
use App\Support\Locale;
use App\Support\Media\MediaLibrary;
use App\Support\Prescriptions\PrescriptionRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** doc 08 §4 — GET /restaurants/{id}: full profile + opening hours + computed delivery fee & ETA. */
class RestaurantDetailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = Locale::current($request);
        $lat = $request->float('lat') ?: null;
        $lng = $request->float('lng') ?: null;

        $zone = $this->serviceZone;

        return [
            'id' => $this->id,
            'name' => $this->{"name_{$locale}"},
            'description' => $this->{"description_{$locale}"},
            'slug' => $this->slug,
            'logo' => $this->logo,
            'cover' => MediaLibrary::orPlaceholder($this->cover),
            'phone' => $this->phone,
            'whatsapp' => $this->whatsapp,
            'address' => $this->address,
            'latitude' => (float) $this->latitude,
            'longitude' => (float) $this->longitude,
            'cuisines' => $this->whenLoaded('cuisines', fn () => $this->cuisines->pluck("name_{$locale}")),
            // «مطعم» · «صيدلية» · «كافيه» — it replaced the delivery fee on the
            // card and in the header strip, so the detail screen has to carry it
            // too or the header changes the moment the fetch lands.
            'store_category' => $this->whenLoaded('storeCategory', fn () => $this->storeCategory === null ? null : [
                'id' => $this->storeCategory->id,
                'slug' => $this->storeCategory->slug,
                'name' => $this->storeCategory->{"name_{$locale}"},
                'icon' => $this->storeCategory->icon,
            ]),
            // doc 112 D-184 — «أرسل الروشتة» on a pharmacy's page.
            'accepts_prescriptions' => PrescriptionRequests::accepts($this->resource),
            // doc 99 §5 — the true average; an app before 1.0.24 is sent the welcome 5.0
            // here (its only field), and `PublicCache` keeps that body apart.
            'rating_avg' => RatingBadge::ratingAvgFor($this->resource, $request),
            'rating_count' => $this->rating_count,
            // doc 99 §5–§6 — what the customer sees beside the name.
            'rating_badge' => RatingBadge::for($this->resource),
            // doc 99 §8 — D-176: rows (`list`) or the two-column shelf (`grid`).
            'product_layout' => StoreCategory::layoutOf($this->storeCategory),
            // Operator, 2026-12-11 — a live delivery discount on this place lowers the
            // fee the card prints; `delivery_fee_before` is the price it replaced.
            'delivery_fee' => $zone?->delivery_fee !== null
                ? DeliveryDiscounts::after((float) $zone->delivery_fee, DeliveryDiscounts::percentFor($this->id))
                : null,
            'delivery_fee_before' => $zone?->delivery_fee !== null ? (float) $zone->delivery_fee : null,
            'delivery_discount_percent' => DeliveryDiscounts::percentFor($this->id),
            // doc 97 — added to the customer's area fee when this place is in the basket.
            'delivery_surcharge' => (float) $this->delivery_surcharge,
            'free_delivery_over' => FreeDeliveryThreshold::of($zone?->free_delivery_over),
            // The shop's own window when it publishes one, the zone's estimate
            // otherwise — see `Restaurant::etaWindow()`.
            'delivery_time_min' => $this->etaWindow()[0],
            'delivery_time_max' => $this->etaWindow()[1],
            'min_order_value' => (float) $this->min_order_value,
            'distance_km' => ($lat && $lng) ? round(Geo::haversineKm((float) $this->latitude, (float) $this->longitude, $lat, $lng), 2) : null,
            'is_open_now' => $this->isOpenNow(),
            'is_24_7' => (bool) $this->is_24_7,
            'menu_layout' => $this->menu_layout,
            'price_band' => $this->price_band,
            'tagline' => $this->{"tagline_{$locale}"},
            'brand_color' => $this->brand_color,
            // D-58 — the printed sheets the restaurant handed us, shown whole in their
            // own section behind pill 0 («المنيو»). Never cropped (doc 09 §imagery).
            'menu_sheets' => $this->menu_sheets ?? [],
            'opening_hours' => $this->whenLoaded('openingHours', fn () => $this->openingHours->map(fn ($h) => [
                'weekday' => $h->weekday,
                'opens_at' => $h->opens_at,
                'closes_at' => $h->closes_at,
                'is_closed' => $h->is_closed,
                'is_24h' => $h->is_24h,
            ])),
        ];
    }
}
