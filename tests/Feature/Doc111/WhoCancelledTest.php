<?php

namespace Tests\Feature\Doc111;

use App\Actions\Admin\AdminCancelOrderAction;
use App\Actions\Admin\ForceStatusAction;
use App\Actions\Customer\CreateOrderAction;
use App\Actions\Restaurant\RejectOrderAction;
use App\Enums\OrderStatus;
use App\Enums\OrderStatusActorType;
use App\Models\Order;
use App\Models\OrderGroup;
use App\Models\Restaurant;
use App\Models\User;
use App\Support\CancelReasons;
use App\Support\FirstOrderPerk;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsListFixtures;
use Tests\TestCase;

/**
 * doc 111 D-183 — «ظهور سبب الغاء الاوردر ومين اللي لغي للعميل وللإدارة».
 *
 * The data was written all along (`orders.cancelled_by`, `cancellation_reason_code`, the
 * history's actor); it never reached the customer, and the office had a code, no name.
 */
class WhoCancelledTest extends TestCase
{
    use BuildsListFixtures;
    use RefreshDatabase;

    private User $customer;

    private Restaurant $place;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpListWorld();
        Settings::set(FirstOrderPerk::SETTING, 0, 'delivery');

        $this->customer = $this->makeCustomer();
        $this->place = $this->makeRestaurant('كشري التحرير');
        // A test request otherwise carries Symfony's default `en-us`.
        $this->withHeader('Accept-Language', 'ar');
    }

    private function basket(string $key = 'k1'): OrderGroup
    {
        $address = $this->customer->addresses()->first() ?? $this->makeAddress($this->customer);
        $this->customer->cart()->firstOrCreate([])->items()->create([
            'restaurant_id' => $this->place->id,
            'product_id' => $this->makeProduct($this->place, 'كشري', 60)->id,
            'quantity' => 1,
        ]);

        return app(CreateOrderAction::class)->execute($this->customer, ['address_id' => $address->id, 'payment_method' => 'cash'], $key);
    }

    public function test_the_customer_who_cancelled_reads_you_and_their_own_reason(): void
    {
        $group = $this->basket();

        $this->actingAsCustomer($this->customer)
            ->postJson("/api/v1/orders/{$group->id}/cancel", ['reason_code' => 'changed_mind', 'note' => 'طلبت من مكان تاني'])
            ->assertOk();

        $detail = $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}")->assertOk();

        foreach (['data', 'data.sub_orders.0'] as $at) {
            $detail->assertJsonPath("{$at}.cancelled_by", 'customer')
                ->assertJsonPath("{$at}.cancelled_by_label", 'أنت')
                ->assertJsonPath("{$at}.cancellation_reason_code", 'changed_mind')
                ->assertJsonPath("{$at}.cancellation_reason", 'تغيير الرأي')
                ->assertJsonPath("{$at}.cancellation_note", 'طلبت من مكان تاني');
            $this->assertNotNull($detail->json("{$at}.cancelled_at"));
        }

        $this->actingAsCustomer($this->customer)->getJson('/api/v1/orders')->assertOk()
            ->assertJsonPath('data.0.cancelled_by_label', 'أنت')
            ->assertJsonPath('data.0.cancellation_reason', 'تغيير الرأي');

        $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}/tracking")->assertOk()
            ->assertJsonPath('data.cancelled_by', 'customer')
            ->assertJsonPath('data.sub_orders.0.cancellation_reason', 'تغيير الرأي');
    }

    public function test_an_admin_cancellation_reads_customer_service_to_the_customer_and_the_name_to_the_office(): void
    {
        $group = $this->basket();
        $order = $group->orders()->first();
        $admin = $this->globalAdmin('سارة المشرفة', '01000000071');

        app(AdminCancelOrderAction::class)->execute($admin, $order, 'duplicate_order', 'العميل طلبه مرتين', false);

        $customerView = $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}")->assertOk()
            ->assertJsonPath('data.cancelled_by', 'admin')
            ->assertJsonPath('data.cancelled_by_label', 'خدمة العملاء')
            // An office code is the office's: the customer reads the neutral sentence.
            ->assertJsonPath('data.sub_orders.0.cancellation_reason_code', null)
            ->assertJsonPath('data.sub_orders.0.cancellation_reason', 'ألغته خدمة العملاء')
            ->assertJsonPath('data.sub_orders.0.cancellation_note', 'العميل طلبه مرتين');

        // The office's identity never reaches the customer.
        $this->assertStringNotContainsString('سارة المشرفة', $customerView->getContent());
        $this->assertArrayNotHasKey('cancelled_by_name', $customerView->json('data.sub_orders.0'));

        $this->actingAsAdmin($admin)->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.cancelled_by', 'admin')
            ->assertJsonPath('data.cancelled_by_name', 'سارة المشرفة')
            ->assertJsonPath('data.cancellation_reason_code', 'duplicate_order')
            ->assertJsonPath('data.cancellation_reason', 'طلب مكرر')
            ->assertJsonPath('data.cancellation_note', 'العميل طلبه مرتين')
            ->assertJsonMissingPath('data.cancelled_history');

        $row = collect($this->actingAsAdmin($admin)->getJson('/api/v1/admin/orders')->assertOk()->json('data'))
            ->firstWhere('id', $order->id);
        $this->assertSame('سارة المشرفة', $row['cancelled_by_name']);
        $this->assertSame('طلب مكرر', $row['cancellation_reason']);
    }

    public function test_a_place_rejection_names_the_place_to_the_office_and_the_place_sees_it_too(): void
    {
        $group = $this->basket();
        $order = $group->orders()->first();

        app(RejectOrderAction::class)->execute($this->place->owner, $order, 'item_unavailable', null);

        $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}")->assertOk()
            ->assertJsonPath('data.sub_orders.0.cancelled_by_label', 'المطعم')
            ->assertJsonPath('data.sub_orders.0.cancellation_reason', 'أحد الأصناف غير متاح')
            ->assertJsonPath('data.sub_orders.0.cancellation_note', null);

        $this->actingAsAdmin($this->globalAdmin())->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.cancelled_by_name', 'كشري التحرير');

        $this->actingAsPlace($this->place)->getJson("/api/v1/restaurant/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.cancelled_by', 'restaurant')
            ->assertJsonPath('data.cancelled_by_label', 'المكان')
            ->assertJsonPath('data.cancellation_reason', 'أحد الأصناف غير متاح');
    }

    public function test_the_clock_is_the_system_and_an_unknown_code_reads_as_unspecified(): void
    {
        $group = $this->basket();
        $order = $group->orders()->first();
        $this->cancelAs($order, 'system', 'payment_not_received');

        $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}")->assertOk()
            ->assertJsonPath('data.cancelled_by_label', 'النظام تلقائيًا')
            ->assertJsonPath('data.cancellation_reason_code', 'payment_not_received')
            ->assertJsonPath('data.cancellation_reason', 'لم يصل التحويل في الوقت المحدد');

        $this->actingAsAdmin($this->globalAdmin())->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.cancelled_by_name', 'النظام');

        $other = $this->basket('k2')->orders()->first();
        $this->cancelAs($other, 'system', 'a_code_from_a_newer_client');

        $this->assertSame('سبب غير محدد', CancelReasons::for($other->fresh(), 'customer')['cancellation_reason']);
        $this->assertNull(CancelReasons::for($other->fresh(), 'customer')['cancellation_reason_code']);
        // The office still reads the raw token.
        $this->assertSame('a_code_from_a_newer_client', CancelReasons::for($other->fresh(), 'admin')['cancellation_reason_code']);
        $this->assertSame('سبب غير محدد', CancelReasons::for($other->fresh(), 'admin')['cancellation_reason']);
    }

    public function test_office_only_reasons_never_reach_the_customer_or_the_place(): void
    {
        $admin = $this->globalAdmin();

        foreach (['fraud_suspected', 'duplicate', 'admin_error', 'driver_issue', 'a_code_from_a_newer_client'] as $i => $code) {
            $group = $this->basket("office-{$i}");
            $order = $group->orders()->first();
            $this->cancelAs($order, 'admin', $code);

            $customer = $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}")->assertOk();
            foreach (['data', 'data.sub_orders.0'] as $at) {
                $customer->assertJsonPath("{$at}.cancellation_reason_code", null)
                    ->assertJsonPath("{$at}.cancellation_reason", 'ألغته خدمة العملاء');
            }
            $this->assertStringNotContainsString($code, $customer->getContent());
            $this->assertStringNotContainsString(CancelReasons::TEXT[$code] ?? $code, $customer->getContent());

            $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}/tracking")->assertOk()
                ->assertJsonPath('data.cancellation_reason_code', null)
                ->assertJsonPath('data.sub_orders.0.cancellation_reason_code', null)
                ->assertJsonPath('data.sub_orders.0.cancellation_reason', 'ألغته خدمة العملاء');

            $place = $this->actingAsPlace($this->place)->getJson("/api/v1/restaurant/orders/{$order->id}")->assertOk()
                ->assertJsonPath('data.cancellation_reason_code', null)
                ->assertJsonPath('data.cancellation_reason', 'ألغته خدمة العملاء');
            $this->assertStringNotContainsString($code, $place->getContent());

            $this->actingAsAdmin($admin)->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()
                ->assertJsonPath('data.cancellation_reason_code', $code)
                ->assertJsonPath('data.cancellation_reason', CancelReasons::text($code));
        }

        // A place card in the board list is the same.
        $row = collect($this->actingAsPlace($this->place)->getJson('/api/v1/restaurant/orders')->assertOk()->json('data'))
            ->firstWhere('id', $order->id);
        $this->assertNotNull($row);
        $this->assertNull($row['cancellation_reason_code']);
        $this->assertSame('ألغته خدمة العملاء', $row['cancellation_reason']);
    }

    public function test_a_legacy_row_without_cancelled_by_takes_the_actor_from_its_history(): void
    {
        $group = $this->basket();
        $order = $group->orders()->first();
        $this->cancelAs($order, 'restaurant', 'item_unavailable');
        $order->forceFill(['cancelled_by' => null])->saveQuietly();

        $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}")->assertOk()
            ->assertJsonPath('data.sub_orders.0.cancelled_by', 'restaurant')
            ->assertJsonPath('data.sub_orders.0.cancelled_by_label', 'المطعم');

        $this->assertSame('restaurant', CancelReasons::for($order->fresh(), 'admin')['cancelled_by']);

        // Nothing known at all: the system.
        $bare = $this->basket('k2')->orders()->first();
        $bare->update(['status' => OrderStatus::Cancelled, 'cancelled_at' => now()]);
        $bare->forceFill(['cancelled_by' => null])->saveQuietly();

        $this->assertSame('system', CancelReasons::for($bare->fresh(), 'customer')['cancelled_by']);
        $this->assertSame('النظام تلقائيًا', CancelReasons::for($bare->fresh(), 'customer')['cancelled_by_label']);
    }

    public function test_an_office_or_place_note_without_a_history_row_stays_internal(): void
    {
        foreach (['admin', 'restaurant'] as $i => $by) {
            $group = $this->basket("note-{$i}");
            $order = $group->orders()->first();
            $order->update([
                'status' => OrderStatus::Cancelled,
                'cancelled_by' => $by,
                'cancellation_reason_code' => 'other',
                'cancellation_note' => 'ملاحظة داخلية',
                'cancelled_at' => now(),
            ]);
            $order->statusHistory()->where('to_status', 'cancelled')->delete();
            $order = $order->fresh();

            $this->assertNull(CancelReasons::for($order, 'customer')['cancellation_note'], $by);
            $this->assertNull(CancelReasons::for($order, 'restaurant')['cancellation_note'], $by);
            $this->assertSame('ملاحظة داخلية', CancelReasons::for($order, 'admin')['cancellation_note'], $by);
        }

        // The customer's own note, written by the customer, still reads back to them.
        $own = $this->basket('note-own')->orders()->first();
        $own->update(['status' => OrderStatus::Cancelled, 'cancelled_by' => 'customer', 'cancellation_reason_code' => 'other', 'cancellation_note' => 'غيرت رأيي', 'cancelled_at' => now()]);
        $this->assertSame('غيرت رأيي', CancelReasons::for($own->fresh(), 'customer')['cancellation_note']);
    }

    public function test_a_forced_status_note_is_the_operators_log_and_never_shown_to_the_customer(): void
    {
        $group = $this->basket();
        $order = $group->orders()->first();
        $admin = $this->globalAdmin();

        app(ForceStatusAction::class)->execute($admin, $order, OrderStatus::Cancelled, 'ملاحظة داخلية للفريق');

        $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}")->assertOk()
            ->assertJsonPath('data.sub_orders.0.cancelled_by', 'admin')
            ->assertJsonPath('data.sub_orders.0.cancellation_note', null);

        // Nor to the place — not even inside the raw history it is sent.
        $place = $this->actingAsPlace($this->place)->getJson("/api/v1/restaurant/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.cancellation_note', null);
        $this->assertStringNotContainsString('ملاحظة داخلية للفريق', $place->getContent());

        $this->actingAsAdmin($admin)->getJson("/api/v1/admin/orders/{$order->id}")->assertOk()
            ->assertJsonPath('data.cancellation_note', 'ملاحظة داخلية للفريق');
    }

    public function test_a_live_order_carries_every_key_as_null(): void
    {
        $group = $this->basket();

        $this->actingAsCustomer($this->customer)->getJson("/api/v1/orders/{$group->id}")->assertOk()
            ->assertJsonPath('data.cancelled_by', null)
            ->assertJsonPath('data.sub_orders.0.cancelled_by_label', null)
            ->assertJsonPath('data.sub_orders.0.cancellation_reason', null);
    }

    public function test_config_publishes_each_pickers_reasons_from_the_catalogue(): void
    {
        $reasons = $this->getJson('/api/v1/config')->assertOk()->json('data.cancel_reasons');

        $this->assertSame(['customer', 'restaurant', 'admin'], array_keys($reasons));
        $this->assertSame(['code' => 'changed_mind', 'label' => 'تغيير الرأي'], $reasons['customer'][0]);
        $this->assertSame(['changed_mind', 'taking_too_long', 'wrong_order', 'other'], array_column($reasons['customer'], 'code'));
        $this->assertSame(['closed', 'too_busy', 'item_unavailable', 'out_of_stock', 'other'], array_column($reasons['restaurant'], 'code'));
        $this->assertContains('fraud_suspected', array_column($reasons['admin'], 'code'));

        foreach (CancelReasons::BY_ACTOR as $codes) {
            foreach ($codes as $code) {
                $this->assertTrue(CancelReasons::knows($code), $code);
            }
        }
    }

    private function cancelAs(Order $order, string $by, string $code): void
    {
        $from = $order->status;
        $order->update([
            'status' => OrderStatus::Cancelled,
            'cancelled_by' => $by,
            'cancellation_reason_code' => $code,
            'cancelled_at' => now(),
        ]);
        $order->statusHistory()->create([
            'from_status' => $from->value,
            'to_status' => OrderStatus::Cancelled->value,
            'actor_type' => OrderStatusActorType::from($by),
            'reason_code' => $code,
        ]);
        $order->orderGroup->update(['rollup_status' => 'cancelled']);
    }
}
