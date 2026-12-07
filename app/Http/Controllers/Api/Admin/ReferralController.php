<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\FiltersLists;
use App\Http\Controllers\Controller;
use App\Models\Referral;
use App\Support\Lists\ListSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** doc 111 D-182 — GET /admin/referrals: «الدعوات» under التسويق (promos.view). */
class ReferralController extends Controller
{
    use FiltersLists;

    public function index(Request $request): JsonResponse
    {
        $params = $this->listParams($request);
        $sort = $params->sort(['created_at', 'rewarded_at', 'status'], '-created_at');

        $query = Referral::query()->with([
            'referrer:id,name,phone,referral_code',
            'referred:id,name,phone',
            'orderGroup:id,group_number,rollup_status,total,discount_amount,placed_at',
            'rewardPromoCode:id,code,value,used_count,usage_limit_total,ends_at',
        ]);

        $this->whereInList($query, 'referrals.status', $params->enum('status', [Referral::PENDING, Referral::REWARDED, Referral::VOID]));

        if (($referrers = $params->ids('referrer_id')) !== []) {
            $query->whereIn('referrer_id', $referrers);
        }

        $this->whereBetweenDates($query, 'referrals.created_at', $params->dates());

        if (($term = $params->search()) !== '') {
            $query->where(function ($q) use ($term) {
                $q->where('referrals.code', 'like', '%'.strtoupper($term).'%')
                    ->orWhereHas('referrer', fn ($u) => ListSearch::apply($u, $term, ['names' => ['name'], 'phones' => ['phone']]))
                    ->orWhereHas('referred', fn ($u) => ListSearch::apply($u, $term, ['names' => ['name'], 'phones' => ['phone']]));
            });
        }

        $page = $sort->apply($query, [])->paginate($params->perPage());

        $rows = $page->getCollection()->map(fn (Referral $r) => [
            'id' => $r->id,
            'code' => $r->code,
            'status' => $r->status,
            'friend_discount' => (float) $r->friend_discount,
            'referrer' => $r->referrer === null ? null : ['id' => $r->referrer->id, 'name' => $r->referrer->name, 'phone' => $r->referrer->phone],
            'referred' => $r->referred === null ? null : ['id' => $r->referred->id, 'name' => $r->referred->name, 'phone' => $r->referred->phone],
            'order_group' => $r->orderGroup === null ? null : [
                'id' => $r->orderGroup->id,
                'group_number' => $r->orderGroup->group_number,
                'rollup_status' => $r->orderGroup->rollup_status,
                'total' => (float) $r->orderGroup->total,
                'placed_at' => $r->orderGroup->placed_at,
            ],
            'reward' => $r->rewardPromoCode === null ? null : [
                'id' => $r->rewardPromoCode->id,
                'code' => $r->rewardPromoCode->code,
                'amount' => (float) $r->rewardPromoCode->value,
                'ends_at' => $r->rewardPromoCode->ends_at,
                'used' => $r->rewardPromoCode->usage_limit_total !== null && (int) $r->rewardPromoCode->used_count >= (int) $r->rewardPromoCode->usage_limit_total,
            ],
            'created_at' => $r->created_at,
            'rewarded_at' => $r->rewarded_at,
            'voided_at' => $r->voided_at,
        ])->values();

        return $this->paginated($page, $rows, sort: $sort);
    }
}
