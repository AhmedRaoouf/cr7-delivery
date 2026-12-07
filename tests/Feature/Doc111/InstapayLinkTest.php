<?php

namespace Tests\Feature\Doc111;

use App\Actions\Customer\CreateOrderAction;
use App\Models\User;
use App\Support\Settings;
use App\Support\SettingsCatalog;
use Database\Seeders\PermissionsSeeder;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** doc 111 D-181 — «افتح إنستاباي» opens the receiving account's payment link. */
class InstapayLinkTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://ipn.eg/S/cr7delivery/instapay/AbC123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLocation();
        $this->seed([PermissionsSeeder::class, RolesSeeder::class, SettingsSeeder::class]);
        Settings::set('payment.instapay_handle', 'cr7delivery@instapay', 'payment');
    }

    private function asAdmin(): static
    {
        $admin = User::factory()->create(['type' => 'admin']);
        $admin->assignRole('super_admin');
        $admin->adminScopes()->create(['scope_type' => \App\Enums\AdminScopeType::Global]);
        Sanctum::actingAs($admin);

        return $this->withHeaders(['X-App' => 'admin']);
    }

    public function test_config_publishes_null_until_the_link_is_set_then_the_link(): void
    {
        $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('data.payment.instapay_link', null);

        $this->asAdmin()->patchJson('/api/v1/admin/settings', ['settings' => ['payment.instapay_link' => self::LINK]])->assertOk();

        $this->getJson('/api/v1/config')->assertOk()
            ->assertJsonPath('data.payment.instapay_link', self::LINK)
            ->assertJsonPath('data.payment.instapay_handle', 'cr7delivery@instapay');
    }

    public function test_only_an_https_link_is_saved(): void
    {
        foreach (['http://ipn.eg/S/x', 'ipn.eg/S/x', 'javascript:alert(1)', 'https://'] as $bad) {
            $response = $this->asAdmin()->patchJson('/api/v1/admin/settings', ['settings' => ['payment.instapay_link' => $bad]])
                ->assertStatus(422);

            $this->assertSame('أدخل رابطًا يبدأ بـ https://', $response->json('errors')['payment.instapay_link'][0], $bad);
        }

        $this->assertNull(SettingsCatalog::get('payment.instapay_link'));

        // …and it can be cleared again.
        $this->asAdmin()->patchJson('/api/v1/admin/settings', ['settings' => ['payment.instapay_link' => self::LINK]])->assertOk();
        $this->asAdmin()->patchJson('/api/v1/admin/settings', ['settings' => ['payment.instapay_link' => '']])->assertOk();
        $this->assertNull(SettingsCatalog::get('payment.instapay_link'));
    }

    public function test_the_payment_screen_carries_the_link(): void
    {
        Settings::set('payment.instapay_link', self::LINK, 'payment');
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $place = $this->makeRestaurant('مطعم');
        $this->makeCart($customer, [[$place, $this->makeProduct($place, 'وجبة', 120), 1]]);

        $group = app(CreateOrderAction::class)->execute($customer, ['address_id' => $address->id, 'payment_method' => 'instapay'], 'k-instapay-1');
        $group->payment->forceFill(['gate_opened_at' => now(), 'status' => 'awaiting_proof'])->save();

        Sanctum::actingAs($customer);
        $this->withHeaders(['X-App' => 'app'])
            ->getJson("/api/v1/orders/{$group->id}/payment")
            ->assertOk()
            ->assertJsonPath('data.instapay_link', self::LINK)
            ->assertJsonPath('data.destination.link', self::LINK);
    }
}
