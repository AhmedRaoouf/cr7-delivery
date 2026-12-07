<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\PrescriptionStatus;
use App\Http\Controllers\Concerns\FiltersLists;
use App\Http\Controllers\Concerns\StreamsPrescriptionImages;
use App\Http\Controllers\Controller;
use App\Http\Resources\Shared\PrescriptionRequestResource;
use App\Models\PrescriptionRequest;
use App\Support\AdminScope;
use App\Support\ApiResponse;
use App\Support\Lists\ListSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * doc 112 D-188 — «الروشتات» under الطلبات: read-only. Scoped like orders (D-51): the
 * request carries its delivery address's city and zone, and an out-of-scope id is 404.
 */
class PrescriptionController extends Controller
{
    use FiltersLists;
    use StreamsPrescriptionImages;

    public function index(Request $request): JsonResponse
    {
        $params = $this->listParams($request);
        $sort = $params->sort(['created_at', 'expires_at', 'quote_total'], '-created_at');

        $query = AdminScope::applyToOrders(
            PrescriptionRequest::query()->with(['restaurant', 'customer', 'order']),
            $request->user(),
        );

        $this->whereInList($query, 'prescription_requests.status', $params->enum('status', array_column(PrescriptionStatus::cases(), 'value')));
        $this->whereInList($query, 'prescription_requests.restaurant_id', $params->ids('restaurant_id'));
        $this->whereInList($query, 'prescription_requests.user_id', $params->ids('customer_id'));
        $this->whereInList($query, 'prescription_requests.city_id', $params->ids('city_id'));
        $this->whereInList($query, 'prescription_requests.service_zone_id', $params->ids('zone_id'));
        $this->whereBetweenDates($query, 'prescription_requests.created_at', $params->dates());

        ListSearch::apply($query, $params->search(), [
            'refs' => ['reference'],
            'names' => ['delivery_address_text'],
            'relations' => [
                'customer' => ['names' => ['name'], 'phones' => ['phone']],
                'restaurant' => ['names' => ['name_ar', 'name_en']],
            ],
        ]);

        $page = $sort->apply($query, [])->paginate($params->perPage());

        $counts = AdminScope::applyToOrders(PrescriptionRequest::query(), $request->user())
            ->selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status');

        return $this->paginated(
            $page,
            PrescriptionRequestResource::list($page->items(), PrescriptionRequestResource::ADMIN, $request),
            ['counts' => collect(PrescriptionStatus::cases())
                ->mapWithKeys(fn (PrescriptionStatus $s) => [$s->value => (int) ($counts[$s->value] ?? 0)])
                ->all()],
            $sort,
        );
    }

    public function show(Request $request, PrescriptionRequest $prescription): JsonResponse
    {
        $this->ensureInScope($request, $prescription);

        $prescription->load(['restaurant', 'customer', 'order']);

        return ApiResponse::success((new PrescriptionRequestResource($prescription, PrescriptionRequestResource::ADMIN))->toArray($request));
    }

    public function image(Request $request, PrescriptionRequest $prescription, int $index): StreamedResponse
    {
        $this->ensureInScope($request, $prescription);

        return $this->streamImage($prescription, $index);
    }

    private function ensureInScope(Request $request, PrescriptionRequest $prescription): void
    {
        abort_unless(
            AdminScope::applyToOrders(PrescriptionRequest::query(), $request->user())->whereKey($prescription->id)->exists(),
            404,
        );
    }
}
