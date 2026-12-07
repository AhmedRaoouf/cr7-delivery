<?php

namespace App\Http\Controllers\Api\Customer;

use App\Enums\PrescriptionStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Concerns\FiltersLists;
use App\Http\Controllers\Concerns\StreamsPrescriptionImages;
use App\Http\Controllers\Controller;
use App\Http\Resources\Shared\PrescriptionRequestResource;
use App\Models\PrescriptionRequest;
use App\Models\Restaurant;
use App\Support\ApiResponse;
use App\Support\Locale;
use App\Support\Prescriptions\PrescriptionPricer;
use App\Support\Prescriptions\PrescriptionReasons;
use App\Support\Prescriptions\PrescriptionRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** doc 112 — «ابعت الروشتة للصيدلية», the customer's half. */
class PrescriptionController extends Controller
{
    use FiltersLists;
    use StreamsPrescriptionImages;

    public function __construct(private readonly PrescriptionRequests $prescriptions, private readonly PrescriptionPricer $pricer) {}

    public function store(Request $request): JsonResponse
    {
        // HEIC is converted on the phone (D-184); one that slips through is named, not
        // answered with a generic «the file must be an image».
        foreach ((array) $request->file('images', []) as $file) {
            if ($file instanceof UploadedFile && in_array(strtolower((string) $file->getClientOriginalExtension()), ['heic', 'heif'], true)) {
                throw new ApiException('unsupported_file_type', 'صيغة HEIC غير مدعومة — يرجى إرسال الصورة بصيغة JPG أو PNG', 422, ['images' => ['صيغة HEIC غير مدعومة']]);
            }
        }

        $validated = $request->validate([
            'restaurant_id' => ['required', 'integer'],
            'address_id' => ['required', 'integer'],
            'images' => ['required', 'array', 'min:1', 'max:'.PrescriptionRequests::MAX_IMAGES],
            'images.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.PrescriptionRequests::MAX_IMAGE_KB],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], ['images' => 'صور الروشتة', 'images.*' => 'صورة الروشتة', 'note' => 'الملاحظة']);

        $place = Restaurant::query()->with('storeCategory')->where('is_active', true)->find($validated['restaurant_id']);

        if ($place === null) {
            throw new ApiException('not_found', 'الصيدلية غير موجودة', 404);
        }

        $rx = $this->prescriptions->send(
            $request->user(),
            $place,
            (int) $validated['address_id'],
            array_values($request->file('images')),
            $validated['note'] ?? null,
        );

        return ApiResponse::success(
            $this->present($request, $rx),
            'تم إرسال الروشتة إلى الصيدلية، وسيصلك إشعار عند الرد',
            status: 201,
        );
    }

    public function index(Request $request): JsonResponse
    {
        $params = $this->listParams($request);

        $query = PrescriptionRequest::query()
            ->with(['restaurant', 'order'])
            ->where('user_id', $request->user()->id);

        $this->whereInList($query, 'status', $params->enum('status', array_column(PrescriptionStatus::cases(), 'value')));

        $page = $query->latest('id')->paginate($params->perPage());

        return $this->paginated($page, PrescriptionRequestResource::list($page->items(), PrescriptionRequestResource::CUSTOMER, $request));
    }

    public function show(Request $request, PrescriptionRequest $prescription): JsonResponse
    {
        $this->ensureOwned($request, $prescription);

        return ApiResponse::success($this->present($request, $prescription));
    }

    public function image(Request $request, PrescriptionRequest $prescription, int $index): StreamedResponse
    {
        $this->ensureOwned($request, $prescription);

        return $this->streamImage($prescription, $index);
    }

    public function accept(Request $request, PrescriptionRequest $prescription): JsonResponse
    {
        $this->ensureOwned($request, $prescription);

        $validated = $request->validate([
            'payment_method' => ['required', 'in:cash,vodafone_cash,instapay'],
            'expected_total' => ['required', 'numeric', 'min:0'],
        ]);

        $rx = $this->prescriptions->acceptQuote(
            $request->user(),
            $prescription,
            $validated['payment_method'],
            (float) $validated['expected_total'],
        );

        return ApiResponse::success($this->present($request, $rx), 'تم تأكيد الطلب وإرساله إلى الصيدلية');
    }

    public function decline(Request $request, PrescriptionRequest $prescription): JsonResponse
    {
        $this->ensureOwned($request, $prescription);

        $validated = $request->validate([
            'reason_code' => ['nullable', 'string', Rule::in(PrescriptionReasons::customerCodes())],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $rx = $this->prescriptions->declineByCustomer($request->user(), $prescription, $validated['reason_code'] ?? null, $validated['note'] ?? null);

        return ApiResponse::success($this->present($request, $rx), 'تم رفض عرض السعر');
    }

    public function cancel(Request $request, PrescriptionRequest $prescription): JsonResponse
    {
        $this->ensureOwned($request, $prescription);

        $rx = $this->prescriptions->cancel($request->user(), $prescription);

        return ApiResponse::success($this->present($request, $rx), 'تم إلغاء الروشتة');
    }

    /** Both lists of reasons, in the request's language — any signed-in client. */
    public function reasons(Request $request): JsonResponse
    {
        return ApiResponse::success(PrescriptionReasons::catalogue(Locale::current($request)));
    }

    /** @return array<string, mixed> */
    private function present(Request $request, PrescriptionRequest $rx): array
    {
        $rx->loadMissing(['restaurant', 'order']);

        // The live price only while a quote waits for the customer: delivery and the
        // service fee are today's, exactly what `accept` will charge.
        $pricing = $rx->status === PrescriptionStatus::Quoted
            ? PrescriptionPricer::forScreen($this->pricer->price(
                $request->user(),
                $rx->restaurant,
                $rx->address()->with(['city', 'serviceZone'])->first(),
                (float) $rx->quote_total,
            ))
            : null;

        return (new PrescriptionRequestResource($rx, PrescriptionRequestResource::CUSTOMER, $pricing))->toArray($request);
    }

    private function ensureOwned(Request $request, PrescriptionRequest $prescription): void
    {
        abort_unless((int) $prescription->user_id === (int) $request->user()->id, 404);
    }
}
