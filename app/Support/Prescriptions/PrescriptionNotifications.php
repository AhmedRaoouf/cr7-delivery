<?php

namespace App\Support\Prescriptions;

use App\Enums\PrescriptionStatus;
use App\Models\Order;
use App\Models\PrescriptionRequest;
use App\Support\Notifications\Isolate;
use App\Support\Notifications\NotificationDispatcher;

/**
 * doc 112 D-188 — who hears about a prescription, and when. Each call is made after the
 * write it reports has committed.
 */
class PrescriptionNotifications
{
    public function __construct(private readonly NotificationDispatcher $dispatcher) {}

    /** A new request: the pharmacy is asked to price it. */
    public function sent(PrescriptionRequest $request): void
    {
        $this->dispatcher->send(
            $request->restaurant?->owner,
            'prescription.new_restaurant',
            [
                'customer' => self::firstName($request->customer?->name),
                'images' => count($request->images ?? []),
                'minutes' => self::minutesLeft($request),
                'reference' => $request->reference,
            ],
            '/prescriptions/'.$request->id,
            null,
            ['prescription_id' => (string) $request->id],
        );
    }

    public function quoted(PrescriptionRequest $request, bool $requoted): void
    {
        $this->toCustomer($request, $requoted ? 'prescription.requoted' : 'prescription.quoted', [
            'place' => self::placeName($request),
            'total' => self::money($request->quote_total),
            'minutes' => self::minutesLeft($request),
        ]);
    }

    public function declinedByPharmacy(PrescriptionRequest $request): void
    {
        $by = PrescriptionRequest::DECLINED_BY_PHARMACY;

        $this->toCustomer($request, 'prescription.declined', [
            'place' => self::placeName($request),
            'reason' => [
                'ar' => (string) PrescriptionReasons::label($by, $request->decline_reason_code, 'ar'),
                'en' => (string) PrescriptionReasons::label($by, $request->decline_reason_code, 'en'),
            ],
        ]);
    }

    public function expiredForCustomer(PrescriptionRequest $request): void
    {
        $this->toCustomer($request, 'prescription.expired', ['place' => self::placeName($request)]);
    }

    public function accepted(PrescriptionRequest $request, Order $order): void
    {
        $this->dispatcher->send(
            $request->restaurant?->owner,
            'prescription.accepted_restaurant',
            [
                'reference' => $request->reference,
                'order_number' => $order->order_number,
                'total' => self::money($order->subtotal),
            ],
            '/orders/'.$order->id,
            $order->id,
            [
                'prescription_id' => (string) $request->id,
                'order_id' => (string) $order->id,
                'group_id' => (string) $order->order_group_id,
            ],
        );
    }

    /** The customer declined, withdrew, or the quote ran out: the pharmacy's card closes. */
    public function closedForPharmacy(PrescriptionRequest $request, ?PrescriptionStatus $was = null): void
    {
        $why = match ($request->status) {
            PrescriptionStatus::DeclinedByCustomer => ['ar' => 'رفض العميل عرض السعر', 'en' => 'The customer declined the price'],
            PrescriptionStatus::Cancelled => ['ar' => 'ألغى العميل الطلب قبل التسعير', 'en' => 'The customer withdrew it before it was priced'],
            PrescriptionStatus::Expired => $was === PrescriptionStatus::Quoted
                ? ['ar' => 'انتهت صلاحية عرض السعر دون رد من العميل', 'en' => 'The price expired with no answer from the customer']
                : ['ar' => 'انتهت مهلة الرد على الروشتة', 'en' => 'The time to answer the prescription ran out'],
            default => null,
        };

        if ($why === null) {
            return;
        }

        $this->dispatcher->send(
            $request->restaurant?->owner,
            'prescription.closed_restaurant',
            ['reference' => $request->reference, 'why' => $why],
            '/prescriptions/'.$request->id,
            null,
            ['prescription_id' => (string) $request->id],
        );
    }

    /** @param  array<string, string|int|float|array{ar: string, en: string}|null>  $context */
    private function toCustomer(PrescriptionRequest $request, string $type, array $context): void
    {
        $this->dispatcher->send(
            $request->customer,
            $type,
            $context,
            'cr7://prescription/'.$request->id,
            null,
            ['prescription_id' => (string) $request->id],
        );
    }

    private static function firstName(?string $name): string
    {
        $name = trim((string) $name);

        return $name === '' ? 'عميل' : explode(' ', $name)[0];
    }

    /** @return array{ar: string, en: string} */
    private static function placeName(PrescriptionRequest $request): array
    {
        $ar = (string) ($request->restaurant?->name_ar ?? '');

        return ['ar' => $ar, 'en' => (string) ($request->restaurant?->name_en ?: $ar)];
    }

    /** @return array{ar: string, en: string} */
    private static function money(mixed $amount): array
    {
        $figure = number_format((float) $amount, 2);

        return ['ar' => Isolate::ltr($figure).' ج.م', 'en' => 'EGP '.$figure];
    }

    private static function minutesLeft(PrescriptionRequest $request): int
    {
        return $request->expires_at === null ? 0 : max(1, (int) ceil(now()->diffInSeconds($request->expires_at, false) / 60));
    }
}
