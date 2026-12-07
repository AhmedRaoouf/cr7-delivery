<?php

namespace App\Support;

use App\Enums\OrderCancelledBy;
use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Support\Collection;

/**
 * doc 111 D-183 — «ظهور سبب الغاء الاوردر ومين اللي لغي للعميل وللإدارة».
 *
 * One catalogue for every `cancellation_reason_code` any writer stores: the customer's
 * sheet (`CUS-31`), the place's reject and direct-order cancel (`RES-06`), the web console
 * and the in-app admin sheet (`ADM-05`), and the clock (`OrderDeadlines`). Each client used
 * to keep its own copy of the sentences, and the customer was shown none of them.
 *
 * An unknown code — one a newer client sends, or one written by hand — reads
 * «سبب غير محدد» rather than the raw token.
 */
final class CancelReasons
{
    public const string UNKNOWN = 'سبب غير محدد';

    /** What the customer and the place read when the office cancelled for a reason of its own. */
    public const string BY_CUSTOMER_SERVICE = 'ألغته خدمة العملاء';

    /**
     * The codes the customer and the place may read as written: the customer's sheet, the
     * place's reasons and the clock's. Every office code (`fraud_suspected`, `duplicate_order`,
     * `admin_error`, `driver_issue`…) and every unknown code stays with the office.
     */
    public const array PUBLIC = [
        // the customer (CUS-31)
        'changed_mind', 'taking_too_long', 'wrong_order', 'other',
        // the place (RES-06, direct orders)
        'closed', 'too_busy', 'busy', 'closing', 'item_unavailable', 'out_of_stock', 'restaurant_cancelled', 'restaurant_rejected',
        // the clock / platform
        'customer_did_not_confirm', 'payment_not_received', 'restaurant_timeout', 'all_restaurants_declined',
        'no_driver_found', 'driver_cancelled', 'delivery_issue', 'system_error',
    ];

    /** code → Arabic sentence (D-44: Modern Standard Arabic). */
    public const array TEXT = [
        // ------------------------------------------------ the customer (CUS-31)
        'changed_mind' => 'تغيير الرأي',
        'taking_too_long' => 'الطلب يستغرق وقتًا طويلًا',
        'wrong_order' => 'خطأ في الطلب',
        'other' => 'سبب آخر',

        // ----------------------------------------- the place (RES-06, direct orders)
        'closed' => 'المكان مغلق الآن',
        'too_busy' => 'ضغط شديد على المكان',
        'busy' => 'المكان مشغول حاليًا',
        'closing' => 'المكان على وشك الإغلاق',
        'item_unavailable' => 'أحد الأصناف غير متاح',
        'out_of_stock' => 'نفدت الكمية',
        'restaurant_cancelled' => 'ألغى المكان الطلب',
        'restaurant_rejected' => 'اعتذر المكان عن الطلب',

        // ------------------------------------- the office (web ADM-05, in-app admin)
        'customer_request' => 'بطلب من العميل',
        'restaurant_unavailable' => 'المكان غير متاح',
        'restaurant_closed' => 'المكان مغلق',
        'no_driver_available' => 'لا يوجد كابتن متاح',
        'driver_unreachable' => 'تعذّر الوصول إلى الكابتن',
        'driver_issue' => 'مشكلة لدى الكابتن',
        'duplicate_order' => 'طلب مكرر',
        'duplicate' => 'طلب مكرر',
        'fraud_suspected' => 'اشتباه في احتيال',
        'fraud' => 'اشتباه في احتيال',
        'admin_error' => 'خطأ من الإدارة',
        'operational' => 'سبب تشغيلي',
        'admin_cancelled' => 'ألغته خدمة العملاء',

        // ----------------------------------------------------- the clock / platform
        'customer_did_not_confirm' => 'لم يتم تأكيد الطلب في الوقت المحدد',
        'payment_not_received' => 'لم يصل التحويل في الوقت المحدد',
        'restaurant_timeout' => 'لم يرد المكان في الوقت المحدد',
        'all_restaurants_declined' => 'اعتذرت الأماكن عن الطلب',
        'no_driver_found' => 'لم يتوفر كابتن للتوصيل',
        'driver_cancelled' => 'ألغى الكابتن التوصيل',
        'delivery_issue' => 'مشكلة في التوصيل',
        'system_error' => 'خطأ في النظام',
    ];

    /** What each party's picker offers, in the order it draws them. */
    public const array BY_ACTOR = [
        'customer' => ['changed_mind', 'taking_too_long', 'wrong_order', 'other'],
        'restaurant' => ['closed', 'too_busy', 'item_unavailable', 'out_of_stock', 'other'],
        'admin' => ['customer_request', 'restaurant_unavailable', 'no_driver_available', 'duplicate_order', 'fraud_suspected', 'admin_error', 'other'],
    ];

    /** Who cancelled, as each viewer reads it. The customer never learns an office name. */
    private const array LABELS = [
        'customer' => [
            'customer' => 'أنت',
            'restaurant' => 'المطعم',
            'driver' => 'الكابتن',
            'admin' => 'خدمة العملاء',
            'system' => 'النظام تلقائيًا',
        ],
        'restaurant' => [
            'customer' => 'العميل',
            'restaurant' => 'المكان',
            'driver' => 'الكابتن',
            'admin' => 'خدمة العملاء',
            'system' => 'النظام تلقائيًا',
        ],
        'admin' => [
            'customer' => 'العميل',
            'restaurant' => 'المكان',
            'driver' => 'الكابتن',
            'admin' => 'الإدارة',
            'system' => 'النظام تلقائيًا',
        ],
    ];

    /** The sentence for a code. Null code on a cancelled order is still «سبب غير محدد». */
    public static function text(?string $code): string
    {
        return __(self::TEXT[$code ?? ''] ?? self::UNKNOWN);
    }

    public static function knows(string $code): bool
    {
        return array_key_exists($code, self::TEXT);
    }

    /**
     * `GET /config` `cancel_reasons` — the pickers, per actor.
     *
     * @return array<string, list<array{code: string, label: string}>>
     */
    public static function forConfig(): array
    {
        return array_map(
            static fn (array $codes) => array_map(static fn (string $code) => ['code' => $code, 'label' => self::text($code)], $codes),
            self::BY_ACTOR,
        );
    }

    public static function label(OrderCancelledBy|string|null $by, string $viewer): ?string
    {
        $value = $by instanceof OrderCancelledBy ? $by->value : $by;

        if ($value === null) {
            return null;
        }

        return __(self::LABELS[$viewer][$value] ?? self::LABELS[$viewer]['system']);
    }

    /**
     * The cancellation as `$viewer` reads it — every key present, null on a live order.
     *
     * @param  'customer'|'restaurant'|'admin'  $viewer
     * @return array<string, mixed>
     */
    public static function for(Order $order, string $viewer): array
    {
        if ($order->status !== OrderStatus::Cancelled) {
            return self::empty($viewer);
        }

        $history = self::cancelledRow($order);
        $by = self::actor($order, $history);
        [$code, $reason] = self::reasonFor($order->cancellation_reason_code, $by, $viewer);

        $fields = [
            'cancelled_by' => $by,
            'cancelled_by_label' => self::label($by, $viewer),
            'cancellation_reason_code' => $code,
            'cancellation_reason' => $reason,
            'cancellation_note' => self::noteFor($order, $by, $history),
            'cancelled_at' => $order->cancelled_at,
        ];

        if ($viewer === 'admin') {
            $fields['cancelled_by_name'] = self::actorName($order, $by, $history);
            // The office reads every note, the internal ones included.
            $fields['cancellation_note'] = filled($order->cancellation_note) ? $order->cancellation_note : null;
        }

        return $fields;
    }

    /**
     * A place's payload carries the order's raw history: its `→ cancelled` rows are given
     * the code and note this viewer may read, so an office code or an internal note does not
     * ride along under `status_history`. In memory only — nothing is saved.
     *
     * @param  array<string, mixed>  $cancellation  what {@see for()} gave this viewer
     */
    public static function scrubHistory(Order $order, array $cancellation): void
    {
        if (! $order->relationLoaded('statusHistory')) {
            return;
        }

        foreach ($order->statusHistory as $row) {
            if ($row->to_status === OrderStatus::Cancelled->value) {
                $row->setAttribute('reason_code', $cancellation['cancellation_reason_code'] ?? null);
                $row->setAttribute('note', $cancellation['cancellation_note'] ?? null);
            }
        }
    }

    /**
     * The basket's cancellation, for the group level of the customer's screens: only when
     * every sub-order is cancelled, and then the last one to go.
     *
     * @param  Collection<int, Order>  $orders
     * @return array<string, mixed>
     */
    public static function forGroup(Collection $orders, string $viewer = 'customer'): array
    {
        if ($orders->isEmpty() || $orders->contains(fn (Order $o) => $o->status !== OrderStatus::Cancelled)) {
            return self::empty($viewer);
        }

        $last = $orders->sortBy(fn (Order $o) => [$o->cancelled_at?->getTimestamp() ?? 0, $o->id])->last();

        return self::for($last, $viewer);
    }

    /** @return array<string, null> */
    private static function empty(string $viewer): array
    {
        $keys = ['cancelled_by', 'cancelled_by_label', 'cancellation_reason_code', 'cancellation_reason', 'cancellation_note', 'cancelled_at'];

        if ($viewer === 'admin') {
            $keys[] = 'cancelled_by_name';
        }

        return array_fill_keys($keys, null);
    }

    /**
     * The code and sentence a customer or a place may read. An office code or an unknown one
     * is never shown: null, and «ألغته خدمة العملاء» when the office cancelled, «سبب غير محدد»
     * otherwise.
     *
     * @return array{0: ?string, 1: string}
     */
    public static function reasonFor(?string $code, string $by, string $viewer): array
    {
        if ($viewer === 'admin' || ($code !== null && in_array($code, self::PUBLIC, true))) {
            return [$code, self::text($code)];
        }

        return [null, __($by === 'admin' ? self::BY_CUSTOMER_SERVICE : self::UNKNOWN)];
    }

    /**
     * Who cancelled: the order's own `cancelled_by`, else — on a row written before that
     * column was filled — the actor of its `→ cancelled` history row, and `system` only when
     * neither says.
     */
    private static function actor(Order $order, ?OrderStatusHistory $history): string
    {
        if ($order->cancelled_by instanceof OrderCancelledBy) {
            return $order->cancelled_by->value;
        }

        if (filled($order->cancelled_by)) {
            return (string) $order->cancelled_by;
        }

        $type = $history?->actor_type;
        $type = $type instanceof \BackedEnum ? (string) $type->value : $type;

        return filled($type) && array_key_exists($type, self::LABELS['admin']) ? $type : 'system';
    }

    /** The `→ cancelled` history row, from the loaded relation when there is one. */
    private static function cancelledRow(Order $order): ?OrderStatusHistory
    {
        if ($order->relationLoaded('cancelledHistory')) {
            return $order->cancelledHistory;
        }

        if ($order->relationLoaded('statusHistory')) {
            return $order->statusHistory
                ->filter(fn (OrderStatusHistory $row) => $row->to_status === OrderStatus::Cancelled->value)
                ->sortBy('id')
                ->last();
        }

        return $order->cancelledHistory()->first();
    }

    /**
     * A note the customer and the place may read: written by the customer, the place or the
     * office as the reason. A forced status's note is the operator's log line, never shown —
     * and an office or place note with no history row to say how it was written is not
     * shown either: nothing proves it was meant for the customer.
     */
    private static function noteFor(Order $order, string $by, ?OrderStatusHistory $history): ?string
    {
        if (! in_array($by, ['customer', 'restaurant', 'admin'], true) || blank($order->cancellation_note)) {
            return null;
        }

        if ($history === null && in_array($by, ['restaurant', 'admin'], true)) {
            return null;
        }

        if ($history !== null && ($history->reason_code === 'force_status' || (bool) data_get($history->meta, 'internal', false))) {
            return null;
        }

        return $order->cancellation_note;
    }

    /** The office's line: who exactly. */
    private static function actorName(Order $order, string $by, ?OrderStatusHistory $history): string
    {
        $actor = $history?->actor_id === null
            ? null
            : ($history->relationLoaded('actor') ? $history->actor : $history->actor()->first(['id', 'name']));

        return match ($by) {
            'admin' => $actor?->name ?? __('الإدارة'),
            'restaurant' => $order->restaurant?->name_ar ?? $order->restaurant_name_snapshot ?? $actor?->name ?? __('المكان'),
            'driver' => $order->driver?->user?->name ?? $actor?->name ?? __('الكابتن'),
            'customer' => $order->customer_name_snapshot ?? $order->user?->name ?? $actor?->name ?? __('العميل'),
            default => __('النظام'),
        };
    }
}
