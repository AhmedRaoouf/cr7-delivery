<?php

namespace App\Support\Notifications;

use App\Enums\OrderStatus;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderAmendment;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\DriverTrip;
use App\Support\TripAssignment;
use Illuminate\Support\Facades\DB;

/**
 * Which notifications a status change owes, and to whom.
 *
 * doc 11 lists the triggers as prose against each row; this is the same list as
 * a `match`, driven from the transition `OrderObserver` already sees. Keeping it
 * beside the observer rather than scattering `notify()` calls through the
 * nineteen places that write `status` is the same argument the observer's own
 * docblock makes: a call site that is easy to forget is one that will be
 * forgotten, and the failure is silent.
 *
 * The status is read from the model, so a transition that never happened cannot
 * produce a notification claiming it did.
 */
class OrderNotifications
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    public function handle(Order $order, ?string $previousStatus): void
    {
        $status = $order->status instanceof OrderStatus
            ? $order->status
            : OrderStatus::tryFrom((string) $order->status);

        if ($status === null) {
            return;
        }

        // A new row is the order arriving, not a transition into `pending`.
        if ($previousStatus === null) {
            $this->placed($order);

            return;
        }

        if ($previousStatus === $status->value) {
            // `driver_id` changed without a status change — the captain was set,
            // reassigned or removed. doc 24 §5.3/§5.4.
            $this->driverChanged($order);

            return;
        }

        // D-100 — any move out of `pending` is an answer, or the end of waiting for one:
        // the ring stops on every phone the place has, including the one nobody touched.
        if ($previousStatus === OrderStatus::Pending->value) {
            app(RingService::class)->stop($order);
        }

        match ($status) {
            OrderStatus::RestaurantTimeout => $this->restaurantTimeout($order),
            OrderStatus::AwaitingCustomerConfirmation => $this->awaitingConfirmation($order),
            OrderStatus::AwaitingPayment => $this->awaitingPayment($order),
            OrderStatus::Confirmed => $this->confirmed($order),
            OrderStatus::Preparing => $this->preparing($order),
            OrderStatus::Ready => $this->ready($order),
            OrderStatus::WaitingForDriver => $this->noDriver($order),
            OrderStatus::DriverAssigned => $this->driverAssigned($order),
            OrderStatus::ArrivedRestaurant => $this->driverAtRestaurant($order),
            OrderStatus::PickedUp => $this->pickedUp($order),
            OrderStatus::ArrivedCustomer => $this->arrived($order),
            OrderStatus::Delivered => $this->delivered($order),
            OrderStatus::Cancelled => $this->cancelled($order),
            OrderStatus::DeliveryIssue => $this->issue($order),
            default => null,
        };
    }

    // ------------------------------------------------------------ doc 99 D-172

    /**
     * A place (or the office) proposed a change: the customer decides. Not a status move —
     * the order is still `pending` — so it is sent from the action, not from the observer.
     */
    public function amendmentProposed(Order $order, OrderAmendment $amendment): void
    {
        $this->dispatcher->send(
            $order->user,
            'order.amendment_proposed',
            [
                'place' => $this->placeName($order),
                'order_number' => $order->orderGroup?->group_number ?? $order->order_number,
                'minutes' => max(1, (int) ceil(now()->diffInSeconds($amendment->expires_at, false) / 60)),
            ],
            'cr7://order/'.$order->order_group_id.'/amendment',
            $order->id,
            [
                'order_id' => (string) $order->id,
                'group_id' => (string) $order->order_group_id,
                'amendment_id' => (string) $amendment->id,
            ],
        );
    }

    /** The customer's answer — or the clock's — told to the place. */
    public function amendmentAnswered(Order $order, OrderAmendment $amendment): void
    {
        $type = match ($amendment->status->value) {
            'accepted' => 'order.amendment_accepted_restaurant',
            'rejected' => 'order.amendment_rejected_restaurant',
            'expired' => 'order.amendment_expired_restaurant',
            default => null,
        };

        if ($type === null) {
            return;
        }

        $this->dispatcher->send(
            $order->restaurant?->owner,
            $type,
            [
                'order_number' => $order->order_number,
                'total' => $this->money($amendment->money_after['order_subtotal'] ?? $order->subtotal),
            ],
            '/orders/'.$order->id,
            $order->id,
            ['order_id' => (string) $order->id, 'amendment_id' => (string) $amendment->id],
        );
    }

    // ------------------------------------------------------------ transitions

    private function placed(Order $order): void
    {
        // D-47 — a direct order was raised *by* the restaurant for a customer the
        // app never saw. There is nobody to tell it was placed, and telling the
        // restaurant about its own action is noise.
        if ($order->isDirect()) {
            return;
        }

        // doc 112 D-186 — an accepted prescription quote: the pharmacy already answered it
        // (the order is accepted in the same transaction), so no «طلب جديد» ring. Both
        // sides are told by `PrescriptionNotifications` and the status moves that follow.
        if ($order->prescription_request_id !== null) {
            return;
        }

        /*
         * 🔴 Two defects in one line, both invisible in production.
         *
         * `OrderObserver::created` fires inside `Order::create`, which `CreateOrderAction`
         * runs **before** it writes the order's items — so `items()->count()` was 0 and
         * every kitchen in Gamasa has been receiving «‪0‬ أصناف» since the push existed.
         * Counting after the commit is the fix, and `DB::afterCommit` is where the rows
         * are guaranteed to be there (it runs immediately when no transaction is open,
         * which is the direct-order path this method already returns from).
         *
         * And the figure was `total` — the sub-order's share of the delivery fee and the
         * service fee included. Operator, 2026-09-11: «الـ notification تبع قبول الطلب
         * يظهر عدد الأصناف وحساب المطعم فقط وليس الـ total». What the place is owed for
         * its own food is `subtotal − commission`, which is what its settlement pays it.
         */
        DB::afterCommit(function () use ($order): void {
            $fresh = $order->fresh(['items', 'orderGroup.orders.restaurant', 'restaurant.owner']);

            if ($fresh === null) {
                return;
            }

            // Once per basket (doc 62 §9): the first sub-order speaks for the group, after
            // the commit, when every sibling exists to be named.
            if ((int) $fresh->group_sequence === 1) {
                $this->toCustomer($fresh, 'order.placed', [
                    'order_number' => $fresh->orderGroup?->group_number ?? $fresh->order_number,
                    'places' => $this->placesSentence($fresh),
                ]);
            }

            $ringing = RingService::enabled();

            // The feed carries the order once. When the place's phone is going to ring,
            // the ring **is** the push on every device that can ring — and a device that
            // cannot (the web board, a phone still on the build before the ring) gets the
            // ordinary push, or it would hear about no new order at all.
            $row = $this->dispatcher->send(
                $fresh->restaurant?->owner,
                'order.new',
                [
                    'order_number' => $fresh->order_number,
                    'items' => $fresh->items_count,
                    'total' => $this->money($fresh->restaurant_amount),
                ],
                '/orders/'.$fresh->id,
                $fresh->id,
                ['order_id' => (string) $fresh->id],
                exceptRinging: $ringing,
            );

            if ($ringing) {
                app(RingService::class)->ring($fresh, 1, $row?->id);
            }
        });
    }

    /**
     * «كنج بروست» or «كنج بروست وسعد الدمياطي» — the places a basket is waiting on.
     *
     * @return array{ar: string, en: string}
     */
    private function placesSentence(Order $order): array
    {
        $names = $order->orderGroup?->orders->pluck('restaurant')->filter()->unique('id') ?? collect();

        if ($names->isEmpty()) {
            return ['ar' => 'المكان', 'en' => 'the place'];
        }

        return [
            'ar' => $names->pluck('name_ar')->join('، ', ' و'),
            'en' => $names->map(fn ($r) => $r->name_en ?: $r->name_ar)->join(', ', ' and '),
        ];
    }

    /**
     * The accept window ran out. Both sides are told, and neither is told the
     * order is dead — `restaurant_timeout` is still a live order the restaurant
     * can accept (OrderStatus::Pending's transition list allows the way back).
     */
    private function restaurantTimeout(Order $order): void
    {
        $this->toCustomer($order, 'order.timeout', [
            'order_number' => $order->order_number,
            'restaurant' => $this->restaurantName($order),
        ]);

        $this->toRestaurant($order, 'order.timeout_restaurant', [
            'order_number' => $order->order_number,
        ]);

        // doc 11 §4 `alert.restaurant_timeout` — listed, and sent by nothing.
        OperatorAlerts::restaurantTimeout($order);
    }

    /**
     * D-38 — the transfer window opens here, and `payment.due` has existed in
     * `NotificationCopy` since it was written without a single caller. A customer
     * who put the phone down after checkout learned about the deadline by
     * missing it.
     */
    private function awaitingPayment(Order $order): void
    {
        if (! $this->isLastToAnswer($order)) {
            return;
        }

        $this->toCustomer($order, 'payment.due', [
            'amount' => $this->money($order->orderGroup?->total ?? $order->total),
        ], deepLink: 'cr7://order/'.$order->order_group_id.'/pay');
    }

    /**
     * `searching_driver → waiting_for_driver` now tells **nobody**.
     *
     * Operator, 2026-09-11: «اشعارات العميل تكون تفاصيل طلبه فقط — إنما حاجة زي الديليفري
     * رفض الطلب دي متروحش للعميل، تروح للأدمن». This status is not a fact about the
     * customer's order; it is a fact about the dispatcher's last pass, and it flipped on
     * a single captain pressing «رفض» — «لم نجد كابتنًا متاحًا لطلبك» is what the customer
     * read, fifteen minutes apart, while the search was still running.
     *
     * The place is not told here either, because this status can be reached in the same
     * second the food was marked ready — «لم يقبل أي كابتن» one second in is wrong. Both
     * the place and the operators hear at the two-minute mark instead, from
     * `TickCommand::escalateUnclaimed()`, which is the one place that knows how long it
     * has actually been.
     */
    private function noDriver(Order $order): void
    {
        // Intentionally silent — see the docblock. Kept as an arm of the match so the
        // next person to add a notification here reads why there is none.
    }

    /** The kitchen is not always looking at the board, and the handover starts now. */
    private function driverAtRestaurant(Order $order): void
    {
        $driver = (string) ($order->driver?->user?->name ?? '');
        $pay = $order->placePaidAtPickup();
        $withCode = (bool) ($order->pickup_code_required ?? true);

        $ar = 'سلّمه للكابتن '.$driver.($withCode ? ' بعد كود الاستلام' : '');
        $en = 'hand it to '.($driver !== '' ? $driver : 'the captain').($withCode ? ' after the pickup code' : '');

        if ($pay > 0) {
            $ar .= ' — سيدفع لك ‪'.number_format($pay, 2).'‬ ج.م';
            $en .= ' — they will pay you '.number_format($pay, 2).' EGP';
        } elseif (! $order->isDirect() && $order->payment_method?->value !== 'cash') {
            $ar .= ' — الطلب مدفوع إلكترونيًا';
            $en .= ' — the order is paid online';
        }

        $this->toRestaurant($order, 'order.driver_at_restaurant', [
            'order_number' => $order->order_number,
            'handover' => ['ar' => $ar, 'en' => $en],
        ]);
    }

    private function awaitingConfirmation(Order $order): void
    {
        // D-36/D-37 — the gate is the *group's*, so the customer is told once by
        // whichever sub-order closes it, not once per restaurant.
        if ($this->isLastToAnswer($order)) {
            $this->toCustomer($order, 'order.confirm_required', [
                'amount' => $this->money($order->orderGroup?->total ?? $order->total),
            ], deepLink: 'cr7://order/'.$order->order_group_id.'/confirm');
        }

        $this->toRestaurant($order, 'order.awaiting_customer_confirmation', [
            'order_number' => $order->order_number,
        ]);
    }

    private function confirmed(Order $order): void
    {
        // `starts_without_waiting` — confirmed with the transfer still owed: the customer is
        // told to pay, not that everything is settled.
        if ($order->orderGroup?->payment?->status?->value === 'awaiting_proof') {
            $this->toCustomer($order, 'payment.due', [
                'amount' => $this->money($order->orderGroup->payment->amount ?: $order->orderGroup->total),
            ], deepLink: 'cr7://order/'.$order->order_group_id.'/pay');

            $this->toRestaurant($order, 'order.confirmed_restaurant', [
                'order_number' => $order->order_number,
            ]);

            return;
        }

        $this->toCustomer($order, 'order.confirmed', [
            'restaurant' => $this->restaurantName($order),
        ]);

        $this->toRestaurant($order, 'order.confirmed_restaurant', [
            'order_number' => $order->order_number,
        ]);
    }

    private function preparing(Order $order): void
    {
        $this->toCustomer($order, 'order.preparing', [
            'prep_minutes' => $order->prep_minutes,
        ]);
    }

    private function ready(Order $order): void
    {
        // Said once. `UnassignDriverAction` without a requeue puts the order back on
        // `ready`, and a customer whose captain was swapped by an operator was told
        // «طلبك جاهز» a second time as though nothing had happened in between.
        if (! $this->alreadySent($order, 'order.ready')) {
            $this->toCustomer($order, 'order.ready', ['restaurant' => $this->restaurantName($order)]);
        }

        // doc 04 §10.4 — the timer, not the kitchen, moved this one. That is the
        // whole point of the countdown, and the restaurant is owed the fact.
        // `order.prep_timer_expired` had no caller before `cr7:tick` could fire it.
        if (($order->ready_source?->value ?? $order->ready_source) === 'timer') {
            $this->toRestaurant($order, 'order.prep_timer_expired', [
                'order_number' => $order->order_number,
            ]);
        }

        // The captain waiting at the counter is the one person for whom «ready»
        // is an instruction rather than a status.
        if ($order->driver?->user !== null) {
            $this->dispatcher->send(
                $order->driver->user,
                'order.ready_for_pickup',
                ['restaurant_order_ref' => $order->restaurant_order_ref],
                'cr7://order/'.$order->id,
                $order->id,
                ['order_id' => (string) $order->id],
            );
        }
    }

    private function driverAssigned(Order $order): void
    {
        $vehicle = trim(implode(' · ', array_filter([
            $order->driver?->vehicle_type?->labelAr(),
            $order->driver?->vehicle_plate,
        ])));

        $this->toCustomer($order, 'order.driver_assigned', [
            'driver' => $order->driver?->user?->name,
            'restaurant' => $this->restaurantName($order),
            'vehicle' => $vehicle === '' ? null : ['ar' => '— '.$vehicle, 'en' => '— '.$vehicle],
        ]);

        // doc 63 D-115 — a basket's sibling handed straight to the captain already carrying
        // the basket: nobody pressed «قبول», so «أصبح الطلب لك» would be the wrong sentence.
        // One push, to them alone; the customer and the place heard the ordinary ones above
        // and below.
        if ($order->assignedVia === TripAssignment::VIA_BASKET) {
            $this->dispatcher->send(
                $order->driver?->user,
                'trip.order_ready',
                [
                    'number' => '#'.$order->order_number,
                    'place' => $this->placeName($order),
                    'details' => $this->assignmentDetails($order),
                ],
                'cr7://trip/'.$order->id,
                $order->id,
                ['order_id' => (string) $order->id, 'order_number' => (string) $order->order_number, 'kind' => 'trip'],
            );
        } elseif ($order->assignedVia === TripAssignment::VIA_AUTO) {
            // doc 99 §3 — D-171: nobody pressed «قبول»; the server chose the nearest
            // captain. The loud channel, because there is no offer for him to have seen,
            // and `via = auto` so 1.0.24 draws «تم إسناد طلب جديد». 1.0.23 routes every
            // `order.*` to the active order, which is this one.
            $this->dispatcher->send(
                $order->driver?->user,
                'order.assigned',
                ['details' => $this->assignmentDetails($order)],
                'cr7://order/'.$order->id,
                $order->id,
                [
                    'order_id' => (string) $order->id,
                    'order_number' => (string) $order->order_number,
                    'via' => TripAssignment::VIA_AUTO,
                    'kitchen_ready' => $order->kitchen_ready === false ? '0' : '1',
                ],
                channel: 'offers',
            );
        } else {
            $this->toDriver($order, 'order.assigned', ['details' => $this->assignmentDetails($order)]);
        }

        $phone = $order->driver?->user?->phone;
        $captain = trim(implode(' · ', array_filter([$vehicle, $phone === null ? null : '‪'.$phone.'‬'])));

        $this->toRestaurant($order, 'order.driver_assigned_restaurant', [
            'driver' => $order->driver?->user?->name,
            'order_number' => $order->order_number,
            'captain' => ['ar' => $captain, 'en' => str_replace(['‪', '‬'], '', $captain)],
        ]);
    }

    /**
     * doc 99 §3 — the food of an order already on a captain's trip is ready: «جاهز» from
     * the place, or its timer. The status does not move (the captain has it); the
     * captain is told, and the place is told when its timer, not its hand, did it.
     */
    public function kitchenReady(Order $order): void
    {
        $order->loadMissing(['driver.user', 'restaurant.owner', 'serviceZone']);

        $this->dispatcher->send(
            $order->driver?->user,
            'trip.order_ready',
            [
                'number' => '#'.$order->order_number,
                'place' => $this->placeName($order),
                'details' => $this->assignmentDetails($order),
            ],
            'cr7://trip/'.$order->id,
            $order->id,
            ['order_id' => (string) $order->id, 'order_number' => (string) $order->order_number, 'kind' => 'trip'],
        );

        if (($order->ready_source?->value ?? $order->ready_source) === 'timer') {
            $this->toRestaurant($order, 'order.prep_timer_expired', [
                'order_number' => $order->order_number,
            ]);
        }
    }

    /** doc 99 §3 — the place (or the office) gave the kitchen more time; the captain on the way is told the new time. */
    public function prepExtended(Order $order, int $minutes): void
    {
        $order->loadMissing(['driver.user', 'restaurant']);

        if ($order->driver?->user === null || $order->prep_due_at === null) {
            return;
        }

        $this->dispatcher->send(
            $order->driver->user,
            'trip.order_prep_extended',
            [
                'number' => '#'.$order->order_number,
                'place' => $this->placeName($order),
                'minutes' => $minutes,
                'time' => BusinessTime::localTime($order->prep_due_at),
            ],
            'cr7://trip/'.$order->id,
            $order->id,
            [
                'order_id' => (string) $order->id,
                'order_number' => (string) $order->order_number,
                'kind' => 'trip',
                'prep_due_at' => $order->prep_due_at->toIso8601ZuluString(),
            ],
        );
    }

    /**
     * The captain's first look at the job: where, the counter's number, what he pays
     * there and what he collects at the door — each segment only when it has something
     * to say.
     *
     * @return array{ar: string, en: string}
     */
    private function assignmentDetails(Order $order): array
    {
        $place = (string) ($order->restaurant?->name_ar ?? $order->restaurant_name_snapshot ?? '');
        $area = $order->serviceZone?->name_ar;
        $ar = [$area ? $place.' ← '.$area : $place];
        $en = [$area ? ($order->restaurant?->name_en ?: $place).' → '.($order->serviceZone?->name_en ?: $area) : ($order->restaurant?->name_en ?: $place)];

        if (filled($order->restaurant_order_ref)) {
            $ar[] = 'رقمه في المكان ‪'.$order->restaurant_order_ref.'‬';
            $en[] = 'place ref '.$order->restaurant_order_ref;
        }

        if (($pay = $order->placePaidAtPickup()) > 0) {
            $ar[] = 'تدفع للمكان ‪'.number_format($pay, 2).'‬ ج.م';
            $en[] = 'pay the place '.number_format($pay, 2).' EGP';
        }

        if (($collect = $order->cashToCollect()) > 0) {
            $ar[] = 'تحصّل من العميل ‪'.number_format($collect, 2).'‬ ج.م';
            $en[] = 'collect '.number_format($collect, 2).' EGP';
        } else {
            $ar[] = 'مدفوع مسبقًا';
            $en[] = 'prepaid';
        }

        return ['ar' => implode(' · ', array_filter($ar)), 'en' => implode(' · ', array_filter($en))];
    }

    private function pickedUp(Order $order): void
    {
        // D-43 — the delivery code is issued at pickup and this push is where the
        // customer meets it. Isolate::ltrIfNumeric is what keeps its four digits
        // in the order they were generated.
        $this->toCustomer($order, 'order.picked_up', [
            'delivery_otp' => $order->delivery_otp,
        ]);
    }

    private function arrived(Order $order): void
    {
        $this->toCustomer($order, 'order.arrived', [
            'delivery_otp' => $order->delivery_otp,
        ]);
    }

    /**
     * The customer hears «تم التوصيل» **once per basket**, because there is one rating
     * per basket (D-80). A three-restaurant order used to send three, each deep-linking
     * to the same rating screen, two of which would answer «تم تقييم هذا الطلب من قبل».
     * The place still hears about its own sub-order.
     */
    private function delivered(Order $order): void
    {
        if ($this->isLastLiveInGroup($order)) {
            $this->toCustomer($order, 'order.delivered', deepLink: 'cr7://order/'.$order->order_group_id.'/rate');
        }

        $this->toRestaurant($order, 'order.delivered_restaurant', [
            'order_number' => $order->order_number,
        ]);
    }

    private function cancelled(Order $order): void
    {
        $this->tellTheCaptainItLeftTheTrip($order);

        /*
         * doc 62 §9 — the two deadlines the clock now enforces say what happened, and say
         * it to the customer once per basket: the basket is what they failed to confirm or
         * pay for, not each kitchen in it.
         */
        $expired = match ($order->cancellation_reason_code) {
            'customer_did_not_confirm' => ['order.confirm_expired', 'order.confirm_expired_restaurant'],
            'payment_not_received' => ['payment.expired', 'payment.expired_restaurant'],
            default => null,
        };

        if ($expired !== null) {
            if ($this->isLastLiveInGroup($order)) {
                $this->toCustomer($order, $expired[0], [
                    'order_number' => $order->orderGroup?->group_number ?? $order->order_number,
                ]);
            }

            $this->toRestaurant($order, $expired[1], ['order_number' => $order->order_number]);

            return;
        }

        $this->toCustomer($order, 'order.cancelled', ['order_number' => $order->order_number]);
        $this->toRestaurant($order, 'order.cancelled_restaurant', ['order_number' => $order->order_number]);
    }

    /**
     * doc 63 §7 — «the captain is told, which nothing did before». A cancellation told the
     * customer and the place, and the captain on the way to that counter found out when
     * he got there. The captain carrying it — or, for a sibling still in the kitchen, the
     * captain holding its basket — hears it now, whoever cancelled.
     */
    private function tellTheCaptainItLeftTheTrip(Order $order): void
    {
        $captain = $order->driver_id !== null
            ? $order->driver()->with('user')->first()
            : DriverTrip::holderFor($order);

        if ($captain?->user === null) {
            return;
        }

        $this->dispatcher->send(
            $captain->user,
            'trip.order_cancelled',
            ['number' => '#'.$order->order_number, 'place' => $this->placeName($order)],
            'cr7://trip',
            $order->id,
            // The number rides in the data as well as the title: the app draws its own
            // sentence on the trip screen, and a push's title is the phone's, not the app's.
            ['order_id' => (string) $order->id, 'order_number' => (string) $order->order_number, 'kind' => 'trip'],
        );
    }

    private function issue(Order $order): void
    {
        $this->toCustomer($order, 'order.issue');

        // doc 11 §4 `alert.delivery_issue` — a captain at a door with a problem is the
        // office's to solve, and the office was never told.
        OperatorAlerts::deliveryIssue($order);
    }

    private function driverChanged(Order $order): void
    {
        $previous = $order->getOriginal('driver_id');

        // The captain who lost it. D-54: `reassign` and `unassign` differ only in
        // whether somebody took their place, and the captain is owed the right
        // one of the two.
        if ($previous !== null) {
            $lost = User::query()
                ->whereHas('driver', fn ($q) => $q->whereKey($previous))
                ->first();

            // The office's reason, so `DRV-35` says why rather than a default.
            $reason = $order->driverAttempts()
                ->where('driver_id', $previous)
                ->whereIn('result', ['unassigned_by_admin', 'reassigned_by_admin'])
                ->latest('responded_at')
                ->value('reason_code');

            $this->dispatcher->send(
                $lost,
                $order->driver_id === null ? 'order.unassigned' : 'order.reassigned',
                ['order_number' => $order->order_number],
                null,
                $order->id,
                ['order_id' => (string) $order->id, ...($reason === null ? [] : ['reason_code' => (string) $reason])],
            );
        }

        if ($order->driver_id !== null && $previous !== null) {
            $this->toDriver($order, 'order.assigned', ['details' => $this->assignmentDetails($order)]);
        }
    }

    // --------------------------------------------------------------- plumbing

    /**
     * True when every sub-order in the group has answered — which is the moment
     * doc 04 §7.2 calls «the gate opened». A single-restaurant order is trivially
     * the last to answer.
     */
    private function isLastToAnswer(Order $order): bool
    {
        $group = $order->orderGroup;
        if ($group === null) {
            return true;
        }

        return ! $group->orders()
            ->whereKeyNot($order->id)
            ->whereIn('status', [OrderStatus::Pending->value, OrderStatus::Accepted->value])
            ->exists();
    }

    /** @param array<string, string|int|float|null> $context */
    private function toCustomer(Order $order, string $type, array $context = [], ?string $deepLink = null): void
    {
        $this->dispatcher->send(
            $order->user,
            $type,
            $context,
            $deepLink ?? 'cr7://order/'.$order->order_group_id,
            $order->id,
            ['order_id' => (string) $order->id, 'group_id' => (string) $order->order_group_id],
        );
    }

    /** @param array<string, string|int|float|null> $context */
    private function toRestaurant(Order $order, string $type, array $context = []): void
    {
        $this->dispatcher->send(
            $order->restaurant?->owner,
            $type,
            $context,
            '/orders/'.$order->id,
            $order->id,
            ['order_id' => (string) $order->id],
        );
    }

    /** @param array<string, string|int|float|null> $context */
    private function toDriver(Order $order, string $type, array $context = []): void
    {
        $this->dispatcher->send(
            $order->driver?->user,
            $type,
            $context,
            'cr7://order/'.$order->id,
            $order->id,
            ['order_id' => (string) $order->id],
        );
    }

    /** True when this order has ever produced this notification. */
    private function alreadySent(Order $order, string $type): bool
    {
        return Notification::query()
            ->where('order_id', $order->id)
            ->where('type', $type)
            ->exists();
    }

    /**
     * True when every other sub-order in the basket has already finished — so this one
     * ending is the basket ending.
     */
    private function isLastLiveInGroup(Order $order): bool
    {
        $group = $order->orderGroup;

        if ($group === null) {
            return true;
        }

        return ! $group->orders()
            ->whereKeyNot($order->id)
            ->whereNotIn('status', [OrderStatus::Delivered->value, OrderStatus::Cancelled->value])
            ->exists();
    }

    private function restaurantName(Order $order): ?string
    {
        return $order->restaurant?->name_ar;
    }

    /** @return array{ar: string, en: string} the place, said in each locale */
    private function placeName(Order $order): array
    {
        $ar = (string) ($order->restaurant?->name_ar ?? $order->restaurant_name_snapshot ?? '');

        return ['ar' => $ar, 'en' => (string) ($order->restaurant?->name_en ?: $ar)];
    }

    private function money(mixed $amount): string
    {
        return number_format((float) $amount, 2).' ج.م';
    }
}
