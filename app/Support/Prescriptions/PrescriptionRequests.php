<?php

namespace App\Support\Prescriptions;

use App\Actions\Customer\CreateOrderAction;
use App\Actions\Restaurant\AcceptOrderAction;
use App\Enums\OrderStatus;
use App\Enums\OrderStatusActorType;
use App\Enums\PrescriptionStatus;
use App\Exceptions\ApiException;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\PrescriptionRequest;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\UserAddress;
use App\Support\BusinessTime;
use App\Support\CheckoutAddress;
use App\Support\CheckoutPricer;
use App\Support\FileUploader;
use App\Support\OrderNumber;
use App\Support\Otp;
use App\Support\ReviewAccess;
use App\Support\SettingsCatalog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * doc 112 — the whole life of a prescription request in one class, so every rule is read
 * in one place:
 *
 * - **send** — a customer, to one open pharmacy, 1–4 private photos, within the spam limits.
 * - **quote / re-quote** — the pharmacy, while the customer has not answered.
 * - **decline** — the pharmacy (with a reason), or the customer (a quote they do not want).
 * - **cancel** — the customer, before the pharmacy answered.
 * - **accept** — the customer, at the total they were shown: an ordinary order is created
 *   and accepted exactly as an approved amendment accepts one (doc 99 D-172), so payment,
 *   the captain, tracking, cancel reasons and rating are the pipeline's own.
 * - **expire** — `cr7:tick`, when nobody acted in time.
 */
class PrescriptionRequests
{
    public const PHARMACY_SLUG = 'pharmacies';

    public const MAX_IMAGES = 4;

    public const MAX_IMAGE_KB = 8192;

    public const MAX_QUOTE_TOTAL = 100000;

    public function __construct(
        private readonly PrescriptionPricer $pricer,
        private readonly AcceptOrderAction $accept,
        private readonly PrescriptionNotifications $notifications,
    ) {}

    public static function enabled(): bool
    {
        return SettingsCatalog::bool('prescriptions.enabled');
    }

    public static function isPharmacy(?Restaurant $place): bool
    {
        return $place !== null && $place->storeCategory?->slug === self::PHARMACY_SLUG;
    }

    /** What `accepts_prescriptions` says on the place's payloads. */
    public static function accepts(?Restaurant $place): bool
    {
        return self::enabled() && self::isPharmacy($place);
    }

    // ------------------------------------------------------------------ send

    /**
     * @param  list<UploadedFile>  $images
     */
    public function send(User $customer, Restaurant $place, int $addressId, array $images, ?string $note): PrescriptionRequest
    {
        ReviewAccess::refuseRealWork($customer);

        if (! self::enabled()) {
            throw new ApiException('prescriptions_disabled', 'خدمة إرسال الروشتات متوقفة حاليًا', 403);
        }

        if (! self::isPharmacy($place)) {
            throw new ApiException('not_a_pharmacy', 'هذا المكان ليس صيدلية ولا يستقبل الروشتات', 422);
        }

        if (! $place->isOpenNow()) {
            throw new ApiException('place_closed', 'الصيدلية مغلقة الآن — أرسل الروشتة إلى صيدلية مفتوحة', 422);
        }

        $address = CheckoutAddress::find($customer, $addressId, ['city', 'serviceZone']);

        $this->assertWithinLimits($customer, $place);

        $stored = [];

        try {
            foreach ($images as $file) {
                $path = FileUploader::storePrivate($file, 'prescriptions');
                $stored[] = self::describe($path);
            }

            $request = DB::transaction(function () use ($customer, $place, $address, $stored, $note) {
                // Under the account's row lock: two sends a second apart must not both pass
                // the limits checked above.
                User::query()->whereKey($customer->id)->lockForUpdate()->first();
                $this->assertWithinLimits($customer, $place);

                $request = PrescriptionRequest::query()->create([
                    'user_id' => $customer->id,
                    'restaurant_id' => $place->id,
                    'address_id' => $address->id,
                    'city_id' => $address->city_id,
                    'service_zone_id' => $address->service_zone_id,
                    'address_snapshot' => CreateOrderAction::addressSnapshot($address),
                    'delivery_address_text' => $address->composeText(),
                    'status' => PrescriptionStatus::Pending,
                    'images' => $stored,
                    'note' => ($note !== null && trim($note) !== '') ? trim($note) : null,
                    'expires_at' => now()->addMinutes(max(1, SettingsCatalog::int('prescriptions.pharmacy_response_minutes'))),
                ]);

                $request->forceFill(['reference' => PrescriptionRequest::referenceFor($request->id)])->save();

                return $request;
            });
        } catch (Throwable $e) {
            foreach ($stored as $image) {
                Storage::disk('local')->delete($image['path']);
            }

            throw $e;
        }

        $this->notifications->sent($request->fresh(['customer', 'restaurant.owner', 'serviceZone']));

        return $request->fresh();
    }

    private function assertWithinLimits(User $customer, Restaurant $place): void
    {
        $open = PrescriptionRequest::query()
            ->where('user_id', $customer->id)
            ->whereIn('status', PrescriptionStatus::openValues());

        $samePlace = (clone $open)->where('restaurant_id', $place->id)->value('id');

        if ($samePlace !== null) {
            throw new ApiException(
                'prescription_already_open',
                'لديك روشتة مفتوحة لدى هذه الصيدلية بالفعل — تابعها أو ألغِها أولًا',
                422,
                meta: ['prescription_id' => (int) $samePlace],
            );
        }

        $maxOpen = max(1, SettingsCatalog::int('prescriptions.max_open_per_customer'));

        if ($open->count() >= $maxOpen) {
            throw new ApiException(
                'prescription_open_limit',
                'بلغت الحد الأقصى للروشتات المفتوحة — يرجى انتظار الرد على إحداها أو إلغاؤها',
                422,
                meta: ['max_open' => $maxOpen],
            );
        }

        $daily = max(1, SettingsCatalog::int('prescriptions.daily_limit_per_customer'));
        $sentToday = PrescriptionRequest::query()
            ->where('user_id', $customer->id)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($sentToday >= $daily) {
            throw new ApiException(
                'prescription_daily_limit',
                'بلغت الحد اليومي لإرسال الروشتات — يرجى المحاولة لاحقًا',
                429,
                meta: ['daily_limit' => $daily],
            );
        }
    }

    /** @return array{path: string, mime: string|null, bytes: int|null, width: int|null, height: int|null} */
    private static function describe(string $path): array
    {
        $disk = Storage::disk('local');
        $absolute = $disk->path($path);
        $size = @getimagesize($absolute);

        return [
            'path' => $path,
            'mime' => $size['mime'] ?? $disk->mimeType($path) ?: null,
            'bytes' => $disk->size($path),
            'width' => $size[0] ?? null,
            'height' => $size[1] ?? null,
        ];
    }

    // ------------------------------------------------------------------ the pharmacy

    /**
     * @param  array{total: float|int|string, prep_minutes: int|string, items?: list<array{name: string, quantity?: int|string, price?: float|int|string|null}>|null, note?: string|null}  $data
     */
    public function quote(User $actor, PrescriptionRequest $request, array $data): PrescriptionRequest
    {
        $prep = (int) $data['prep_minutes'];
        AcceptOrderAction::assertPrepMinutes($prep);

        $items = collect($data['items'] ?? [])
            ->filter(fn ($row) => is_array($row) && trim((string) ($row['name'] ?? '')) !== '')
            ->map(fn (array $row) => [
                'name' => trim((string) $row['name']),
                'quantity' => max(1, (int) ($row['quantity'] ?? 1)),
                'price' => isset($row['price']) && $row['price'] !== '' ? round((float) $row['price'], 2) : null,
            ])
            ->values()
            ->all();

        $requoted = false;

        $fresh = DB::transaction(function () use ($actor, $request, $data, $prep, $items, &$requoted) {
            /** @var PrescriptionRequest $locked */
            $locked = PrescriptionRequest::query()->lockForUpdate()->findOrFail($request->id);
            self::assertOpenFor($locked, 'quote');

            $requoted = $locked->status === PrescriptionStatus::Quoted;

            $locked->update([
                'status' => PrescriptionStatus::Quoted,
                'quote_total' => round((float) $data['total'], 2),
                'quote_items' => $items === [] ? null : $items,
                'quote_note' => ($data['note'] ?? null) !== null && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null,
                'quote_prep_minutes' => $prep,
                'quoted_at' => now(),
                'quoted_by' => $actor->id,
                'expires_at' => now()->addMinutes(max(1, SettingsCatalog::int('prescriptions.quote_valid_minutes'))),
            ]);

            return $locked;
        });

        $this->notifications->quoted($fresh->fresh(['customer', 'restaurant']), $requoted);

        return $fresh->fresh();
    }

    public function declineByPharmacy(PrescriptionRequest $request, string $reasonCode, ?string $note): PrescriptionRequest
    {
        $note = $note !== null && trim($note) !== '' ? trim($note) : null;

        if ($reasonCode === PrescriptionReasons::OTHER && $note === null) {
            throw new ApiException('decline_note_required', 'يرجى كتابة سبب الاعتذار', 422, ['note' => ['يرجى كتابة سبب الاعتذار']]);
        }

        $closed = $this->close($request, PrescriptionStatus::DeclinedByPharmacy, 'decline', [
            'declined_by' => PrescriptionRequest::DECLINED_BY_PHARMACY,
            'decline_reason_code' => $reasonCode,
            'decline_note' => $note,
        ]);

        $this->notifications->declinedByPharmacy($closed->fresh(['customer', 'restaurant']));

        return $closed;
    }

    // ------------------------------------------------------------------ the customer

    public function declineByCustomer(User $customer, PrescriptionRequest $request, ?string $reasonCode, ?string $note): PrescriptionRequest
    {
        abort_unless((int) $request->user_id === (int) $customer->id, 404);

        $closed = $this->close($request, PrescriptionStatus::DeclinedByCustomer, 'customer_decline', [
            'declined_by' => PrescriptionRequest::DECLINED_BY_CUSTOMER,
            'decline_reason_code' => $reasonCode,
            'decline_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
        ]);

        $this->notifications->closedForPharmacy($closed->fresh(['restaurant.owner']));

        return $closed;
    }

    public function cancel(User $customer, PrescriptionRequest $request): PrescriptionRequest
    {
        abort_unless((int) $request->user_id === (int) $customer->id, 404);

        $closed = $this->close($request, PrescriptionStatus::Cancelled, 'cancel');

        $this->notifications->closedForPharmacy($closed->fresh(['restaurant.owner']));

        return $closed;
    }

    /**
     * doc 112 D-186 — the quote becomes an ordinary order, in one transaction.
     */
    public function acceptQuote(User $customer, PrescriptionRequest $request, string $paymentMethod, float $expectedTotal): PrescriptionRequest
    {
        abort_unless((int) $request->user_id === (int) $customer->id, 404);
        ReviewAccess::refuseRealWork($customer);

        $order = DB::transaction(function () use ($customer, $request, $paymentMethod, $expectedTotal) {
            /** @var PrescriptionRequest $locked */
            $locked = PrescriptionRequest::query()->lockForUpdate()->findOrFail($request->id);
            self::assertOpenFor($locked, 'accept');

            /** @var Restaurant $place */
            $place = Restaurant::query()->withTrashed()->with('owner')->findOrFail($locked->restaurant_id);
            $address = $locked->address_id === null ? null : UserAddress::query()->with(['city', 'serviceZone'])->find($locked->address_id);
            $user = User::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

            $priced = $this->pricer->price($user, $place, $address, (float) $locked->quote_total, $paymentMethod);

            if ($priced['blockers'] !== []) {
                throw CheckoutPricer::refusal($priced['blockers']);
            }

            if (abs((float) $priced['total'] - $expectedTotal) > 0.005) {
                throw new ApiException(
                    'prescription_total_changed',
                    'تغيّر إجمالي الطلب منذ عرضه — راجع العرض مرة أخرى',
                    409,
                    meta: ['total' => (float) $priced['total']],
                );
            }

            $order = $this->placeOrder($user, $locked, $place, $address, $priced, $paymentMethod);

            $locked->update([
                'status' => PrescriptionStatus::Accepted,
                'order_group_id' => $order->order_group_id,
                'order_id' => $order->id,
                'closed_at' => now(),
            ]);

            // The pharmacy's quote is its answer: the order is accepted at the prep time it
            // quoted, and the customer's «قبول» is their confirmation (doc 99 D-172).
            $this->accept->commit(
                $place->owner ?? $user,
                $order->fresh(),
                (int) $locked->quote_prep_minutes,
                null,
                OrderStatusActorType::Restaurant,
                ['reason_code' => 'prescription_quote_accepted', 'meta' => ['prescription_request_id' => $locked->id]],
                customerApproved: true,
            );

            return $order;
        });

        $fresh = $request->fresh(['restaurant.owner', 'order']);
        $this->notifications->accepted($fresh, $order->fresh());

        return $fresh;
    }

    /** @param  array<string, mixed>  $priced */
    private function placeOrder(User $user, PrescriptionRequest $request, Restaurant $place, UserAddress $address, array $priced, string $paymentMethod): Order
    {
        $key = 'rx-'.$request->id;
        $subtotal = (float) $priced['subtotal'];
        $deliveryFee = (float) $priced['delivery_fee'];
        $platformFee = (float) $priced['platform_fee'];
        $outstanding = (float) $priced['outstanding_fees'];
        $freeReason = $priced['free_delivery_reason'];

        $group = OrderGroup::create([
            'group_number' => OrderNumber::pending($key),
            'idempotency_key' => $key,
            'origin' => 'app',
            'user_id' => $user->id,
            'address_id' => $address->id,
            'city_id' => $address->city_id,
            'service_zone_id' => $address->service_zone_id,
            'payment_method' => $paymentMethod,
            'restaurant_count' => 1,
            'dispatch_mode' => 'driver_per_restaurant',
            'delivery_address_text' => $address->composeText(),
            'delivery_contact_phone' => $address->resolvedContactPhone($user),
            'delivery_latitude' => $address->latitude,
            'delivery_longitude' => $address->longitude,
            'max_distance_km' => $priced['max_distance_km'],
            'delivery_pricing_rule_id' => $priced['delivery_pricing_rule_id'],
            'subtotal' => $subtotal,
            'discount_amount' => 0,
            'promo_code_id' => null,
            'delivery_base_fee' => $priced['delivery_base_fee'],
            'extra_stop_fee_total' => 0,
            'delivery_fee' => $deliveryFee,
            'delivery_discount_id' => $priced['delivery_discount_id'] ?? null,
            'delivery_discount_amount' => $priced['delivery_discount_amount'] ?? 0,
            'platform_fee' => $platformFee,
            'outstanding_fees' => $outstanding,
            'total' => $priced['total'],
            'rollup_status' => 'pending',
            'customer_note' => $request->note,
            'placed_at' => now(),
        ]);

        $groupNumber = OrderNumber::forGroup($group->id);
        $group->update(['group_number' => $groupNumber]);

        $order = Order::create([
            'order_group_id' => $group->id,
            'prescription_request_id' => $request->id,
            'origin' => 'app',
            'order_number' => OrderNumber::forSubOrder($groupNumber, 1),
            'group_sequence' => 1,
            'idempotency_key' => $key.'-1',
            'user_id' => $user->id,
            'restaurant_id' => $place->id,
            'city_id' => $address->city_id,
            'service_zone_id' => $address->service_zone_id,
            'status' => OrderStatus::Pending,
            'payment_method' => $paymentMethod,
            'restaurant_name_snapshot' => $place->name_ar,
            'customer_name_snapshot' => $user->name,
            'delivery_address_text' => $address->composeText(),
            'delivery_contact_phone' => $address->resolvedContactPhone($user),
            'delivery_latitude' => $address->latitude,
            'delivery_longitude' => $address->longitude,
            'distance_km' => $priced['distance_km'],
            'delivery_pricing_rule_id' => $priced['delivery_pricing_rule_id'],
            'subtotal' => $subtotal,
            'discount_share' => 0,
            'delivery_fee_share' => $deliveryFee,
            'delivery_discount_share' => $priced['delivery_discount_captain_share'] ?? 0,
            'platform_fee_share' => $platformFee,
            'total' => round($subtotal + $deliveryFee + $platformFee, 2),
            'min_order_value_snapshot' => $place->min_order_value,
            'commission_rate_snapshot' => round((float) $place->commission_rate, 2),
            'commission_amount' => Order::commissionOn($subtotal, (float) $place->commission_rate),
            'place_discount' => 0,
            'pickup_otp' => Otp::orderCode(),
            'pickup_code_required' => SettingsCatalog::bool('orders.pickup_code_required'),
            'delivery_code_required' => SettingsCatalog::bool('orders.delivery_code_required'),
            'free_delivery_reason' => $freeReason,
            'delivery_address_snapshot' => CreateOrderAction::addressSnapshot($address),
            'business_date' => BusinessTime::date(),
            'customer_note' => $request->note,
            'placed_at' => now(),
        ]);

        // One line: the prescription, at the quoted price. The items the pharmacy listed
        // ride as the line's note — the captain's card reads the line, never the photos.
        $order->items()->create([
            'product_id' => null,
            'product_name_ar_snapshot' => 'روشتة طبية '.$request->reference,
            'product_name_en_snapshot' => 'Prescription '.$request->reference,
            'product_image_snapshot' => null,
            'unit_price_snapshot' => $subtotal,
            'options_total' => 0,
            'quantity' => 1,
            'line_total' => $subtotal,
            'note' => self::itemsText($request->quote_items),
        ]);

        $order->statusHistory()->create([
            'from_status' => null,
            'to_status' => OrderStatus::Pending->value,
            'actor_type' => OrderStatusActorType::Customer,
            'actor_id' => $user->id,
            'reason_code' => 'prescription_quote_accepted',
            'meta' => ['prescription_request_id' => $request->id],
        ]);

        $group->payment()->create([
            'user_id' => $user->id,
            'method' => $paymentMethod,
            'provider' => 'manual',
            'status' => 'pending',
            'amount' => 0,
        ]);

        // The carried fee is this order's now, exactly as at checkout.
        if ($outstanding > 0) {
            $user->forceFill(['outstanding_fees' => 0])->save();
        }

        return $order;
    }

    /** «بانادول × 2، فيتامين سي × 1» — the quoted items as the order line's note (255 max). */
    public static function itemsText(?array $items): ?string
    {
        if ($items === null || $items === []) {
            return null;
        }

        $text = collect($items)
            ->map(fn (array $row) => trim((string) ($row['name'] ?? '')).' × '.max(1, (int) ($row['quantity'] ?? 1)))
            ->implode('، ');

        return mb_strlen($text) > 255 ? mb_substr($text, 0, 254).'…' : $text;
    }

    // ------------------------------------------------------------------ the clock

    /** `cr7:tick` — every open request past its `expires_at`. Answers how many expired. */
    public function expireDue(): int
    {
        $ids = PrescriptionRequest::query()
            ->whereIn('status', PrescriptionStatus::openValues())
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->limit(200)
            ->pluck('id');

        $count = 0;

        foreach ($ids as $id) {
            $result = DB::transaction(function () use ($id) {
                /** @var PrescriptionRequest|null $locked */
                $locked = PrescriptionRequest::query()->lockForUpdate()->find($id);

                if ($locked === null || ! $locked->isOpen() || $locked->expires_at === null || $locked->expires_at->isFuture()) {
                    return null;
                }

                $was = $locked->status;
                $locked->update(['status' => PrescriptionStatus::Expired, 'closed_at' => now()]);

                return [$locked, $was];
            });

            if ($result === null) {
                continue;
            }

            [$expired, $was] = $result;
            $count++;

            if ($was === PrescriptionStatus::Pending) {
                $this->notifications->expiredForCustomer($expired->fresh(['customer', 'restaurant']));
            }

            $this->notifications->closedForPharmacy($expired->fresh(['restaurant.owner']), $was);
        }

        return $count;
    }

    // ------------------------------------------------------------------ shared

    /** @param  array<string, mixed>  $extra */
    private function close(PrescriptionRequest $request, PrescriptionStatus $to, string $action, array $extra = []): PrescriptionRequest
    {
        return DB::transaction(function () use ($request, $to, $action, $extra) {
            /** @var PrescriptionRequest $locked */
            $locked = PrescriptionRequest::query()->lockForUpdate()->findOrFail($request->id);
            self::assertOpenFor($locked, $action);

            $locked->update(['status' => $to, 'closed_at' => now(), ...$extra]);

            return $locked->fresh();
        });
    }

    /**
     * Which states each action may start from, and the clock: a request past its
     * `expires_at` is closed whether or not the sweep has reached it yet.
     */
    private static function assertOpenFor(PrescriptionRequest $request, string $action): void
    {
        $allowed = match ($action) {
            'quote', 'decline' => [PrescriptionStatus::Pending, PrescriptionStatus::Quoted],
            'accept', 'customer_decline' => [PrescriptionStatus::Quoted],
            'cancel' => [PrescriptionStatus::Pending],
        };

        $expired = $request->expires_at !== null && $request->expires_at->isPast();

        if (! in_array($request->status, $allowed, true) || ($expired && $request->isOpen())) {
            throw new ApiException(
                'prescription_not_open',
                $expired && $request->isOpen()
                    ? 'انتهت مهلة هذه الروشتة'
                    : 'لا يمكن تنفيذ هذا الإجراء على الروشتة في حالتها الحالية',
                409,
                meta: ['status' => $request->status->value],
            );
        }
    }
}
