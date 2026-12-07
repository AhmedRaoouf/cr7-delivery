<?php

namespace Tests\Feature\Doc111;

use App\Actions\Customer\CreateOrderAction;
use App\Enums\OrderStatus;
use App\Models\Notification;
use App\Models\OrderGroup;
use App\Models\PromoCode;
use App\Models\Referral;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\UserAddress;
use App\Support\FirstOrderPerk;
use App\Support\Referrals;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsListFixtures;
use Tests\TestCase;

/**
 * doc 111 D-182 — «مشاركة الكود من العميل لحد من اصحابه وياخد خصم».
 *
 * Defaults: 25 off the friend's first order (food ≥ 100), 25 to the inviter as a personal
 * one-use code valid 30 days, once the friend's basket is delivered.
 */
class InviteAFriendTest extends TestCase
{
    use BuildsListFixtures;
    use RefreshDatabase;

    private User $inviter;

    private User $friend;

    private Restaurant $place;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpListWorld();
        Settings::set(FirstOrderPerk::SETTING, 0, 'delivery');
        $this->withHeader('Accept-Language', 'ar');

        $this->inviter = $this->makeCustomer();
        $this->inviter->forceFill(['name' => 'محمود'])->save();
        $this->friend = $this->makeCustomer();
        $this->friend->forceFill(['name' => 'كريم'])->save();
        $this->place = $this->makeRestaurant('بيتزا البحر');
    }

    private function addressOf(User $user): UserAddress
    {
        return $user->addresses()->first() ?? $this->makeAddress($user);
    }

    private function fill(User $user, float $price): void
    {
        $user->cart()->firstOrCreate([])->items()->create([
            'restaurant_id' => $this->place->id,
            'product_id' => $this->makeProduct($this->place, 'بيتزا', $price)->id,
            'quantity' => 1,
        ]);
    }

    private function validate(User $user, string $code): \Illuminate\Testing\TestResponse
    {
        return $this->actingAsCustomer($user)->postJson('/api/v1/promo/validate', ['code' => $code, 'address_id' => $this->addressOf($user)->id]);
    }

    private function order(User $user, ?string $code, string $key): OrderGroup
    {
        return app(CreateOrderAction::class)->execute($user, array_filter([
            'address_id' => $this->addressOf($user)->id,
            'payment_method' => 'cash',
            'promo_code' => $code,
        ]), $key);
    }

    private function deliver(OrderGroup $group): void
    {
        foreach ($group->orders()->get() as $order) {
            $order->update(['status' => OrderStatus::Delivered, 'delivered_at' => now()]);
        }
    }

    public function test_every_customer_has_one_readable_code_and_the_share_text_carries_it(): void
    {
        $body = $this->actingAsCustomer($this->inviter)->getJson('/api/v1/me/referral')->assertOk()->json('data');

        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6,8}$/', $body['code']);
        $this->assertSame($body['code'], $this->inviter->fresh()->referral_code);
        $this->assertSame($body['code'], $this->actingAsCustomer($this->inviter)->getJson('/api/v1/me/referral')->json('data.code'));
        $this->assertTrue($body['enabled']);
        $this->assertEquals(25, $body['friend_discount']);
        $this->assertEquals(25, $body['referrer_reward']);
        $this->assertEquals(100, $body['min_order_value']);
        $this->assertSame(0, $body['invited_count']);
        $this->assertSame([], $body['rewards']);
        $this->assertStringContainsString("كودي {$body['code']} وخد خصم 25 ج.م على أول أوردر", $body['share_text']);
        $this->assertStringContainsString("\n".rtrim(url('/'), '/'), $body['share_text']);
    }

    public function test_a_friend_validates_the_code_and_reads_it_as_a_fixed_discount(): void
    {
        $code = Referrals::codeFor($this->inviter);
        $this->fill($this->friend, 150);

        $this->validate($this->friend, strtolower($code))->assertOk()
            ->assertJsonPath('data.code', $code)
            ->assertJsonPath('data.type', 'fixed')
            ->assertJsonPath('data.value', 25)
            ->assertJsonPath('data.discount', 25)
            ->assertJsonPath('data.kind', 'referral');
    }

    public function test_the_refusals_use_the_promo_error_shape(): void
    {
        $code = Referrals::codeFor($this->inviter);

        // Own code.
        $this->fill($this->inviter, 150);
        $this->validate($this->inviter, $code)->assertStatus(422)->assertJsonPath('error', 'referral_own_code');

        // Below the floor.
        $this->fill($this->friend, 60);
        $this->validate($this->friend, $code)->assertStatus(422)->assertJsonPath('error', 'promo_min_order');

        // Switched off.
        $this->fill($this->friend, 60);
        Settings::set('referral.enabled', false, 'referral');
        $this->validate($this->friend, $code)->assertStatus(422)->assertJsonPath('error', 'referral_disabled');
        Settings::set('referral.enabled', true, 'referral');

        // Not a first order.
        $first = $this->order($this->friend, null, 'f-1');
        $this->deliver($first);
        $this->fill($this->friend, 150);
        $this->validate($this->friend, $code)->assertStatus(422)
            ->assertJsonPath('error', 'referral_not_first_order')
            ->assertJsonPath('message', 'كود الدعوة لأول طلب فقط');

        // Nobody's code is still «كود الخصم غير صحيح».
        $this->validate($this->friend, 'ZZZZZZ')->assertStatus(422)->assertJsonPath('error', 'promo_invalid');
    }

    public function test_the_order_carries_the_platforms_discount_and_the_referral_is_tracked(): void
    {
        $code = Referrals::codeFor($this->inviter);
        $this->fill($this->friend, 150);

        $quote = $this->actingAsCustomer($this->friend)->postJson('/api/v1/checkout/quote', [
            'address_id' => $this->addressOf($this->friend)->id, 'payment_method' => 'cash', 'promo_code' => $code,
        ])->assertOk();
        $quote->assertJsonPath('data.discount_amount', 25)
            ->assertJsonPath('data.discount_reason', 'referral')
            ->assertJsonPath('data.promo.valid', true)
            ->assertJsonPath('data.promo.kind', 'referral');

        $group = $this->order($this->friend, $code, 'f-1');

        $this->assertEquals(25, (float) $group->discount_amount);
        $this->assertNull($group->promo_code_id);
        $order = $group->orders()->first();
        $this->assertEquals(25, (float) $order->discount_share);
        $this->assertEquals(0, (float) $order->place_discount, 'the place never pays for an invite');
        $this->assertSame($this->inviter->id, $this->friend->fresh()->referred_by_user_id);

        $referral = Referral::query()->where('referred_id', $this->friend->id)->firstOrFail();
        $this->assertSame(Referral::PENDING, $referral->status);
        $this->assertSame($group->id, $referral->order_group_id);

        // A second basket on the same code is no longer a first order — and is refused, not
        // placed at full price without a word.
        $this->fill($this->friend, 150);
        $this->actingAsCustomer($this->friend)->postJson('/api/v1/orders', [
            'address_id' => $this->addressOf($this->friend)->id, 'payment_method' => 'cash', 'promo_code' => $code,
        ], ['Idempotency-Key' => 'f-2'])
            ->assertStatus(422)
            ->assertJsonPath('error', 'referral_not_first_order')
            ->assertJsonPath('message', 'كود الدعوة لأول طلب فقط');
        $this->assertSame(1, OrderGroup::query()->where('user_id', $this->friend->id)->count());
        $this->assertSame(1, Referral::query()->count());
    }

    public function test_delivery_rewards_the_inviter_once_with_a_code_only_they_can_use(): void
    {
        $code = Referrals::codeFor($this->inviter);
        $this->fill($this->friend, 150);
        $group = $this->order($this->friend, $code, 'f-1');

        $this->deliver($group);
        Referrals::settle($group->orders()->first()); // a second pass changes nothing

        $referral = Referral::query()->firstOrFail();
        $this->assertSame(Referral::REWARDED, $referral->status);
        $this->assertSame(1, PromoCode::query()->where('owner_user_id', $this->inviter->id)->count());

        $reward = PromoCode::query()->findOrFail($referral->reward_promo_code_id);
        $this->assertSame($this->inviter->id, $reward->owner_user_id);
        $this->assertEquals(25, (float) $reward->value);
        $this->assertSame(1, $reward->usage_limit_total);
        $this->assertSame('platform', $reward->cost_bearer->value);
        $this->assertTrue($reward->ends_at->between(now()->addDays(29), now()->addDays(31)));
        // Generic — the friend's name is not written on the inviter's code.
        $this->assertSame('مكافأة دعوة صديق', $reward->title_ar);
        $this->assertSame('Invite reward', $reward->title_en);
        $this->assertStringNotContainsString('كريم', $reward->title_ar);

        $note = Notification::query()->where('user_id', $this->inviter->id)->where('type', 'referral.rewarded')->firstOrFail();
        $this->assertSame("خد كود خصم 25 ج.م: {$reward->code}", strip_tags(preg_replace('/[\x{2066}-\x{2069}\x{202A}-\x{202E}]/u', '', $note->payload['body_ar'])));

        // Someone else cannot use it…
        $stranger = $this->makeCustomer();
        $this->fill($stranger, 150);
        $this->validate($stranger, $reward->code)->assertStatus(422)->assertJsonPath('error', 'promo_invalid');

        // …the inviter can.
        $this->fill($this->inviter, 150);
        $this->validate($this->inviter, $reward->code)->assertOk()->assertJsonPath('data.discount', 25);

        $summary = $this->actingAsCustomer($this->inviter)->getJson('/api/v1/me/referral')->assertOk();
        $summary->assertJsonPath('data.invited_count', 1)
            ->assertJsonPath('data.rewarded_count', 1)
            ->assertJsonPath('data.rewards.0.code', $reward->code)
            ->assertJsonPath('data.rewards.0.amount', 25)
            ->assertJsonPath('data.rewards.0.used', false);
    }

    public function test_a_cancelled_basket_voids_the_referral_and_frees_the_friend(): void
    {
        $code = Referrals::codeFor($this->inviter);
        $this->fill($this->friend, 150);
        $group = $this->order($this->friend, $code, 'f-1');

        $this->actingAsCustomer($this->friend)
            ->postJson("/api/v1/orders/{$group->id}/cancel", ['reason_code' => 'changed_mind'])
            ->assertOk();

        $this->assertSame(Referral::VOID, Referral::query()->firstOrFail()->status);
        $this->assertNull($this->friend->fresh()->referred_by_user_id);
        $this->assertSame(0, PromoCode::query()->whereNotNull('owner_user_id')->count());

        // The friend may use a code again on the next basket.
        $this->fill($this->friend, 150);
        $again = $this->order($this->friend->fresh(), $code, 'f-2');
        $this->assertEquals(25, (float) $again->discount_amount);
        $this->assertSame(Referral::PENDING, Referral::query()->firstOrFail()->status);
        $this->assertSame(0, $this->actingAsCustomer($this->inviter)->getJson('/api/v1/me/referral')->json('data.rewarded_count'));
    }

    public function test_two_sub_orders_delivered_in_one_write_still_reward_the_inviter(): void
    {
        $code = Referrals::codeFor($this->inviter);
        $other = $this->makeRestaurant('كشري التحرير');
        $this->fill($this->friend, 80);
        $this->friend->cart()->firstOrCreate([])->items()->create([
            'restaurant_id' => $other->id,
            'product_id' => $this->makeProduct($other, 'كشري', 70)->id,
            'quantity' => 1,
        ]);
        $group = $this->order($this->friend, $code, 'f-1');
        [$first, $second] = $group->orders()->orderBy('id')->get()->all();

        // Both sub-orders land in one transaction; the second write is one the observer
        // never sees. Settled inside the write, the first one's check read its sibling as
        // still on the way and the referral stayed pending for good.
        \Illuminate\Support\Facades\DB::transaction(function () use ($first, $second) {
            $first->update(['status' => OrderStatus::Delivered, 'delivered_at' => now()]);
            $this->assertSame(Referral::PENDING, Referral::query()->firstOrFail()->status, 'nothing is settled before the commit');
            \App\Models\Order::query()->whereKey($second->id)->update(['status' => OrderStatus::Delivered->value, 'delivered_at' => now()]);
        });

        $referral = Referral::query()->firstOrFail();
        $this->assertSame(Referral::REWARDED, $referral->status);
        $this->assertSame(1, PromoCode::query()->where('owner_user_id', $this->inviter->id)->count());
    }

    public function test_a_rewarded_basket_cancelled_after_all_takes_back_an_unused_reward_once(): void
    {
        $code = Referrals::codeFor($this->inviter);
        $this->fill($this->friend, 150);
        $group = $this->order($this->friend, $code, 'f-1');
        $this->deliver($group);
        $reward = PromoCode::query()->findOrFail(Referral::query()->firstOrFail()->reward_promo_code_id);

        $admin = $this->globalAdmin();
        $order = $group->orders()->first();
        app(\App\Actions\Admin\ForceStatusAction::class)->execute($admin, $order, OrderStatus::Cancelled, 'العميل رجّع الأوردر');

        $referral = Referral::query()->firstOrFail();
        $this->assertSame(Referral::VOID, $referral->status);
        $this->assertNotNull($referral->voided_at);
        $this->assertFalse((bool) $reward->fresh()->is_active);
        $this->assertNull($this->friend->fresh()->referred_by_user_id);

        // The inviter can no longer use it, and it is no longer listed.
        $this->fill($this->inviter, 150);
        $this->validate($this->inviter, $reward->code)->assertStatus(422);
        $this->actingAsCustomer($this->inviter)->getJson('/api/v1/me/referral')->assertOk()
            ->assertJsonPath('data.rewarded_count', 0)
            ->assertJsonCount(0, 'data.rewards');

        // Re-delivered later: still void, never a second reward.
        app(\App\Actions\Admin\ForceStatusAction::class)->execute($admin, $order->fresh(), OrderStatus::Delivered, 'تم التسليم فعلًا');
        $this->assertSame(Referral::VOID, Referral::query()->firstOrFail()->status);
        $this->assertSame(1, PromoCode::query()->where('owner_user_id', $this->inviter->id)->count());
        $this->assertFalse((bool) $reward->fresh()->is_active);
    }

    public function test_a_spent_reward_stays_spent_when_the_basket_is_cancelled_after_all(): void
    {
        $code = Referrals::codeFor($this->inviter);
        $this->fill($this->friend, 150);
        $group = $this->order($this->friend, $code, 'f-1');
        $this->deliver($group);
        $reward = PromoCode::query()->findOrFail(Referral::query()->firstOrFail()->reward_promo_code_id);

        // The inviter spends it.
        $this->fill($this->inviter, 150);
        $spent = $this->order($this->inviter, $reward->code, 'i-1');
        $this->assertEquals(25, (float) $spent->discount_amount);

        app(\App\Actions\Admin\ForceStatusAction::class)->execute($this->globalAdmin(), $group->orders()->first(), OrderStatus::Cancelled, 'إلغاء متأخر');

        $this->assertSame(Referral::REWARDED, Referral::query()->firstOrFail()->status);
        $this->assertTrue((bool) $reward->fresh()->is_active);
        $this->assertSame($this->inviter->id, $this->friend->fresh()->referred_by_user_id);
    }

    public function test_the_office_lists_referrals_behind_promos_view(): void
    {
        $code = Referrals::codeFor($this->inviter);
        $this->fill($this->friend, 150);
        $group = $this->order($this->friend, $code, 'f-1');
        $this->deliver($group);

        $admin = $this->globalAdmin();
        $row = $this->actingAsAdmin($admin)->getJson('/api/v1/admin/referrals')->assertOk()->json('data.0');

        $this->assertSame($code, $row['code']);
        $this->assertSame('rewarded', $row['status']);
        $this->assertSame('محمود', $row['referrer']['name']);
        $this->assertSame('كريم', $row['referred']['name']);
        $this->assertSame($group->id, $row['order_group']['id']);
        $this->assertNotNull($row['reward']['code']);

        $this->actingAsAdmin($admin)->getJson('/api/v1/admin/referrals?status=void')->assertOk()->assertJsonCount(0, 'data');

        // An admin without promos.view is refused.
        $clerk = User::query()->create(['name' => 'موظف', 'phone' => '01000000055', 'type' => 'admin', 'is_active' => true]);
        $clerk->adminScopes()->create(['scope_type' => \App\Enums\AdminScopeType::Global]);
        $this->actingAsAdmin($clerk)->getJson('/api/v1/admin/referrals')->assertForbidden();
    }

    public function test_the_panel_carries_the_referral_group_with_its_defaults(): void
    {
        $admin = $this->globalAdmin();
        $group = collect($this->actingAsAdmin($admin)->getJson('/api/v1/admin/settings/schema')->assertOk()->json('data'))->firstWhere('key', 'referral');

        $this->assertNotNull($group);
        $values = collect($group['fields'])->pluck('value', 'key')->all();
        $this->assertEquals([
            'referral.enabled' => true,
            'referral.friend_discount' => 25,
            'referral.min_order_value' => 100,
            'referral.referrer_reward' => 25,
            'referral.reward_valid_days' => 30,
        ], $values);
    }
}
