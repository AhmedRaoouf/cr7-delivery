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

        $by = $order->cancelled_by instanceof OrderCancelledBy ? $order->cancelled_by->value : ($order->cancelled_by ?? 'system');
        $history = self::cancelledRow($order);

        $fields = [
            'cancelled_by' => $by,
            'cancelled_by_label' => self::label($by, $viewer),
            'cancellation_reason_code' => $order->cancellation_reason_code,
            'cancellation_reason' => self::text($order->cancellation_reason_code),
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
     * office as the reason. A forced status's note is the operator's log line, never shown.
     */
    private static function noteFor(Order $order, string $by, ?OrderStatusHistory $history): ?string
    {
        if (! in_array($by, ['customer', 'restaurant', 'admin'], true) || blank($order->cancellation_note)) {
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
