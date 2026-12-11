<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DeliveryDiscountRequest;
use App\Models\DeliveryDiscount;
use App\Models\Restaurant;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

/**
 * Operator, 2026-12-11 — «عايزين يعملوا الدليفري نص السعر … يحدد نسبة الخصم بتاع الدليفري
 * ويتطبق». GET|POST|PATCH|DELETE /admin/delivery-discounts[/{id}].
 */
class DeliveryDiscountController extends Controller
{
    public function index(): JsonResponse
    {
        $list = DeliveryDiscount::query()->latest('id')->limit(200)->get();

        return ApiResponse::success(self::present($list)->values());
    }

    public function store(DeliveryDiscountRequest $request): JsonResponse
    {
        $discount = DeliveryDiscount::create([
            ...$request->validated(),
            'created_by' => $request->user()->id,
        ]);

        return ApiResponse::success(self::present(collect([$discount->fresh()]))->first(), 'تم إنشاء خصم التوصيل', status: 201);
    }

    public function update(DeliveryDiscountRequest $request, DeliveryDiscount $deliveryDiscount): JsonResponse
    {
        $deliveryDiscount->update($request->validated());

        return ApiResponse::success(self::present(collect([$deliveryDiscount->fresh()]))->first(), 'تم تحديث خصم التوصيل');
    }

    public function destroy(DeliveryDiscount $deliveryDiscount): JsonResponse
    {
        $deliveryDiscount->delete();

        return ApiResponse::success(message: 'تم حذف خصم التوصيل');
    }

    /**
     * @param  Collection<int, DeliveryDiscount>  $list
     * @return Collection<int, array<string, mixed>>
     */
    private static function present(Collection $list): Collection
    {
        $ids = $list->flatMap(fn (DeliveryDiscount $d) => $d->restaurant_ids ?? [])->map(fn ($id) => (int) $id)->unique()->values();
        $names = $ids->isEmpty()
            ? collect()
            : Restaurant::query()->whereIn('id', $ids)->get(['id', 'name_ar'])->keyBy('id');

        return $list->map(fn (DeliveryDiscount $d) => [
            'id' => $d->id,
            'title_ar' => $d->title_ar,
            'percent' => $d->percent,
            'restaurant_ids' => $d->coversAllPlaces() ? null : array_values(array_map('intval', $d->restaurant_ids)),
            'restaurants' => $d->coversAllPlaces() ? [] : collect($d->restaurant_ids)
                ->map(fn ($id) => $names->get((int) $id))
                ->filter()
                ->map(fn (Restaurant $r) => ['id' => $r->id, 'name_ar' => $r->name_ar])
                ->values()
                ->all(),
            'starts_at' => $d->starts_at?->toIso8601ZuluString(),
            'ends_at' => $d->ends_at?->toIso8601ZuluString(),
            'is_active' => $d->is_active,
            'captain_full_pay' => $d->captain_full_pay,
            'status' => $d->status(),
            'created_at' => $d->created_at?->toIso8601ZuluString(),
        ]);
    }
}
