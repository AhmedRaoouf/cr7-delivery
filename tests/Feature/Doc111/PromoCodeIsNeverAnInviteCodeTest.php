<?php

namespace Tests\Feature\Doc111;

use App\Models\PromoCode;
use App\Models\User;
use App\Rules\NotAReferralCode;
use App\Support\Promo\PromoCodeNamer;
use App\Support\Referrals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsListFixtures;
use Tests\TestCase;

/**
 * doc 111 D-182 — a promo code and an invite code share the checkout field, and a promo
 * code wins. The office may not create (or rename to) a code that is a customer's invite
 * code, and an invite code is never allocated over an existing promo code.
 */
class PromoCodeIsNeverAnInviteCodeTest extends TestCase
{
    use BuildsListFixtures;
    use RefreshDatabase;

    private User $inviter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpListWorld();
        $this->inviter = $this->makeCustomer();
        $this->inviter->forceFill(['referral_code' => 'KRM7QX'])->save();
    }

    public function test_the_office_cannot_create_a_promo_code_equal_to_an_invite_code_in_any_case(): void
    {
        $admin = $this->actingAsAdmin($this->globalAdmin());

        foreach (['KRM7QX', 'krm7qx', ' Krm7Qx '] as $typed) {
            $admin->postJson('/api/v1/admin/promo-codes', ['code' => $typed, 'type' => 'fixed', 'value' => 20])
                ->assertStatus(422)
                ->assertJsonPath('errors.code.0', NotAReferralCode::MESSAGE);
        }

        $this->assertSame(0, PromoCode::query()->count());

        $admin->postJson('/api/v1/admin/promo-codes', ['code' => 'EID20', 'type' => 'fixed', 'value' => 20])->assertCreated();
    }

    public function test_the_office_cannot_rename_a_promo_code_to_an_invite_code_but_may_keep_its_own(): void
    {
        $admin = $this->actingAsAdmin($this->globalAdmin());
        $id = $admin->postJson('/api/v1/admin/promo-codes', ['code' => 'EID20', 'type' => 'fixed', 'value' => 20])
            ->assertCreated()->json('data.id');

        $admin->patchJson("/api/v1/admin/promo-codes/{$id}", ['code' => 'krm7qx'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', NotAReferralCode::MESSAGE);
        $this->assertSame('EID20', PromoCode::query()->find($id)->code);

        // A code that already sits on a customer (made before this rule) may still be edited.
        PromoCode::query()->whereKey($id)->update(['code' => 'OLD1']);
        User::query()->whereKey($this->inviter->id)->update(['referral_code' => 'OLD1']);
        $admin->patchJson("/api/v1/admin/promo-codes/{$id}", ['code' => 'OLD1', 'value' => 30])->assertOk();
    }

    public function test_a_suggested_code_steps_over_an_invite_code(): void
    {
        User::query()->whereKey($this->inviter->id)->update(['referral_code' => 'CR20']);

        $this->assertSame('CR202', PromoCodeNamer::suggest([], 'fixed', 20)['code']);
    }

    public function test_an_invite_code_is_never_allocated_over_an_existing_promo_code(): void
    {
        $method = new \ReflectionMethod(Referrals::class, 'codeIsTaken');

        PromoCode::query()->create(['code' => 'ABC234', 'title_ar' => 'x', 'title_en' => 'x', 'type' => 'fixed', 'value' => 5, 'min_order_value' => 0, 'is_active' => true]);
        $deleted = PromoCode::query()->create(['code' => 'DEF567', 'title_ar' => 'x', 'title_en' => 'x', 'type' => 'fixed', 'value' => 5, 'min_order_value' => 0, 'is_active' => false]);
        $deleted->delete();

        $this->assertTrue($method->invoke(null, 'ABC234'));
        $this->assertTrue($method->invoke(null, 'DEF567'), 'a deleted promo code is still taken');
        $this->assertTrue($method->invoke(null, 'KRM7QX'));
        $this->assertFalse($method->invoke(null, 'ZZZ999'));
    }
}
