<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ErrandStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Shared\PaymentProofResource;
use App\Models\Complaint;
use App\Models\Driver;
use App\Models\ErrandRequest;
use App\Models\Order;
use App\Models\Payment;
use App\Models\ProductPriceRequest;
use App\Models\Setting;
use App\Support\AdminScope;
use App\Support\ApiResponse;
use App\Support\AutoAssign;
use App\Support\BusinessTime;
use App\Support\Catalog\PriceApproval;
use App\Support\DriverPresence;
use App\Support\DriverTrip;
use App\Support\Lists\ListParams;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** doc 08 §7 — dashboard & alerts. */
class DashboardController extends Controller
{
    /** Per kind. The panel is a wake-up call, not a work queue. */
    private const ALERT_LIMIT = 20;

    public function summary(Request $request): JsonResponse
    {
        // «اليوم» is a Cairo day, not a UTC one — see `BusinessTime`.
        [$from, $to] = ListParams::of($request)->dates();
        $from ??= BusinessTime::startOfToday();
        $to ??= Carbon::now();

        $orders = AdminScope::applyToOrders(Order::query(), $request->user())->whereBetween('created_at', [$from, $to]);

        return ApiResponse::success([
            'orders_total' => (clone $orders)->count(),
            'orders_delivered' => (clone $orders)->where('status', 'delivered')->count(),
            'orders_cancelled' => (clone $orders)->where('status', 'cancelled')->count(),
            'gmv' => (float) (clone $orders)->where('status', 'delivered')->sum('subtotal'),
            'commission_total' => (float) (clone $orders)->where('status', 'delivered')->sum('commission_amount'),
            'platform_fees_total' => (float) (clone $orders)->where('status', 'delivered')->sum('platform_fee_share'),
            /*
             * 🔴 «دخل المنصة» left out the platform's actual income.
             *
             * D-70 has said since 2026-09-05 that the platform keeps 15 % of every
             * delivery fee, and `orders.platform_delivery_margin` has carried it per
             * order — but this figure was `commission + service fee`, neither of which
             * the operator charges any more (D-75, 2026-09-11: «عمولة المنصة كلها ‪15‬٪
             * على أي order من فلوس الديليفري، مش عايز حاجة غيرها»). Left alone, the
             * dashboard would have reported a platform that earns **nothing**.
             *
             * The two retired lines stay in the sum rather than being deleted: the
             * historical orders in this table were charged them, and a month that
             * straddles today has to add up.
             */
            'delivery_margin_total' => (float) (clone $orders)->where('status', 'delivered')->sum('platform_delivery_margin'),
            'late_cancellation_fees_total' => (float) (clone $orders)->sum('cancellation_fee'),
            'platform_revenue_total' => (float) (clone $orders)->where('status', 'delivered')->sum('platform_delivery_margin')
                + (float) (clone $orders)->where('status', 'delivered')->sum('commission_amount')
                + (float) (clone $orders)->where('status', 'delivered')->sum('platform_fee_share')
                + (float) (clone $orders)->sum('cancellation_fee'),
            // A «now» figure (doc 103): every live order in scope, whenever it was placed —
            // inside the date range it missed orders from before midnight and read 0 on
            // a past range.
            'active_orders' => AdminScope::applyToOrders(Order::query(), $request->user())->whereNotIn('status', ['delivered', 'cancelled'])->count(),
            // doc 103 — over the place orders only: a direct order carries no food (subtotal
            // 0) and pulled the average down.
            'avg_order_value' => round((float) ((clone $orders)->where('status', 'delivered')->where('origin', '!=', 'restaurant_direct')->avg('subtotal') ?? 0), 2),
            'online_drivers' => AdminScope::applyToDrivers(Driver::query(), $request->user())->where('is_online', true)->count(),
            // doc 99 §1 — D-169: prices waiting for the office, now (not in the date range).
            'pending_price_requests' => $this->canReviewPrices($request)
                ? PriceRequestController::pendingQuery($request)->count()
                : 0,
            // doc 99 §2/§3 — the operations strip on `ADM-02`. «Now» figures, not the
            // date range: who is heard from, and what is waiting for a captain.
            'connected_drivers' => DriverPresence::whereConnected(AdminScope::applyToDrivers(Driver::query(), $request->user()))
                ->where('drivers.is_online', true)
                ->count(),
            'awaiting_assignment' => self::awaitingAssignment(AdminScope::applyToOrders(Order::query(), $request->user()))->count(),
        ]);
    }

    public function charts(Request $request): JsonResponse
    {
        [$from, $to] = ListParams::of($request)->dates();
        $from ??= BusinessTime::startOfDaysAgo(7);
        $to ??= Carbon::now();

        $orders = AdminScope::applyToOrders(Order::query(), $request->user())->whereBetween('created_at', [$from, $to]);

        $localCreatedAt = BusinessTime::sqlLocal('created_at');

        $sales = (clone $orders)->where('status', 'delivered')
            ->selectRaw("DATE({$localCreatedAt}) as date, SUM(subtotal) as gmv, COUNT(*) as orders_count")
            ->groupBy('date')->orderBy('date')->get();

        $statuses = (clone $orders)->selectRaw('status, COUNT(*) as count')->groupBy('status')->pluck('count', 'status');
        // A direct order is the place's phone order: always cash, and not a customer's
        // choice of payment, so it is left out of «طرق الدفع» (doc 103).
        $paymentMethods = (clone $orders)->where('origin', '!=', 'restaurant_direct')->selectRaw('payment_method, COUNT(*) as count')->groupBy('payment_method')->pluck('count', 'payment_method');
        // «ساعات الذروة» is a wall-clock question. In UTC it named 20:00 for a
        // rush the restaurants lived through at 22:00.
        $peakHours = (clone $orders)->selectRaw("HOUR({$localCreatedAt}) as hour, COUNT(*) as count")->groupBy('hour')->orderBy('hour')->pluck('count', 'hour');

        return ApiResponse::success([
            'sales' => $sales,
            // All three are maps and always JSON objects: an empty collection (a week with
            // no orders) serialises as `[]`, and the admin home refused the whole page on
            // it — «تعذر تحميل هذه الشاشة» (2026-10-10). A run of hours from 0 is a list too.
            'statuses' => (object) $statuses->all(),
            'payment_methods' => (object) $paymentMethods->all(),
            'peak_hours' => (object) $peakHours->all(),
        ]);
    }

    public function alerts(Request $request): JsonResponse
    {
        // The same numbers `openAlerts()` publishes, under `ADM-03`'s older names.
        // One source, so the sidebar badge and the dock can never disagree.
        //
        // 🔴 They did disagree. `alertCounts()` has computed six kinds since the
        // errand queue and the complaints dock were added, and this endpoint
        // published four of them — so the badge read «7» over a list of nine,
        // and the two queues that had no number were the two an operator is
        // least likely to be sitting on already.
        $counts = $this->alertCounts($request);

        return ApiResponse::success([
            'restaurant_timeouts' => $counts['restaurant_timeout'],
            'no_driver' => $counts['no_driver'],
            'delivery_issues' => $counts['delivery_issue'],
            'payments_to_verify' => $counts['payment_review'],
            'errands_unclaimed' => $counts['errand_unclaimed'],
            'complaints_open' => $counts['complaint_open'],
            'price_reviews' => $counts['price_review'],
        ]);
    }

    /**
     * `GET /admin/dashboard/open-alerts` — the same four alerts as {@see self::alerts()},
     * but as the rows themselves rather than four numbers.
     *
     * Operator, 2026-09-05: «التنبيهات المفتوحة … لازم أقبلها بسرعة أو أرفضها بسرعة …
     * فما تنفعش تبقى مستخبية». A count tells an operator that something is wrong and
     * then makes them go and find it; a payment awaiting review is worth money and is
     * on a fifteen-minute deadline, and it needs to arrive with its receipt attached
     * and its two buttons on it.
     *
     * Ordered by urgency, then by age: money first, then an order nobody has taken,
     * then a restaurant that never answered, then a delivery in trouble. Capped, because
     * this is a wake-up call and not a work queue — the full lists live on their pages.
     */
    public function openAlerts(Request $request): JsonResponse
    {
        $orders = AdminScope::applyToOrders(Order::query(), $request->user());

        $payments = AdminScope::applyToPayments(Payment::query(), $request->user())
            ->where('status', 'under_review')
            ->whereKeyNot($this->dismissedIds($request, 'payment_review'))
            ->with(['proofs' => fn ($q) => $q->latest(), 'orderGroup:id,group_number,user_id'])
            ->latest()
            ->limit(self::ALERT_LIMIT)
            ->get()
            ->map(fn (Payment $payment) => [
                'kind' => 'payment_review',
                'id' => $payment->id,
                'title' => 'تحويل بانتظار المراجعة',
                'reference' => $payment->orderGroup?->group_number,
                'order_group_id' => $payment->order_group_id,
                'amount' => (float) $payment->amount,
                'method' => $payment->method,
                'deadline_at' => $payment->deadline_at,
                'created_at' => $payment->created_at,
                'href' => '/money/payments',
                // The receipt travels with the alert. Making the operator open a
                // second screen to see the image is the thing that made this slow.
                'receipts' => PaymentProofResource::forAdmin($payment->proofs),
            ]);

        $stranded = self::strandedQuery(clone $orders)
            ->whereKeyNot($this->dismissedIds($request, 'no_driver'))
            ->with('restaurant:id,name_ar')
            ->oldest('dispatch_started_at')
            ->limit(self::ALERT_LIMIT)
            ->get()
            ->map(fn (Order $order) => $this->orderAlert($order, 'no_driver', 'طلب لم نجد له كابتن'));

        $timedOut = (clone $orders)
            ->where('status', 'restaurant_timeout')
            ->whereKeyNot($this->dismissedIds($request, 'restaurant_timeout'))
            ->with('restaurant:id,name_ar')
            ->latest('updated_at')
            ->limit(self::ALERT_LIMIT)
            ->get()
            ->map(fn (Order $order) => $this->orderAlert($order, 'restaurant_timeout', 'المطعم لم يرد على الطلب'));

        $issues = (clone $orders)
            ->where('status', 'delivery_issue')
            ->whereKeyNot($this->dismissedIds($request, 'delivery_issue'))
            ->with('restaurant:id,name_ar')
            ->latest('updated_at')
            ->limit(self::ALERT_LIMIT)
            ->get()
            ->map(fn (Order $order) => $this->orderAlert($order, 'delivery_issue', 'مشكلة في التوصيل'));

        // doc 40 §3 — an errand nobody took. It joins the dock rather than getting its
        // own surface because it is the same question the other four ask: something is
        // waiting on a person and nobody has picked it up. `ErrandDispatcher` pushes once
        // at five minutes; this is what keeps it in front of the operator afterwards.
        $errands = AdminScope::applyToOrders(ErrandRequest::query(), $request->user())
            ->where('status', ErrandStatus::Open->value)
            ->whereNull('driver_id')
            ->whereKeyNot($this->dismissedIds($request, 'errand_unclaimed'))
            ->oldest()
            ->limit(self::ALERT_LIMIT)
            ->get()
            ->map(fn (ErrandRequest $errand) => [
                'kind' => 'errand_unclaimed',
                'id' => $errand->id,
                'title' => 'مشوار بانتظار كابتن',
                'reference' => $errand->reference,
                'order_group_id' => null,
                'amount' => (float) $errand->offered_fee,
                'restaurant' => $errand->pickup_address_text,
                'created_at' => $errand->created_at,
                'href' => '/errands/'.$errand->id,
                'receipts' => [],
            ]);

        // D-53 — a complaint is «something is waiting on a person and nobody has picked
        // it up», which is exactly what this dock is for. It was the one open queue that
        // had no way of reaching an operator who was not already on `ADM-41`.
        $complaints = AdminScope::applyToComplaints(Complaint::query(), $request->user())
            ->awaitingReply()
            ->whereKeyNot($this->dismissedIds($request, 'complaint_open'))
            ->with('user:id,name')
            ->oldest()
            ->limit(self::ALERT_LIMIT)
            ->get()
            ->map(fn (Complaint $complaint) => [
                'kind' => 'complaint_open',
                'id' => $complaint->id,
                'title' => $complaint->priority?->value === 'high'
                    ? 'شكوى عاجلة بانتظار الرد'
                    : 'شكوى بانتظار الرد',
                'reference' => $complaint->ticket_number,
                'order_group_id' => $complaint->order_group_id,
                'amount' => 0.0,
                'restaurant' => $complaint->user?->name,
                'created_at' => $complaint->created_at,
                'href' => '/complaints/'.$complaint->id,
                'receipts' => [],
            ]);

        // doc 99 §1 — D-169: a place's price change the office has not answered. Only for
        // an operator who may answer it; the rest would tap into a 403.
        $prices = ! $this->canReviewPrices($request) ? collect() : PriceRequestController::pendingQuery($request)
            ->whereKeyNot($this->dismissedIds($request, 'price_review'))
            ->with(['product', 'restaurant:id,name_ar'])
            ->oldest()
            ->limit(self::ALERT_LIMIT)
            ->get()
            ->map(fn (ProductPriceRequest $row) => [
                'kind' => 'price_review',
                'id' => $row->id,
                'title' => 'سعر جديد بانتظار الموافقة',
                'reference' => $row->product?->name_ar,
                'order_group_id' => null,
                'amount' => PriceApproval::effectivePrices($row)['requested'],
                'restaurant' => $row->restaurant?->name_ar,
                'created_at' => $row->created_at,
                'href' => '/price-requests/'.$row->id,
                'receipts' => [],
            ]);

        $items = $payments->concat($stranded)->concat($timedOut)->concat($issues)
            ->concat($errands)->concat($complaints)->concat($prices);

        /*
         * The counts are the **true** totals, not `$items->count()`.
         *
         * `items` is capped at `ALERT_LIMIT` per kind because the dock is a wake-up
         * call, not a work queue. Deriving the badge from the capped list made the
         * sidebar and the dock read «20» on a night with 137 stranded orders — a
         * number that stops moving is read as «handled», which is the opposite of
         * what an alert is for. `total > items->count()` is how the client knows to
         * offer the full list.
         */
        $counts = $this->alertCounts($request);
        $total = array_sum($counts);

        return ApiResponse::success([
            'total' => $total,
            'shown' => $items->count(),
            'counts' => $counts,
            'items' => $items->values(),
        ]);
    }

    /** The alert ids this operator has hidden from their own dock, per kind. */
    private function dismissedIds(Request $request, string $kind): array
    {
        return DB::table('alert_dismissals')
            ->where('user_id', $request->user()->id)
            ->where('kind', $kind)
            ->pluck('subject_id')
            ->all();
    }

    /** `POST /admin/dashboard/open-alerts/dismiss` — hide one alert from the caller's dock; the order or complaint is untouched. */
    public function dismissAlert(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:payment_review,no_driver,restaurant_timeout,delivery_issue,errand_unclaimed,complaint_open,price_review'],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        DB::table('alert_dismissals')->insertOrIgnore([
            'user_id' => $request->user()->id,
            'kind' => $data['kind'],
            'subject_id' => $data['id'],
            'created_at' => now(),
        ]);

        return ApiResponse::success(null, 'تم إخفاء التنبيه');
    }

    /**
     * The four open-alert counts, scoped to the operator (D-50).
     *
     * @return array{payment_review:int, no_driver:int, restaurant_timeout:int, delivery_issue:int, errand_unclaimed:int, complaint_open:int, price_review:int}
     */
    private function alertCounts(Request $request): array
    {
        $orders = AdminScope::applyToOrders(Order::query(), $request->user());

        return [
            'payment_review' => AdminScope::applyToPayments(Payment::query(), $request->user())->where('status', 'under_review')->whereKeyNot($this->dismissedIds($request, 'payment_review'))->count(),
            'no_driver' => self::strandedQuery(clone $orders)->whereKeyNot($this->dismissedIds($request, 'no_driver'))->count(),
            'restaurant_timeout' => (clone $orders)->where('status', 'restaurant_timeout')->whereKeyNot($this->dismissedIds($request, 'restaurant_timeout'))->count(),
            'delivery_issue' => (clone $orders)->where('status', 'delivery_issue')->whereKeyNot($this->dismissedIds($request, 'delivery_issue'))->count(),
            'errand_unclaimed' => AdminScope::applyToOrders(ErrandRequest::query(), $request->user())
                ->where('status', ErrandStatus::Open->value)
                ->whereNull('driver_id')
                ->whereKeyNot($this->dismissedIds($request, 'errand_unclaimed'))
                ->count(),
            // Batch 67 — scoped through the linked order, else the reporter
            // (`AdminScope::applyToComplaints`); a global operator still sees them all.
            'complaint_open' => AdminScope::applyToComplaints(Complaint::query(), $request->user())->awaitingReply()->whereKeyNot($this->dismissedIds($request, 'complaint_open'))->count(),
            'price_review' => $this->canReviewPrices($request)
                ? PriceRequestController::pendingQuery($request)->whereKeyNot($this->dismissedIds($request, 'price_review'))->count()
                : 0,
        ];
    }

    /** doc 99 §1 — whether this operator may answer a price request at all. */
    private function canReviewPrices(Request $request): bool
    {
        try {
            return (bool) $request->user()?->checkPermissionTo('products.approve_prices');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * «في طلب مش لاقيين له delivery» — the operator's own words, 2026-09-11, about the
     * one thing the dock has to say and could not.
     *
     * It used to be `status = waiting_for_driver`, which is «the last pass found nobody
     * *new*». An order whose three offers are open and unanswered never reaches that
     * status at all — it stays `searching_driver` for as long as nobody answers — so the
     * orders most in need of an operator were the ones the dock could not see. And an
     * order left on `ready` by an unassign-without-requeue was invisible to both.
     *
     * Now: no captain, still cooking-done or searching, and the search started at least
     * `dispatch.escalate_after_seconds` (‪120‬) ago — the same threshold that pushes, so
     * the dock and the push can never disagree about what counts as stranded.
     */
    private static function strandedQuery(Builder $orders): Builder
    {
        $seconds = (int) (Setting::query()->where('key', 'dispatch.escalate_after_seconds')->value('value') ?? 120);

        // doc 99 §3 — in auto-assign mode a cooking order past its assign time that found
        // nobody is stranded too; its clock starts on the first pass that found nobody.
        $statuses = ['ready', 'searching_driver', 'waiting_for_driver'];

        if (AutoAssign::beforeReady()) {
            $statuses[] = 'preparing';
        }

        return $orders
            ->whereIn('status', $statuses)
            ->whereNull('driver_id')
            ->whereNotNull('dispatch_started_at')
            ->where('dispatch_started_at', '<=', now()->subSeconds(max(30, $seconds)));
    }

    /**
     * doc 99 §3 — orders waiting for a captain right now: searching or waiting for one,
     * and in auto-assign mode the cooking ones already past their assign time.
     *
     * @param  Builder<Order>  $orders
     * @return Builder<Order>
     */
    private static function awaitingAssignment(Builder $orders): Builder
    {
        return $orders
            ->whereNull('driver_id')
            ->where('created_at', '>=', now()->subHours(24))
            ->where(function (Builder $q) {
                $q->whereIn('status', ['searching_driver', 'waiting_for_driver']);

                if (AutoAssign::beforeReady()) {
                    $q->orWhere(fn (Builder $p) => $p
                        ->where('status', 'preparing')
                        ->where(fn (Builder $d) => $d
                            ->whereNull('prep_due_at')
                            ->orWhere('prep_due_at', '<=', now()->addMinutes(AutoAssign::leadMinutes()))));
                }
            });
    }

    private function orderAlert(Order $order, string $kind, string $title): array
    {
        return [
            'kind' => $kind,
            'id' => $order->id,
            'title' => $title,
            'reference' => $order->order_number,
            'order_group_id' => $order->order_group_id,
            'amount' => (float) $order->total,
            'restaurant' => $order->restaurant?->name_ar,
            // Since when, not «last touched». `updated_at` is bumped by every widening
            // pass, so a stranded order looked seconds old for as long as it was
            // stranded — the one figure on the card that has to be true.
            'created_at' => $kind === 'no_driver'
                ? ($order->dispatch_started_at ?? $order->ready_at ?? $order->updated_at)
                : $order->updated_at,
            'href' => '/orders/'.$order->id,
            'receipts' => [],
        ];
    }

    public function liveOrders(Request $request): JsonResponse
    {
        $orders = AdminScope::applyToOrders(Order::query(), $request->user())
            ->whereNotIn('status', ['delivered', 'cancelled'])
            ->with(['restaurant:id,name_ar,latitude,longitude', 'driver:id,user_id,current_lat,current_lng', 'driver.user:id,name'])
            // The app's «جارية» list reads these rows as cards, not only as pins: without
            // the total and the names every card read «‪0‬ ج.م» and «—».
            ->get([
                'id', 'order_number', 'status', 'restaurant_id', 'driver_id', 'delivery_latitude', 'delivery_longitude',
                'total', 'restaurant_name_snapshot', 'customer_name_snapshot', 'guest_customer_name', 'origin',
                'payment_method', 'placed_at', 'created_at',
            ]);

        return ApiResponse::success($orders);
    }

    public function liveDrivers(Request $request): JsonResponse
    {
        $drivers = AdminScope::applyToDrivers(Driver::query(), $request->user())
            ->where('is_online', true)
            ->with('user:id,name')
            // `is_online` is the WHERE above *and* the field the fleet board reads back:
            // `fleetState()` answers `offline` for a captain whose `is_online` is
            // `undefined`, so leaving the column out of the select made `ADM-56` count
            // every online captain as offline — three zeroed tiles, an empty list and a
            // map with no markers, while `ADM-19` beside it showed the same captain
            // «متصل ومتفرغ» because that screen selects the whole row.
            //
            // `select()` before `withCount()`, never `get([...])` after it: `withCount`
            // widens a null column list to `drivers.*`, and `get()`'s list only applies to
            // a query that has none — so the row would have gone out whole, national id
            // and balances included.
            ->select(['id', 'user_id', 'current_lat', 'current_lng', 'location_updated_at', 'active_order_id', 'is_online', 'is_available', 'is_active'])
            // doc 63 §3.6 — «في رحلة (‪2‬)» beside the focus: how many orders the captain carries.
            ->withCount(['orders as trip_count' => fn ($q) => $q->whereIn('status', DriverTrip::STATES)])
            ->get()
            // A captain with no fix has no marker. Serving the zeros put them in
            // the Atlantic off West Africa and stretched `ADM-56`'s camera across
            // an ocean to fit one of them in.
            ->each(function (Driver $driver): void {
                if ($driver->hasFix()) {
                    return;
                }

                $driver->current_lat = null;
                $driver->current_lng = null;
            });

        return ApiResponse::success($drivers);
    }
}
