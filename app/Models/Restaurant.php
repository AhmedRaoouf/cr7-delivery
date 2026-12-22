<?php

namespace App\Models;

use App\Enums\MenuLayout;
use App\Support\BusinessTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Restaurant extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id', 'city_id', 'service_zone_id', 'name_ar', 'name_en',
        'description_ar', 'description_en', 'slug', 'logo', 'cover', 'phone',
        'whatsapp', 'address', 'latitude', 'longitude', 'commission_rate',
        'settlement_starts_on', 'settlement_every_days',
        'min_order_value', 'delivery_surcharge', 'avg_prep_minutes', 'eta_min_minutes', 'eta_max_minutes',
        'is_open_manual', 'is_active',
        'is_verified', 'is_featured', 'direct_orders_enabled', 'amendments_enabled', 'starts_without_waiting', 'menu_layout',
        'store_category_id', 'is_24_7',
        'sort_order', 'price_band', 'tagline_ar', 'tagline_en', 'menu_sheets', 'brand_color',
    ];

    protected function casts(): array
    {
        return [
            'menu_layout' => MenuLayout::class,
            'menu_sheets' => 'array',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'commission_rate' => 'decimal:2',
            'settlement_starts_on' => 'date:Y-m-d',
            'settlement_every_days' => 'integer',
            'min_order_value' => 'decimal:2',
            'delivery_surcharge' => 'decimal:2',
            'rating_avg' => 'decimal:2',
            'rating_pinned' => 'decimal:2',
            'is_open_manual' => 'boolean',
            'is_active' => 'boolean',
            'is_verified' => 'boolean',
            'is_featured' => 'boolean',
            'direct_orders_enabled' => 'boolean',
            'amendments_enabled' => 'boolean',
            'starts_without_waiting' => 'boolean',
            'is_24_7' => 'boolean',
            'first_published_at' => 'datetime',
        ];
    }

    /**
     * doc 99 §5 — D-173: the first time a place is saved active it is «published», and
     * that moment is never moved again. Switching it off and on, renaming it or changing
     * its picture leave it alone, so the welcome rating cannot be had twice.
     *
     * A new row with no `is_active` at all is active (the column defaults to true).
     */
    protected static function booted(): void
    {
        // doc 104 — a place's statement cycle follows its rate: the day a rate first goes
        // above zero is the day its first period starts, unless the office named another;
        // back to zero ends the cycle, so a rate set again later starts a fresh one rather
        // than sweeping up the months it was free.
        static::saving(function (Restaurant $restaurant): void {
            if (! $restaurant->isDirty('commission_rate')) {
                return;
            }

            $rate = (float) $restaurant->getAttribute('commission_rate');
            $before = $restaurant->exists ? (float) $restaurant->getOriginal('commission_rate') : 0.0;

            if ($rate <= 0) {
                $restaurant->settlement_starts_on = null;
            } elseif ($before <= 0 && ! $restaurant->isDirty('settlement_starts_on')) {
                $restaurant->settlement_starts_on = BusinessTime::now()->toDateString();
            } elseif ($restaurant->getAttribute('settlement_starts_on') === null) {
                $restaurant->settlement_starts_on = BusinessTime::now()->toDateString();
            }
        });

        static::saving(function (Restaurant $restaurant): void {
            // A row loaded with a partial select says nothing about either column.
            if ($restaurant->exists && ! array_key_exists('first_published_at', $restaurant->getAttributes())) {
                return;
            }

            if ($restaurant->getAttribute('first_published_at') !== null) {
                return;
            }

            $active = $restaurant->exists
                ? $restaurant->getAttribute('is_active')
                : ($restaurant->getAttribute('is_active') ?? true);

            if ($active) {
                $restaurant->first_published_at = now();
            }
        });
    }

    /** A cleared field on the form means «no surcharge», and the column is NOT NULL. */
    public function setDeliverySurchargeAttribute(mixed $value): void
    {
        $this->attributes['delivery_surcharge'] = $value === null || $value === '' ? 0 : $value;
    }

    /**
     * doc 97 — what the places in one basket add to the area fee. The largest, not
     * the sum: one captain makes one trip out to the far town whatever is collected there.
     *
     * @param  iterable<Restaurant|null>  $restaurants
     */
    public static function surchargeOf(iterable $restaurants): float
    {
        $max = 0.0;
        foreach ($restaurants as $restaurant) {
            $max = max($max, (float) ($restaurant?->delivery_surcharge ?? 0));
        }

        return round($max, 2);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function serviceZone(): BelongsTo
    {
        return $this->belongsTo(ServiceZone::class);
    }

    /** doc 112 — the prescriptions customers sent this pharmacy. */
    public function prescriptionRequests(): HasMany
    {
        return $this->hasMany(PrescriptionRequest::class);
    }

    public function storeCategory(): BelongsTo
    {
        return $this->belongsTo(StoreCategory::class);
    }

    public function placeGroups(): BelongsToMany
    {
        return $this->belongsToMany(PlaceGroup::class, 'place_group_restaurant');
    }

    public function cuisines(): BelongsToMany
    {
        return $this->belongsToMany(Cuisine::class, 'cuisine_restaurant');
    }

    public function servedZones(): BelongsToMany
    {
        return $this->belongsToMany(ServiceZone::class, 'service_zone_restaurant');
    }

    public function openingHours(): HasMany
    {
        return $this->hasMany(RestaurantOpeningHour::class);
    }

    public function menuCategories(): HasMany
    {
        return $this->hasMany(MenuCategory::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function complaints(): HasMany
    {
        return $this->hasMany(Complaint::class);
    }

    public function ratings(): MorphMany
    {
        return $this->morphMany(Rating::class, 'rateable');
    }

    /** doc 08 §4 — is_open_now = the manual switch AND (no hours set, or today's window covers now). */
    /**
     * The delivery window the customer is shown, in minutes.
     *
     * The shop's own numbers win; the zone's average is the fallback for a shop
     * that has published neither. Setting only one end publishes a single
     * figure rather than half a range — «‎35‎ دقيقة», not «‎35‎ إلى null».
     *
     * @return array{0: int|null, 1: int|null}
     */
    public function etaWindow(): array
    {
        $min = $this->eta_min_minutes;
        $max = $this->eta_max_minutes;

        if ($min !== null || $max !== null) {
            $min ??= $max;
            $max ??= $min;

            // A window entered backwards is a typo, not an empty set.
            return $min <= $max ? [(int) $min, (int) $max] : [(int) $max, (int) $min];
        }

        $zone = $this->serviceZone;
        if ($zone === null) {
            return [null, null];
        }

        return [max(5, $zone->avg_delivery_minutes - 10), $zone->avg_delivery_minutes + 10];
    }

    /**
     * doc 108 — open places before closed ones, as the first `ORDER BY` term, so a list
     * that keeps the closed places (they show «مغلق الآن») never leads with one. The rule
     * is {@see scopeOpenNow()}'s own, as a subquery.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpenFirst(Builder $query): Builder
    {
        $table = $this->getTable();
        $open = static::query()->openNow()->select($table.'.id');

        return $query->orderByRaw(
            'case when '.$table.'.id in ('.$open->toSql().') then 0 else 1 end',
            $open->getBindings(),
        );
    }

    /**
     * Batch 68 — {@see isOpenNow()} as a `WHERE`, so a list can filter on it and still
     * count and page correctly.
     *
     * `GET /restaurants?filter[open_now]=1` used to fetch a page and then drop the closed
     * places from it in PHP: a page of twenty came back with six, `meta.total` still
     * counted all forty, and the scroll stopped on a list that had more behind it. The
     * rule is the method's, clause for clause — the manual switch, round-the-clock, a
     * week with no row for today, a 24-hour day, a closed day, and a shift that runs
     * past midnight — on the same Cairo wall clock ({@see BusinessTime}).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOpenNow(Builder $query, bool $open = true): Builder
    {
        $clock = BusinessTime::now();
        $weekday = $clock->dayOfWeek;
        $now = $clock->format('H:i:s');
        $table = $this->getTable();

        $today = fn ($q) => $q->from('restaurant_opening_hours as h')
            ->whereColumn('h.restaurant_id', $table.'.id')
            ->where('h.weekday', $weekday);

        $isOpen = function (Builder $q) use ($today, $now, $table): void {
            $q->where($table.'.is_open_manual', true)
                ->where($table.'.is_active', true)
                ->where(function ($hours) use ($today, $now, $table) {
                    $hours->where($table.'.is_24_7', true)
                        ->orWhereNotExists(fn ($none) => $today($none->selectRaw('1')))
                        ->orWhereExists(fn ($row) => $today($row->selectRaw('1'))
                            ->where(fn ($shift) => $shift
                                ->where('h.is_24h', true)
                                ->orWhere(fn ($timed) => $timed
                                    ->where('h.is_closed', false)
                                    ->whereNotNull('h.opens_at')
                                    ->whereNotNull('h.closes_at')
                                    ->where(fn ($window) => $window
                                        // Past midnight: «من 10:00 حتى 02:00» is one window.
                                        ->where(fn ($late) => $late
                                            ->whereColumn('h.closes_at', '<', 'h.opens_at')
                                            ->where(fn ($either) => $either
                                                ->where('h.opens_at', '<=', $now)
                                                ->orWhere('h.closes_at', '>=', $now)))
                                        ->orWhere(fn ($day) => $day
                                            ->whereColumn('h.closes_at', '>=', 'h.opens_at')
                                            ->where('h.opens_at', '<=', $now)
                                            ->where('h.closes_at', '>=', $now))))));
                });
        };

        return $open ? $query->where($isOpen) : $query->whereNot($isOpen);
    }

    public function isOpenNow(): bool
    {
        if (! $this->is_open_manual || ! $this->is_active) {
            return false;
        }

        // «مفتوح 24 ساعة» is the default and it is a real answer, not an empty week.
        // A shop that keeps no hours row already read as open — but one that kept a
        // stale week from before the operator flipped the switch did not, and the
        // switch is the thing they just told us to believe.
        if ($this->is_24_7) {
            return true;
        }

        // `BusinessTime`, not `now()`. Opening hours are a clock on a wall in Gamasa and
        // the server runs UTC, so this compared 10:00 Cairo against 07:00 UTC and read
        // every restaurant as closed from 04:00 to 12:00 local — the switch in the header
        // wrote `is_open_manual = true`, the API answered 200, and the label still said
        // «المطعم مغلق». The weekday has to move with the hour: at 01:00 Cairo it is still
        // the previous day in UTC, which is a different row.
        $clock = BusinessTime::now();

        $today = $this->relationLoaded('openingHours')
            ? $this->openingHours->firstWhere('weekday', $clock->dayOfWeek)
            : $this->openingHours()->where('weekday', $clock->dayOfWeek)->first();

        if (! $today) {
            return true;
        }

        // One day of the week, round the clock — «يوم الحد 24 ساعة مفتوح».
        // Checked before the times, because a 24-hour day is allowed to carry
        // none.
        if ($today->is_24h) {
            return true;
        }

        if ($today->is_closed || ! $today->opens_at || ! $today->closes_at) {
            return false;
        }

        $now = $clock->format('H:i:s');

        // A shift that closes before it opens runs past midnight — «من ‪10:00‬ حتى
        // ‪02:00‬» is one window, not an empty one. Compared as two halves rather
        // than one range, or a beach-town kitchen reads as closed all evening.
        if ($today->closes_at < $today->opens_at) {
            return $now >= $today->opens_at || $now <= $today->closes_at;
        }

        return $now >= $today->opens_at && $now <= $today->closes_at;
    }
}
