<?php

namespace App\Http\Controllers\Api\Restaurant;

use App\Enums\PrescriptionStatus;
use App\Http\Controllers\Concerns\FiltersLists;
use App\Http\Controllers\Concerns\StreamsPrescriptionImages;
use App\Http\Controllers\Controller;
use App\Http\Resources\Shared\PrescriptionRequestResource;
use App\Models\PrescriptionRequest;
use App\Support\ApiResponse;
use App\Support\Prescriptions\PrescriptionReasons;
use App\Support\Prescriptions\PrescriptionRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * doc 112 — «الروشتات» on the pharmacy's dashboard: the inbox, the photos, the price or
 * the reason. A request of another place answers 404, never 403.
 */
class PrescriptionController extends Controller
{
    use FiltersLists;
    use StreamsPrescriptionImages;

    public function __construct(private readonly PrescriptionRequests $prescriptions) {}

    public function index(Request $request): JsonResponse
    {
        $place = $request->user()->restaurant;
        abort_if($place === null, 404);

        $params = $this->listParams($request);

        $query = PrescriptionRequest::query()
            ->with(['restaurant', 'customer', 'order'])
            ->where('restaurant_id', $place->id);

        $this->whereInList($query, 'status', $params->enum('status', array_column(PrescriptionStatus::cases(), 'value')));
        $this->whereBetweenDates($query, 'created_at', $params->dates());

        // Open requests by their clock (the one about to run out first), the rest newest first.
        $page = $query
            ->orderByRaw("case when status in ('pending','quoted') then 0 else 1 end")
            ->orderByRaw("case when status in ('pending','quoted') then expires_at end asc")
            ->orderByDesc('id')
            ->paginate($params->perPage());

        $counts = PrescriptionRequest::query()
            ->where('restaurant_id', $place->id)
            ->whereIn('status', PrescriptionStatus::openValues())
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return $this->paginated(
            $page,
            PrescriptionRequestResource::list($page->items(), PrescriptionRequestResource::RESTAURANT, $request),
            ['counts' => [
                'pending' => (int) ($counts[PrescriptionStatus::Pending->value] ?? 0),
                'quoted' => (int) ($counts[PrescriptionStatus::Quoted->value] ?? 0),
            ]],
        );
    }

    public function show(Request $request, PrescriptionRequest $prescription): JsonResponse
    {
        $this->ensureOwned($request, $prescription);

        return ApiResponse::success($this->present($request, $prescription));
    }

    public function image(Request $request, PrescriptionRequest $prescription, int $index): StreamedResponse
    {
        $this->ensureOwned($request, $prescription);

        return $this->streamImage($prescription, $index);
    }

    public function quote(Request $request, PrescriptionRequest $prescription): JsonResponse
    {
        $this->ensureOwned($request, $prescription);

        $validated = $request->validate([
            'total' => ['required', 'numeric', 'gt:0', 'max:'.PrescriptionRequests::MAX_QUOTE_TOTAL],
            'prep_minutes' => ['required', 'integer'],
            'items' => ['nullable', 'array', 'max:30'],
            'items.*.name' => ['required', 'string', 'max:120'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:99'],
            'items.*.price' => ['nullable', 'numeric', 'min:0', 'max:'.PrescriptionRequests::MAX_QUOTE_TOTAL],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $rx = $this->prescriptions->quote($request->user(), $prescription, $validated);

        return ApiResponse::success($this->present($request, $rx), 'تم إرسال عرض السعر إلى العميل');
    }

    public function decline(Request $request, PrescriptionRequest $prescription): JsonResponse
    {
        $this->ensureOwned($request, $prescription);

        $validated = $request->validate([
            'reason_code' => ['required', 'string', Rule::in(PrescriptionReasons::pharmacyCodes())],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $rx = $this->prescriptions->declineByPharmacy($prescription, $validated['reason_code'], $validated['note'] ?? null);

        return ApiResponse::success($this->present($request, $rx), 'تم إبلاغ العميل بالاعتذار');
    }

    /** @return array<string, mixed> */
    private function present(Request $request, PrescriptionRequest $rx): array
    {
        $rx->loadMissing(['restaurant', 'customer', 'order']);

        return (new PrescriptionRequestResource($rx, PrescriptionRequestResource::RESTAURANT))->toArray($request);
    }

    private function ensureOwned(Request $request, PrescriptionRequest $prescription): void
    {
        $place = $request->user()->restaurant;
        abort_unless($place !== null && (int) $prescription->restaurant_id === (int) $place->id, 404);
    }
}
