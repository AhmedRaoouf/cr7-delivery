<?php

namespace App\Http\Resources\Shared;

use App\Models\PrescriptionRequest;
use App\Support\Locale;
use App\Support\Prescriptions\PrescriptionReasons;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * doc 112 — a prescription request as each audience reads it.
 *
 * `images[].file_url` is an API path relative to `/api/v1` that checks who is asking
 * before it streams the bytes — different per audience, exactly like a payment receipt
 * (`PaymentProofResource`). The stored path never leaves this class (D-184).
 *
 * The pharmacy sees the customer's first name and area, never the phone; the admin sees
 * the whole customer. `pricing` is the customer's alone, and only while a quote is open.
 *
 * @mixin PrescriptionRequest
 */
class PrescriptionRequestResource extends JsonResource
{
    public const CUSTOMER = 'customer';

    public const RESTAURANT = 'restaurant';

    public const ADMIN = 'admin';

    /** @param  array<string, mixed>|null  $pricing */
    public function __construct($resource, private readonly string $audience, private readonly ?array $pricing = null)
    {
        parent::__construct($resource);
    }

    /**
     * @param  iterable<int, PrescriptionRequest>  $requests
     * @return list<array<string, mixed>>
     */
    public static function list(iterable $requests, string $audience, Request $request): array
    {
        return collect($requests)
            ->map(fn (PrescriptionRequest $rx) => (new self($rx, $audience))->toArray($request))
            ->values()
            ->all();
    }

    public function toArray(Request $request): array
    {
        /** @var PrescriptionRequest $rx */
        $rx = $this->resource;
        $locale = Locale::current($request);
        $place = $rx->restaurant;

        return [
            'id' => $rx->id,
            'reference' => $rx->reference,
            'status' => $rx->status->value,
            'place' => $place === null ? null : [
                'id' => $place->id,
                'name' => $place->{"name_{$locale}"} ?: $place->name_ar,
                'logo' => $place->logo,
                'phone' => $this->audience === self::RESTAURANT ? null : $place->phone,
                'is_open_now' => $place->isOpenNow(),
            ],
            'customer' => $this->audience === self::CUSTOMER ? null : $this->customer($rx, $locale),
            'images' => collect($rx->images ?? [])->values()->map(fn (array $image, int $index) => [
                'index' => $index,
                'file_url' => $this->imageUrl($rx, $index),
                'width' => $image['width'] ?? null,
                'height' => $image['height'] ?? null,
            ])->all(),
            'images_count' => count($rx->images ?? []),
            'note' => $rx->note,
            'address' => [
                'id' => $this->audience === self::CUSTOMER ? $rx->address_id : null,
                'text' => $rx->delivery_address_text,
                'area' => $this->area($rx, $locale),
            ],
            'created_at' => $rx->created_at,
            'expires_at' => $rx->isOpen() ? $rx->expires_at : null,
            'seconds_left' => $rx->secondsLeft(),
            'quote' => $rx->quoted_at === null ? null : [
                'total' => (float) $rx->quote_total,
                'prep_minutes' => $rx->quote_prep_minutes,
                'note' => $rx->quote_note,
                'items' => collect($rx->quote_items ?? [])->map(fn (array $row) => [
                    'name' => (string) ($row['name'] ?? ''),
                    'quantity' => (int) ($row['quantity'] ?? 1),
                    'price' => isset($row['price']) ? (float) $row['price'] : null,
                ])->values()->all(),
                'quoted_at' => $rx->quoted_at,
            ],
            'pricing' => $this->audience === self::CUSTOMER ? $this->pricing : null,
            'decline' => $rx->declined_by === null ? null : [
                'by' => $rx->declined_by,
                'reason_code' => $rx->decline_reason_code,
                'reason' => PrescriptionReasons::label($rx->declined_by, $rx->decline_reason_code, $locale),
                'note' => $rx->decline_note,
            ],
            'order' => $rx->order_group_id === null ? null : [
                'group_id' => (int) $rx->order_group_id,
                'order_id' => $rx->order_id === null ? null : (int) $rx->order_id,
                'order_number' => $rx->order?->order_number,
                'status' => $rx->order?->status?->value,
            ],
            'closed_at' => $rx->closed_at,
        ];
    }

    /** @return array<string, mixed>|null */
    private function customer(PrescriptionRequest $rx, string $locale): ?array
    {
        $customer = $rx->customer;

        if ($customer === null) {
            return null;
        }

        if ($this->audience === self::RESTAURANT) {
            $name = trim((string) $customer->name);

            return [
                'name' => $name === '' ? null : explode(' ', $name)[0],
                'area' => $this->area($rx, $locale),
            ];
        }

        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone' => $customer->phone,
            'area' => $this->area($rx, $locale),
        ];
    }

    private function area(PrescriptionRequest $rx, string $locale): ?string
    {
        $snapshot = $rx->address_snapshot ?? [];

        return $locale === 'en' ? ($snapshot['area_en'] ?? $snapshot['area'] ?? null) : ($snapshot['area'] ?? null);
    }

    private function imageUrl(PrescriptionRequest $rx, int $index): string
    {
        return match ($this->audience) {
            self::RESTAURANT => "restaurant/prescriptions/{$rx->id}/images/{$index}",
            self::ADMIN => "admin/prescriptions/{$rx->id}/images/{$index}",
            default => "prescriptions/{$rx->id}/images/{$index}",
        };
    }
}
