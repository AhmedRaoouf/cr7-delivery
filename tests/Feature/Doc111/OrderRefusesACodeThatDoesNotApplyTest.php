<?php

namespace Tests\Feature\Doc111;

use App\Models\OrderGroup;
use App\Models\PromoCode;
use App\Models\Restaurant;
use App\Models\ScheduledOrder;
use App\Models\User;
use App\Models\UserAddress;
use App\Support\FirstOrderPerk;
use App\Support\Referrals;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsListFixtures;
use Tests\TestCase;

/**
 * doc 111 — a code typed at checkout that the quote marks invalid. `POST /orders` dropped it
 * without a word and placed the basket at full price — an ordinary promo code and an invite
 * code alike — and an existing promo code that did not apply was still stamped on the basket
 * and counted as used. Both are now refused with the code and sentence `/promo/validate`
 * gives, so the app shows why.
 */
class OrderRefusesACodeThatDoesNotApplyTest extends TestCase
{
    use BuildsListFixtures;
    use RefreshDatabase;

    private User $customer;

    private Restaurant $place;

    private UserAddress $address;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpListWorld();
        Settings::set(FirstOrderPerk::SETTING, 0, 'delivery');
        $this->withHeader('Accept-Language', 'ar');

        $this->customer = $this->makeCustomer();
        $this->place = $this->makeRestaurant('بيتزا البحر');
        $this->address = $this->makeAddress($this->customer);
        $this->customer->cart()->firstOrCreate([])->items()->create([
            'restaurant_id' => $this->place->id,
            'product_id' => $this->makeProduct($this->place, 'بيتزا', 150)->id,
            'quantity' => 1,
        ]);
    }

    private function place(?string $code, string $key = 'k1'): TestResponse
    {
        return $this->actingAsCustomer($this->customer)->postJson('/api/v1/orders', array_filter([
            'address_id' => $this->address->id,
            'payment_method' => 'cash',
            'promo_code' => $code,
        ]), ['Idempotency-Key' => $key]);
    }

    private function promo(array $attributes): PromoCode
    {
        return PromoCode::query()->create($attributes + [
            'title_ar' => 'خصم', 'title_en' => 'Off', 'type' => 'fixed', 'value' => 20,
            'min_order_value' => 0, 'is_active' => true,
        ]);
    }

    public function test_a_code_nobody_has_is_refused(): void
    {
        $this->place('NOSUCHCODE')
            ->assertStatus(422)
            ->assertJsonPath('error', 'promo_invalid')
            ->assertJsonPath('message', 'كود الخصم غير صحيح');

        $this->assertSame(0, OrderGroup::query()->count());
    }

    public function test_an_expired_promo_code_is_refused_and_never_counted_as_used(): void
    {
        $expired = $this->promo(['code' => 'OLD20', 'ends_at' => now()->subDay()]);

        $this->place('OLD20')
            ->assertStatus(422)
            ->assertJsonPath('error', 'promo_expired')
            ->assertJsonPath('message', 'انتهت صلاحية كود الخصم');

        $this->assertSame(0, OrderGroup::query()->count());
        $this->assertSame(0, (int) $expired->fresh()->used_count);
        $this->assertSame(0, $expired->usages()->count());
    }

    public function test_a_promo_below_its_minimum_is_refused(): void
    {
        $this->promo(['code' => 'BIG20', 'min_order_value' => 500]);

        $this->place('BIG20')->assertStatus(422)->assertJsonPath('error', 'below_min_order');
    }

    public function test_an_invite_code_that_does_not_apply_is_refused_the_same_way(): void
    {
        $inviter = $this->makeCustomer();
        $code = Referrals::codeFor($inviter);

        Settings::set('referral.enabled', false, 'referral');
        $this->place($code)
            ->assertStatus(422)
            ->assertJsonPath('error', 'referral_disabled')
            ->assertJsonPath('message', 'أكواد الدعوة غير متاحة حاليًا');

        Settings::set('referral.enabled', true, 'referral');
        Settings::set('referral.min_order_value', 500, 'referral');
        $this->place($code)->assertStatus(422)->assertJsonPath('error', 'promo_min_order');

        $this->assertSame(0, OrderGroup::query()->count());
    }

    public function test_a_valid_code_and_no_code_still_place_the_order(): void
    {
        $this->promo(['code' => 'OK20']);

        $this->place('OK20', 'k1')->assertCreated();
        $this->assertEquals(20, (float) OrderGroup::query()->latest('id')->first()->discount_amount);

        $this->customer->cart()->firstOrCreate([])->items()->create([
            'restaurant_id' => $this->place->id,
            'product_id' => $this->makeProduct($this->place, 'بيتزا', 150)->id,
            'quantity' => 1,
        ]);
        $this->place(null, 'k2')->assertCreated();
    }

    public function test_a_scheduled_order_with_a_code_that_does_not_apply_is_refused(): void
    {
        $this->actingAsCustomer($this->customer)->postJson('/api/v1/scheduled-orders', [
            'address_id' => $this->address->id,
            'payment_method' => 'cash',
            'promo_code' => 'NOSUCHCODE',
            'scheduled_for' => now()->addHours(3)->toIso8601String(),
        ])->assertStatus(422)->assertJsonPath('error', 'promo_invalid');

        $this->assertSame(0, ScheduledOrder::query()->count());
    }
}
