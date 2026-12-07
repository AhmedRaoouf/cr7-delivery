<?php

namespace App\Http\Controllers\Api\Restaurant;

use App\Enums\MediaField;
use App\Enums\PrescriptionStatus;
use App\Http\Controllers\Concerns\HandlesUploads;
use App\Http\Controllers\Controller;
use App\Http\Requests\Restaurant\UpdateRestaurantMeRequest;
use App\Support\ApiResponse;
use App\Support\Prescriptions\PrescriptionRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** doc 08 §6 — GET/PATCH /restaurant/me, POST /restaurant/open-status. */
class RestaurantMeController extends Controller
{
    use HandlesUploads;

    public function show(Request $request): JsonResponse
    {
        $restaurant = $request->user()->restaurant()->with(['city', 'serviceZone', 'cuisines'])->firstOrFail();

        return ApiResponse::success([
            ...$restaurant->toArray(),
            'is_open_now' => $restaurant->isOpenNow(),
            'is_24_7' => (bool) $restaurant->is_24_7,
            'pending_count' => $restaurant->orders()->where('status', 'pending')->count(),
            // doc 112 — the dashboard draws «الروشتات» for a pharmacy only.
            'store_category_slug' => $restaurant->storeCategory?->slug,
            'accepts_prescriptions' => PrescriptionRequests::accepts($restaurant),
            'pending_prescriptions_count' => PrescriptionRequests::isPharmacy($restaurant)
                ? $restaurant->prescriptionRequests()->where('status', PrescriptionStatus::Pending->value)->count()
                : 0,
        ]);
    }

    public function update(UpdateRestaurantMeRequest $request): JsonResponse
    {
        $restaurant = $request->user()->restaurant()->firstOrFail();

        $data = $request->validated();
        $data = $this->withPublicUpload($data, $request, 'logo', 'restaurants', $restaurant, MediaField::RestaurantLogo);
        $data = $this->withPublicUpload($data, $request, 'cover', 'restaurants', $restaurant, MediaField::RestaurantCover);
        // D-58's «المنيو» pill finally has a way in. Images or a PDF; a PDF
        // arrives as one file and is stored as one image per page.
        $data = $this->withPublicSheets($data, $request, 'menu_sheets', 'menus', $restaurant);

        $restaurant->update($data);

        return ApiResponse::success($restaurant->fresh(), 'تم تحديث بيانات المطعم بنجاح');
    }

    public function openStatus(Request $request): JsonResponse
    {
        $validated = $request->validate(['is_open' => ['required', 'boolean']]);
        $restaurant = $request->user()->restaurant()->firstOrFail();

        $restaurant->update(['is_open_manual' => $validated['is_open']]);

        $activeCount = $restaurant->orders()->whereNotIn('status', ['pending', 'delivered', 'cancelled'])->count();

        // `is_open_now` as well as the flag that was just written, because they can
        // disagree: switching «مفتوح» on outside today's window sets the manual flag and
        // changes nothing a customer sees. `RES-19` told the operator «المطعم مفتوح
        // الآن» and then kept the header on «مغلق», which reads as the switch being
        // broken rather than as the hours being the reason.
        return ApiResponse::success([
            'is_open_manual' => $restaurant->is_open_manual,
            'is_open_now' => $restaurant->fresh()->isOpenNow(),
            'active_orders_count' => $activeCount,
        ]);
    }

    public function openingHours(Request $request): JsonResponse
    {
        $restaurant = $request->user()->restaurant()->firstOrFail();

        return ApiResponse::success([
            'is_24_7' => (bool) $restaurant->is_24_7,
            'hours' => $restaurant->openingHours()->orderBy('weekday')->get(),
        ]);
    }

    /**
     * «مفتوح 24 ساعة» first, a week of windows second.
     *
     * Operator, 2026-09-07: «مواعيد المطعم مفتوح يعني خليها 24 ساعة دي default… بدل ما
     * أختار الساعة هنا وأختار الساعة هنا». So the switch is the primary control and the
     * seven rows only matter when it is off — `hours` is required only then, and the
     * rows already stored are left alone while it is on, so switching back does not lose
     * a week somebody spent typing.
     *
     * Each row then has three shapes rather than two. Operator, 2026-09-07: «يحدد
     * مثلاً يوم الحد 24 ساعة مفتوح، يوم الاتنين مقفول خالص… يبقى فيه زرار إجازة
     * مثلاً». `is_24h` is the first, `is_closed` the second, a pair of times the
     * third. `is_closed` wins, so a holiday cannot also be open all day.
     */
    public function updateOpeningHours(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'is_24_7' => ['nullable', 'boolean'],
            'hours' => ['exclude_if:is_24_7,true', 'required', 'array', 'size:7'],
            'hours.*.weekday' => ['required', 'integer', 'between:0,6'],
            // The API itself answers «08:00:00»; a client that sends a stored row back
            // unchanged must not be refused for the seconds it was handed.
            'hours.*.opens_at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'hours.*.closes_at' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'hours.*.is_closed' => ['nullable', 'boolean'],
            'hours.*.is_24h' => ['nullable', 'boolean'],
        ]);

        $restaurant = $request->user()->restaurant()->firstOrFail();

        $alwaysOpen = (bool) ($validated['is_24_7'] ?? false);
        $restaurant->update(['is_24_7' => $alwaysOpen]);

        foreach ($validated['hours'] ?? [] as $entry) {
            $restaurant->openingHours()->updateOrCreate(
                ['weekday' => $entry['weekday']],
                [
                    'opens_at' => isset($entry['opens_at']) ? substr($entry['opens_at'], 0, 5) : null,
                    'closes_at' => isset($entry['closes_at']) ? substr($entry['closes_at'], 0, 5) : null,
                    'is_closed' => $entry['is_closed'] ?? false,
                    // A day that is open round the clock, and a day that is a
                    // holiday, are the two answers the week could not give.
                    // «‎24‎ ساعة» wins over a pair of times, and a closed day
                    // cannot also be open all day.
                    'is_24h' => ! ($entry['is_closed'] ?? false) && ($entry['is_24h'] ?? false),
                ],
            );
        }

        return ApiResponse::success([
            'is_24_7' => $alwaysOpen,
            'hours' => $restaurant->openingHours()->orderBy('weekday')->get(),
        ], 'تم تحديث ساعات العمل بنجاح');
    }
}
