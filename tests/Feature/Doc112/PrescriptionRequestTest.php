<?php

namespace Tests\Feature\Doc112;

use App\Enums\AdminScopeType;
use App\Enums\OrderStatus;
use App\Models\City;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Permission;
use App\Models\PrescriptionRequest;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\StoreCategory;
use App\Models\User;
use App\Support\FirstOrderPerk;
use App\Support\Prescriptions\PrescriptionRequests;
use App\Support\Settings;
use Database\Seeders\PermissionsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTrips;
use Tests\Concerns\SendsPushesAfterTheResponse;
use Tests\TestCase;

/**
 * doc 112 — «ابعت الروشتة للصيدلية»: who may send what to whom, who may see the photos,
 * the pharmacy's price or reason, the order an accepted price becomes (money to the
 * piastre, accepted like an approved amendment, no new-order ring), and the clock.
 */
class PrescriptionRequestTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;
    use SendsPushesAfterTheResponse;

    private Restaurant $pharmacy;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->seedLocation();
        $this->seed([PermissionsSeeder::class, RolesSeeder::class]);
        $this->configureFirebase();
        $this->fakeFcm();

        Settings::set(FirstOrderPerk::SETTING, false, 'delivery');
        Settings::set('payment.vodafone_cash_number', '01099450110', 'payment');

        $this->pharmacy = $this->pharmacy('صيدلية النور');
        $this->customer = $this->makeCustomer();
        $this->makeAddress($this->customer);
    }

    // ------------------------------------------------------------------ send

    public function test_a_customer_sends_photos_to_an_open_pharmacy_and_they_stay_private(): void
    {
        $response = $this->send()->assertCreated();
        $id = (int) $response->json('data.id');

        $response
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.reference', PrescriptionRequest::referenceFor($id))
            ->assertJsonPath('data.images_count', 2)
            ->assertJsonPath('data.images.0.file_url', "prescriptions/{$id}/images/0")
            ->assertJsonPath('data.quote', null)
            ->assertJsonPath('data.customer', null);

        $rx = PrescriptionRequest::query()->firstOrFail();

        foreach ($rx->images as $image) {
            $this->assertStringStartsWith('prescriptions/', $image['path']);
            Storage::disk('local')->assertExists($image['path']);
        }

        // Nothing on the public disk, and no storage path in the payload.
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertStringNotContainsString($rx->images[0]['path'], $response->getContent());

        $this->assertEqualsWithDelta(30 * 60, $rx->secondsLeft(), 5);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->pharmacy->user_id, 'type' => 'prescription.new_restaurant']);
    }

    public function test_only_a_pharmacy_takes_a_prescription(): void
    {
        $restaurant = $this->makeRestaurant('كنج بروست');

        $this->send(['restaurant_id' => $restaurant->id])->assertStatus(422)->assertJsonPath('error', 'not_a_pharmacy');
        $this->assertSame(0, PrescriptionRequest::query()->count());
    }

    public function test_a_closed_pharmacy_refuses_with_a_clear_sentence(): void
    {
        $this->pharmacy->update(['is_open_manual' => false]);

        $this->send()->assertStatus(422)
            ->assertJsonPath('error', 'place_closed')
            ->assertJsonPath('message', 'الصيدلية مغلقة الآن — أرسل الروشتة إلى صيدلية مفتوحة');
    }

    public function test_one_to_four_jpeg_png_or_webp_images_and_heic_is_named(): void
    {
        $this->send(['images' => []])->assertStatus(422)->assertJsonPath('error', 'validation_failed');

        $five = array_map(fn ($i) => UploadedFile::fake()->image("rx{$i}.jpg", 400, 500), range(1, 5));
        $this->send(['images' => $five])->assertStatus(422)->assertJsonValidationErrors('images');

        $this->send(['images' => [UploadedFile::fake()->create('rx.pdf', 50, 'application/pdf')]])
            ->assertStatus(422)->assertJsonValidationErrors('images.0');

        $this->send(['images' => [UploadedFile::fake()->create('rx.heic', 50, 'image/heic')]])
            ->assertStatus(422)->assertJsonPath('error', 'unsupported_file_type');

        $this->send(['images' => [UploadedFile::fake()->image('big.jpg', 400, 500)->size(9000)]])
            ->assertStatus(422)->assertJsonValidationErrors('images.0');

        $this->assertSame(0, PrescriptionRequest::query()->count());
    }

    public function test_the_address_must_be_the_customers_own(): void
    {
        $stranger = $this->makeCustomer();
        $theirs = $this->makeAddress($stranger);

        $this->send(['address_id' => $theirs->id])->assertStatus(422)->assertJsonPath('error', 'address_not_found');
        $this->assertSame(0, PrescriptionRequest::query()->count());
    }

    public function test_spam_limits_per_pharmacy_open_and_per_day(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');

        $this->send()->assertStatus(422)
            ->assertJsonPath('error', 'prescription_already_open')
            ->assertJsonPath('meta.prescription_id', $id);

        Settings::set('prescriptions.max_open_per_customer', 2, 'prescriptions');
        $this->send(['restaurant_id' => $this->pharmacy('صيدلية الحياة')->id])->assertCreated();
        $this->send(['restaurant_id' => $this->pharmacy('صيدلية جمصة')->id])->assertStatus(422)->assertJsonPath('error', 'prescription_open_limit');

        // Closed ones do not count as open, but they count for the day.
        PrescriptionRequest::query()->update(['status' => 'cancelled']);
        Settings::set('prescriptions.daily_limit_per_customer', 2, 'prescriptions');
        $this->send()->assertStatus(429)->assertJsonPath('error', 'prescription_daily_limit');
    }

    public function test_the_switch_off_refuses_and_hides_the_door(): void
    {
        Settings::set('prescriptions.enabled', false, 'prescriptions');

        $this->send()->assertStatus(403)->assertJsonPath('error', 'prescriptions_disabled');
        $this->getJson('/api/v1/config')->assertJsonPath('data.prescriptions.enabled', false);
        $this->getJson("/api/v1/restaurants/{$this->pharmacy->id}")->assertJsonPath('data.accepts_prescriptions', false);
    }

    public function test_the_place_payloads_say_which_places_take_prescriptions(): void
    {
        $restaurant = $this->makeRestaurant('كنج بروست');

        $this->getJson('/api/v1/config')
            ->assertJsonPath('data.prescriptions', ['enabled' => true, 'max_images' => 4, 'max_image_mb' => 8]);
        $this->getJson("/api/v1/restaurants/{$this->pharmacy->id}")->assertJsonPath('data.accepts_prescriptions', true);
        $this->getJson("/api/v1/restaurants/{$restaurant->id}")->assertJsonPath('data.accepts_prescriptions', false);

        $this->asPlace()->getJson('/api/v1/restaurant/me')
            ->assertJsonPath('data.store_category_slug', 'pharmacies')
            ->assertJsonPath('data.accepts_prescriptions', true);
    }

    // ------------------------------------------------------------------ who sees the photos

    public function test_only_the_customer_the_pharmacy_and_an_admin_in_scope_open_a_photo(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');
        $rx = PrescriptionRequest::query()->firstOrFail();

        $this->asCustomer()->get("/api/v1/prescriptions/{$id}/images/0")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', (string) $this->asCustomer()->get("/api/v1/prescriptions/{$id}/images/1")->headers->get('Cache-Control'));
        $this->asCustomer()->get("/api/v1/prescriptions/{$id}/images/7")->assertNotFound();

        Sanctum::actingAs($this->makeCustomer());
        $this->withHeaders(['X-App' => 'app'])->getJson("/api/v1/prescriptions/{$id}/images/0")->assertNotFound();
        $this->withHeaders(['X-App' => 'app'])->getJson("/api/v1/prescriptions/{$id}")->assertNotFound();

        $this->asPlace()->get("/api/v1/restaurant/prescriptions/{$id}/images/0")->assertOk();
        $other = $this->pharmacy('صيدلية الحياة');
        Sanctum::actingAs($other->owner);
        $this->withHeaders(['X-App' => 'restaurant'])->getJson("/api/v1/restaurant/prescriptions/{$id}/images/0")->assertNotFound();
        $this->withHeaders(['X-App' => 'restaurant'])->getJson("/api/v1/restaurant/prescriptions/{$id}")->assertNotFound();

        $this->asAdmin($this->adminWith(['orders.view']))->get("/api/v1/admin/prescriptions/{$id}/images/0")->assertOk();
        $this->asAdmin($this->adminWith([]))->getJson("/api/v1/admin/prescriptions/{$id}/images/0")->assertForbidden();

        $elsewhere = City::query()->create(['name_ar' => 'المنصورة الجديدة', 'name_en' => 'New Mansoura', 'center_lat' => 31.5, 'center_lng' => 31.2, 'pricing_type' => 'fixed_zone', 'default_min_order' => 0, 'is_active' => true]);
        $scoped = $this->adminWith(['orders.view'], $elsewhere);
        $this->asAdmin($scoped)->getJson("/api/v1/admin/prescriptions/{$id}/images/0")->assertNotFound();
        $this->asAdmin($scoped)->getJson('/api/v1/admin/prescriptions')->assertOk()->assertJsonCount(0, 'data');

        // A captain is none of the three: every door is closed by the account type.
        $captain = $this->captain();
        Sanctum::actingAs($captain->user);
        $this->withHeaders(['X-App' => 'app'])->getJson("/api/v1/prescriptions/{$id}/images/0")->assertForbidden();
        $this->withHeaders(['X-App' => 'app'])->getJson("/api/v1/restaurant/prescriptions/{$id}/images/0")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeaders(['X-App' => 'app', 'Authorization' => ''])->getJson("/api/v1/prescriptions/{$id}/images/0")->assertUnauthorized();

        $this->assertNotNull($rx);
    }

    public function test_the_pharmacy_sees_a_first_name_and_area_never_the_phone(): void
    {
        $this->customer->update(['name' => 'منى عبد الرحمن']);
        $id = $this->send()->assertCreated()->json('data.id');

        $response = $this->asPlace()->getJson('/api/v1/restaurant/prescriptions?filter[status]=pending')
            ->assertOk()
            ->assertJsonPath('meta.counts', ['pending' => 1, 'quoted' => 0])
            ->assertJsonPath('data.0.customer.name', 'منى')
            ->assertJsonPath('data.0.customer.area', 'وسط جمصة')
            ->assertJsonPath('data.0.images.0.file_url', "restaurant/prescriptions/{$id}/images/0");

        $this->assertStringNotContainsString($this->customer->phone, $response->getContent());

        $this->asAdmin($this->adminWith(['orders.view']))->getJson("/api/v1/admin/prescriptions/{$id}")
            ->assertOk()
            ->assertJsonPath('data.customer.phone', $this->customer->phone)
            ->assertJsonPath('data.images.0.file_url', "admin/prescriptions/{$id}/images/0");
    }

    // ------------------------------------------------------------------ the pharmacy answers

    public function test_the_pharmacy_quotes_and_may_requote_until_the_customer_answers(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');

        $this->quote(['total' => 350, 'prep_minutes' => 500])->assertStatus(422)->assertJsonPath('error', 'prep_minutes_out_of_range');
        $this->quote(['total' => 0, 'prep_minutes' => 15])->assertStatus(422)->assertJsonValidationErrors('total');

        $this->quote(['total' => 350, 'prep_minutes' => 15, 'note' => 'متوفر بديل', 'items' => [
            ['name' => 'بانادول', 'quantity' => 2, 'price' => 40],
            ['name' => 'فيتامين سي'],
        ]])->assertOk()
            ->assertJsonPath('data.status', 'quoted')
            ->assertJsonPath('data.quote.total', 350)
            ->assertJsonPath('data.quote.items.1', ['name' => 'فيتامين سي', 'quantity' => 1, 'price' => null]);

        $this->assertDatabaseHas('notifications', ['user_id' => $this->customer->id, 'type' => 'prescription.quoted']);

        $this->asCustomer()->getJson("/api/v1/prescriptions/{$id}")
            ->assertOk()
            ->assertJsonPath('data.pricing.subtotal', 350)
            ->assertJsonPath('data.pricing.delivery_fee', 20)
            ->assertJsonPath('data.pricing.platform_fee', 5)
            ->assertJsonPath('data.pricing.total', 375)
            ->assertJsonPath('data.pricing.blockers', []);

        $this->quote(['total' => 300, 'prep_minutes' => 10])->assertOk()->assertJsonPath('data.quote.total', 300);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->customer->id, 'type' => 'prescription.requoted']);
        $this->asCustomer()->getJson("/api/v1/prescriptions/{$id}")->assertJsonPath('data.pricing.total', 325);
    }

    public function test_the_pharmacy_declines_with_a_reason_and_other_needs_its_note(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');

        $this->asPlace()->postJson("/api/v1/restaurant/prescriptions/{$id}/decline", ['reason_code' => 'nonsense'])->assertStatus(422);
        $this->asPlace()->postJson("/api/v1/restaurant/prescriptions/{$id}/decline", ['reason_code' => 'other'])
            ->assertStatus(422)->assertJsonPath('error', 'decline_note_required');

        $this->asPlace()->postJson("/api/v1/restaurant/prescriptions/{$id}/decline", ['reason_code' => 'unavailable', 'note' => 'غير متوفر اليوم'])
            ->assertOk()
            ->assertJsonPath('data.status', 'declined_by_pharmacy')
            ->assertJsonPath('data.decline.reason', 'الأدوية غير متوفرة حاليًا');

        $this->asCustomer()->withHeader('Accept-Language', 'en')->getJson("/api/v1/prescriptions/{$id}")
            ->assertJsonPath('data.decline.by', 'pharmacy')
            ->assertJsonPath('data.decline.reason', 'The medicines are not available right now')
            ->assertJsonPath('data.decline.note', 'غير متوفر اليوم');

        $this->assertDatabaseHas('notifications', ['user_id' => $this->customer->id, 'type' => 'prescription.declined']);

        // Closed is closed: no quote, no second decline.
        $this->quote(['total' => 100, 'prep_minutes' => 10])->assertStatus(409)->assertJsonPath('error', 'prescription_not_open');
    }

    public function test_the_reasons_come_from_the_server_in_the_requests_language(): void
    {
        $this->asCustomer()->withHeader('Accept-Language', 'en')->getJson('/api/v1/prescription-reasons')
            ->assertOk()
            ->assertJsonPath('data.pharmacy.0', ['code' => 'unavailable', 'label' => 'The medicines are not available right now'])
            ->assertJsonPath('data.customer.0.code', 'too_expensive');

        $this->asPlace()->getJson('/api/v1/prescription-reasons')->assertOk()->assertJsonPath('data.pharmacy.3.label', 'سبب آخر');
    }

    // ------------------------------------------------------------------ the customer answers

    public function test_accepting_a_cash_quote_places_an_ordinary_confirmed_order(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');
        $this->quote(['total' => 350, 'prep_minutes' => 15, 'items' => [['name' => 'بانادول', 'quantity' => 2]]])->assertOk();

        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/accept", ['payment_method' => 'cash', 'expected_total' => 360])
            ->assertStatus(409)
            ->assertJsonPath('error', 'prescription_total_changed')
            ->assertJsonPath('meta.total', 375);

        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/accept", ['payment_method' => 'cash', 'expected_total' => 375])
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.order.status', 'confirmed');

        /** @var Order $order */
        $order = Order::query()->with(['items', 'orderGroup'])->firstOrFail();

        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertSame($id, (int) $order->prescription_request_id);
        $this->assertSame('app', $order->origin->value ?? $order->origin);
        $this->assertSame(15, (int) $order->prep_minutes);
        $this->assertSame($this->pharmacy->user_id, (int) $order->accepted_by);
        $this->assertEquals(350, (float) $order->subtotal);
        $this->assertEquals(20, (float) $order->delivery_fee_share);
        $this->assertEquals(5, (float) $order->platform_fee_share);
        $this->assertEquals(375, (float) $order->total);
        $this->assertEquals(375, (float) $order->orderGroup->total);
        $this->assertNotNull($order->pickup_otp);

        $line = $order->items->sole();
        $this->assertNull($line->product_id);
        $this->assertSame('روشتة طبية '.PrescriptionRequest::referenceFor($id), $line->product_name_ar_snapshot);
        $this->assertEquals(350, (float) $line->line_total);
        $this->assertSame('بانادول × 2', $line->note);

        $this->assertDatabaseHas('order_status_history', ['order_id' => $order->id, 'to_status' => 'accepted', 'actor_type' => 'restaurant', 'reason_code' => 'prescription_quote_accepted']);

        // The pharmacy already answered it: no «طلب جديد», a «وافق العميل» instead.
        $this->assertSame(0, Notification::query()->where('type', 'order.new')->count());
        $this->assertDatabaseHas('notifications', ['user_id' => $this->pharmacy->user_id, 'type' => 'prescription.accepted_restaurant', 'order_id' => $order->id]);
        $this->assertSame(0, (int) $order->fresh()->ring_attempts);

        // The customer's order screen names the prescription.
        $this->asCustomer()->getJson("/api/v1/orders/{$order->order_group_id}")
            ->assertOk()
            ->assertJsonPath('data.sub_orders.0.prescription_id', $id);

        // Accepting twice is refused.
        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/accept", ['payment_method' => 'cash', 'expected_total' => 375])
            ->assertStatus(409)->assertJsonPath('error', 'prescription_not_open');
        $this->assertSame(1, Order::query()->count());
    }

    public function test_accepting_by_transfer_opens_the_payment_window(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');
        $this->quote(['total' => 200, 'prep_minutes' => 10])->assertOk();

        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/accept", ['payment_method' => 'vodafone_cash', 'expected_total' => 225])
            ->assertOk()
            ->assertJsonPath('data.order.status', 'awaiting_payment');

        $group = Order::query()->firstOrFail()->order_group_id;

        $this->asCustomer()->getJson("/api/v1/orders/{$group}/payment")
            ->assertOk()
            ->assertJsonPath('data.gate_open', true)
            ->assertJsonPath('data.method', 'vodafone_cash')
            ->assertJsonPath('data.amount', 225);
    }

    public function test_the_cash_ceiling_applies_as_at_checkout(): void
    {
        Settings::set('payment.cash_max_total', 300, 'payment');
        $id = $this->send()->assertCreated()->json('data.id');
        $this->quote(['total' => 350, 'prep_minutes' => 10])->assertOk();

        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/accept", ['payment_method' => 'cash', 'expected_total' => 375])
            ->assertStatus(422)->assertJsonPath('error', 'cash_not_allowed');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_customer_declines_a_quote_or_cancels_a_pending_request(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');

        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/decline")->assertStatus(409);
        $this->quote(['total' => 100, 'prep_minutes' => 10])->assertOk();
        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/cancel")->assertStatus(409);

        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/decline", ['reason_code' => 'too_expensive'])
            ->assertOk()
            ->assertJsonPath('data.status', 'declined_by_customer')
            ->assertJsonPath('data.decline.reason', 'السعر مرتفع');
        $this->assertDatabaseHas('notifications', ['user_id' => $this->pharmacy->user_id, 'type' => 'prescription.closed_restaurant']);

        $id2 = $this->send()->assertCreated()->json('data.id');
        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id2}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

        $this->asCustomer()->getJson('/api/v1/prescriptions?filter[status]=cancelled')->assertOk()->assertJsonCount(1, 'data');
    }

    // ------------------------------------------------------------------ the clock

    public function test_requests_and_quotes_expire_and_the_right_side_is_told(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');
        $id2 = $this->send(['restaurant_id' => $this->pharmacy('صيدلية الحياة')->id])->assertCreated()->json('data.id');
        $this->quote(['total' => 100, 'prep_minutes' => 10], $id)->assertOk();

        $this->travel(31)->minutes();
        $this->assertSame(1, app(PrescriptionRequests::class)->expireDue());
        $this->assertSame('expired', PrescriptionRequest::query()->find($id2)->status->value);
        $this->assertSame('quoted', PrescriptionRequest::query()->find($id)->status->value);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->customer->id, 'type' => 'prescription.expired']);

        $this->travel(30)->minutes();
        // Past its clock but not yet swept: an accept is already refused.
        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id}/accept", ['payment_method' => 'cash', 'expected_total' => 125])
            ->assertStatus(409)->assertJsonPath('error', 'prescription_not_open');

        $this->artisan('cr7:tick', ['--loop' => 1])->assertSuccessful();
        $this->assertSame('expired', PrescriptionRequest::query()->find($id)->status->value);
        $this->assertSame(1, Notification::query()->where('type', 'prescription.expired')->count());
        $this->assertDatabaseHas('notifications', ['user_id' => $this->pharmacy->user_id, 'type' => 'prescription.closed_restaurant']);
    }

    public function test_the_admin_list_filters_and_counts_in_scope(): void
    {
        $id = $this->send()->assertCreated()->json('data.id');
        $id2 = $this->send(['restaurant_id' => $this->pharmacy('صيدلية الحياة')->id])->assertCreated()->json('data.id');
        $this->asCustomer()->postJson("/api/v1/prescriptions/{$id2}/cancel")->assertOk();

        $admin = $this->adminWith(['orders.view']);

        $this->asAdmin($admin)->getJson('/api/v1/admin/prescriptions?filter[status]=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reference', PrescriptionRequest::referenceFor($id))
            ->assertJsonPath('meta.counts.pending', 1)
            ->assertJsonPath('meta.counts.cancelled', 1);

        $this->asAdmin($admin)->getJson('/api/v1/admin/prescriptions?search='.PrescriptionRequest::referenceFor($id2))->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id2);
        $this->asAdmin($admin)->getJson("/api/v1/admin/prescriptions?filter[restaurant_id]={$this->pharmacy->id}")->assertJsonCount(1, 'data');
    }

    // ------------------------------------------------------------------ helpers

    private function pharmacy(string $name): Restaurant
    {
        $category = StoreCategory::query()->firstOrCreate(['slug' => 'pharmacies'], ['name_ar' => 'صيدليات', 'name_en' => 'Pharmacies', 'is_active' => true]);
        $place = $this->makeRestaurant($name);
        $place->update(['store_category_id' => $category->id, 'is_24_7' => true]);

        return $place->fresh('owner');
    }

    /** @param  array<string, mixed>  $overrides */
    private function send(array $overrides = []): TestResponse
    {
        $body = $overrides + [
            'restaurant_id' => $this->pharmacy->id,
            'address_id' => $this->customer->default_address_id,
            'images' => [UploadedFile::fake()->image('rx1.jpg', 600, 800), UploadedFile::fake()->image('rx2.png', 500, 700)],
            'note' => 'بدون بديل',
        ];

        return $this->asCustomer()->post('/api/v1/prescriptions', $body, ['Accept' => 'application/json']);
    }

    /** @param  array<string, mixed>  $body */
    private function quote(array $body, ?int $id = null): TestResponse
    {
        $id ??= (int) PrescriptionRequest::query()->max('id');

        return $this->asPlace()->postJson("/api/v1/restaurant/prescriptions/{$id}/quote", $body);
    }

    private function asCustomer(): static
    {
        Sanctum::actingAs($this->customer);

        return $this->withHeaders(['X-App' => 'app', 'Accept-Language' => 'ar']);
    }

    private function asPlace(): static
    {
        Sanctum::actingAs($this->pharmacy->owner);

        return $this->withHeaders(['X-App' => 'restaurant', 'Accept-Language' => 'ar']);
    }

    private function asAdmin(User $admin): static
    {
        Sanctum::actingAs($admin);

        return $this->withHeaders(['X-App' => 'admin', 'Accept-Language' => 'ar']);
    }

    /** @param  list<string>  $permissions */
    private function adminWith(array $permissions, ?City $city = null): User
    {
        $role = Role::query()->create(['name' => 'r'.uniqid(), 'guard_name' => 'web', 'label_ar' => 'دور', 'label_en' => 'Role']);
        $role->syncPermissions(Permission::query()->whereIn('name', $permissions)->pluck('name')->all());

        $admin = User::query()->create(['name' => 'مشرف', 'phone' => '010'.random_int(10000000, 99999999), 'type' => 'admin', 'is_active' => true]);
        $admin->assignRole($role->name);
        $admin->adminScopes()->create($city === null
            ? ['scope_type' => AdminScopeType::Global]
            : ['scope_type' => AdminScopeType::City, 'city_id' => $city->id]);

        return $admin;
    }
}
