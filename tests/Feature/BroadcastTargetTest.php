<?php

namespace Tests\Feature;

use App\Enums\AdminScopeType;
use App\Models\Notification;
use App\Models\User;
use Database\Seeders\PermissionsSeeder;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Raouf 2026-12-10: a broadcast the office sends should open a place or a dish when the
 * customer taps it. The dashboard picks one from a list; the link is built here.
 */
class BroadcastTargetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLocation();
        $this->seed([PermissionsSeeder::class, RolesSeeder::class, SettingsSeeder::class]);
    }

    private function admin(): static
    {
        $admin = User::factory()->create(['type' => 'admin']);
        $admin->assignRole('super_admin');
        $admin->adminScopes()->create(['scope_type' => AdminScopeType::Global]);
        Sanctum::actingAs($admin);

        return $this->withHeader('X-App', 'admin');
    }

    private function send(array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->admin()->postJson('/api/v1/admin/notifications/broadcast', [
            'audience' => 'customers', 'title_ar' => 'عرض اليوم', 'body_ar' => 'خصم',
            ...$extra,
        ]);
    }

    public function test_a_picked_place_or_dish_becomes_the_link(): void
    {
        $customer = User::factory()->create(['type' => 'customer', 'is_active' => true]);
        $place = $this->makeRestaurant('مطعم');
        $dish = $this->makeProduct($place, 'برجر', 100);

        $this->send(['target_type' => 'restaurant', 'target_id' => $place->id])->assertCreated();
        $this->assertSame("cr7://r/{$place->id}", Notification::query()->where('user_id', $customer->id)->latest('id')->value('deep_link'));

        $this->send(['target_type' => 'product', 'target_id' => $dish->id])->assertCreated();
        $this->assertSame("cr7://p/{$dish->id}", Notification::query()->where('user_id', $customer->id)->latest('id')->value('deep_link'));

        $this->send(['target_type' => 'none'])->assertCreated();
        $this->assertNull(Notification::query()->where('user_id', $customer->id)->latest('id')->value('deep_link'));
    }

    public function test_a_missing_target_is_refused_before_anything_is_sent(): void
    {
        $customer = User::factory()->create(['type' => 'customer', 'is_active' => true]);

        $this->send(['target_type' => 'restaurant', 'target_id' => 999999])
            ->assertStatus(422)->assertJsonValidationErrors(['target_id']);
        $this->send(['target_type' => 'product'])
            ->assertStatus(422)->assertJsonValidationErrors(['target_id']);

        $this->assertSame(0, Notification::query()->where('user_id', $customer->id)->count());
    }
}
