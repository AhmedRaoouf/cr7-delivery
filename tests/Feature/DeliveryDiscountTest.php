<?php

namespace Tests\Feature;

use App\Enums\AdminScopeType;
use App\Models\DeliveryDiscount;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Product;
use App\Models\Restaurant;
use App\Models\User;
use App\Models\UserAddress;
use App\Support\DeliveryCommission;
use App\Support\DriverEarningCalculator;
use App\Support\Settings;
use Database\Seeders\PermissionsSeeder;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Operator, 2026-12-11 — «عايزين يعملوا الدليفري نص السعر» on تاج هايبر for a week, and
 * «الخصم على الدليفري مش على المنتجات». A percentage off the delivery fee, for some
 * places or all, between two moments, with no code to type.
 */
class DeliveryDiscountTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $taj;

    private Restaurant $other;

    private Product $tajDish;

    private Product $otherDish;

    private User $customer;

    private UserAddress $address;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLocation(deliveryFee: 30.0);
        $this->seed([PermissionsSeeder::class, RolesSeeder::class]);
        Settings::set('delivery.first_order_free', false);
        Settings::set(DeliveryCommission::SETTING, 15);

        $this->taj = $this->makeRestaurant('تاج هايبر');
        $this->other = $this->makeRestaurant('سندوتش عمر');
        $this->tajDish = $this->makeProduct($this->taj, 'أرز', 100);
        $this->otherDish = $this->makeProduct($this->other, 'سندوتش', 50);

        $this->customer = $this->makeCustomer();
        $this->address = $this->makeAddress($this->customer);
    }

    private function asCustomer(): static
    {
        Sanctum::actingAs($this->customer);

        return $this->withHeaders(['X-App' => 'app', 'Accept-Language' => 'ar']);
    }

    private function asAdmin(): static
    {
        $admin = User::factory()->create(['type' => 'admin']);
        $admin->assignRole('super_admin');
        $admin->adminScopes()->create(['scope_type' => AdminScopeType::Global]);
        Sanctum::actingAs($admin);

        return $this->withHeaders(['X-App' => 'admin', 'Accept-Language' => 'ar']);
    }

    private function quote(): array
    {
        return $this->asCustomer()
            ->postJson('/api/v1/checkout/quote', ['address_id' => $this->address->id, 'payment_method' => 'cash'])
            ->assertOk()
            ->json('data');
    }

    private function halfOnTaj(array $overrides = []): DeliveryDiscount
    {
        return DeliveryDiscount::query()->create(array_merge([
            'title_ar' => 'توصيل بنص السعر',
            'percent' => 50,
            'restaurant_ids' => [$this->taj->id],
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addWeek(),
            'is_active' => true,
            'captain_full_pay' => true,
        ], $overrides));
    }

    public function test_half_price_delivery_on_the_place_and_never_on_the_food(): void
    {
        $this->halfOnTaj();
        $this->makeCart($this->customer, [[$this->taj, $this->tajDish, 1]]);

        $quote = $this->quote();

        $this->assertEquals(15.0, $quote['delivery_fee']);
        $this->assertEquals(100.0, $quote['subtotal']);
        $this->assertEquals(0.0, $quote['discount_amount']);
        $this->assertEquals(50, $quote['delivery_discount']['percent']);
        $this->assertEquals(15.0, $quote['delivery_discount']['amount']);
        $this->assertEquals(30.0, $quote['delivery_discount']['fee_before']);
        // food 100 + delivery 15 + service fee 5
        $this->assertEquals(120.0, $quote['total']);
    }

    public function test_another_place_pays_the_full_fee(): void
    {
        $this->halfOnTaj();
        $this->makeCart($this->customer, [[$this->other, $this->otherDish, 1]]);

        $quote = $this->quote();

        $this->assertEquals(30.0, $quote['delivery_fee']);
        $this->assertNull($quote['delivery_discount']);
    }

    public function test_an_offer_for_every_place_covers_any_place(): void
    {
        $this->halfOnTaj(['restaurant_ids' => null, 'percent' => 20]);
        $this->makeCart($this->customer, [[$this->other, $this->otherDish, 1]]);

        $this->assertEquals(24.0, $this->quote()['delivery_fee']);
    }

    public function test_an_ended_scheduled_or_switched_off_offer_takes_nothing(): void
    {
        $this->makeCart($this->customer, [[$this->taj, $this->tajDish, 1]]);

        $offer = $this->halfOnTaj(['ends_at' => now()->subMinute(), 'starts_at' => now()->subWeek()]);
        $this->assertEquals(30.0, $this->quote()['delivery_fee']);

        $offer->update(['starts_at' => now()->addDay(), 'ends_at' => now()->addWeek()]);
        $this->assertEquals(30.0, $this->quote()['delivery_fee']);

        $offer->update(['starts_at' => now()->subDay(), 'is_active' => false]);
        $this->assertEquals(30.0, $this->quote()['delivery_fee']);

        $offer->update(['is_active' => true]);
        $this->assertEquals(15.0, $this->quote()['delivery_fee']);
    }

    public function test_the_order_carries_the_discount_and_the_captain_is_paid_on_the_full_fee(): void
    {
        $this->halfOnTaj();
        $this->makeCart($this->customer, [[$this->taj, $this->tajDish, 1]]);

        $this->asCustomer()
            ->postJson('/api/v1/orders', ['address_id' => $this->address->id, 'payment_method' => 'cash'], ['Idempotency-Key' => 'half-delivery'])
            ->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertEquals(15.0, (float) $order->delivery_fee_share);
        $this->assertEquals(15.0, (float) $order->delivery_discount_share);
        $this->assertEquals(15.0, (float) $order->orderGroup->delivery_discount_amount);
        $this->assertEquals(120.0, (float) $order->orderGroup->total);

        $driver = $this->driver();
        // 85 % of the fee before the discount (30), not of what the customer paid (15).
        $this->assertEquals(25.5, DriverEarningCalculator::calculate($order, $driver));
        $this->assertEquals(-10.5, DriverEarningCalculator::platformMargin($order, $driver));
    }

    public function test_the_captain_shares_the_discount_when_the_operator_says_so(): void
    {
        $this->halfOnTaj(['captain_full_pay' => false]);
        $this->makeCart($this->customer, [[$this->taj, $this->tajDish, 1]]);

        $this->asCustomer()
            ->postJson('/api/v1/orders', ['address_id' => $this->address->id, 'payment_method' => 'cash'], ['Idempotency-Key' => 'half-shared'])
            ->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertEquals(0.0, (float) $order->delivery_discount_share);
        $this->assertEquals(12.75, DriverEarningCalculator::calculate($order, $this->driver()));
    }

    public function test_the_place_card_and_the_basket_print_the_discounted_fee(): void
    {
        $this->halfOnTaj();

        $card = collect($this->asCustomer()->getJson('/api/v1/restaurants')->assertOk()->json('data'))
            ->firstWhere('id', $this->taj->id);
        $this->assertEquals(15.0, $card['delivery_fee']);
        $this->assertEquals(30.0, $card['delivery_fee_before']);
        $this->assertEquals(50, $card['delivery_discount_percent']);

        $this->asCustomer()->postJson('/api/v1/cart/items', ['product_id' => $this->tajDish->id, 'quantity' => 1])->assertSuccessful();
        $cart = $this->asCustomer()->getJson('/api/v1/cart')->assertOk()->json('data');
        $this->assertEquals(15.0, $cart['delivery_base_fee']);
        $this->assertEquals(50, $cart['delivery_discount_percent']);
    }

    public function test_the_admin_creates_edits_lists_and_deletes_an_offer(): void
    {
        $created = $this->asAdmin()->postJson('/api/v1/admin/delivery-discounts', [
            'title_ar' => 'تاج هايبر — الدليفري بنص السعر',
            'percent' => 50,
            'restaurant_ids' => [$this->taj->id],
            'starts_at' => now()->subMinute()->toIso8601String(),
            'ends_at' => now()->addWeek()->toIso8601String(),
        ])->assertCreated()->json('data');

        $this->assertSame('active', $created['status']);
        $this->assertTrue($created['captain_full_pay']);
        $this->assertSame([['id' => $this->taj->id, 'name_ar' => 'تاج هايبر']], $created['restaurants']);

        $this->asAdmin()->patchJson("/api/v1/admin/delivery-discounts/{$created['id']}", ['percent' => 30, 'restaurant_ids' => []])
            ->assertOk()
            ->assertJsonPath('data.percent', 30)
            ->assertJsonPath('data.restaurant_ids', null);

        $this->asAdmin()->patchJson("/api/v1/admin/delivery-discounts/{$created['id']}", ['ends_at' => now()->subDay()->toIso8601String()])
            ->assertUnprocessable();

        $this->asAdmin()->postJson('/api/v1/admin/delivery-discounts', ['percent' => 0])->assertUnprocessable();
        $this->asAdmin()->postJson('/api/v1/admin/delivery-discounts', ['percent' => 101])->assertUnprocessable();

        $this->assertCount(1, $this->asAdmin()->getJson('/api/v1/admin/delivery-discounts')->assertOk()->json('data'));

        $this->asAdmin()->deleteJson("/api/v1/admin/delivery-discounts/{$created['id']}")->assertOk();
        $this->assertSame(0, DeliveryDiscount::query()->count());
    }

    public function test_a_customer_cannot_touch_the_offers(): void
    {
        $this->asCustomer()->getJson('/api/v1/admin/delivery-discounts')->assertStatus(403);
    }

    private function driver(): Driver
    {
        $user = User::query()->create([
            'name' => 'كابتن محمود',
            'phone' => '010'.random_int(10000000, 99999999),
            'type' => 'driver',
            'is_active' => true,
            'phone_verified_at' => now(),
        ]);

        return Driver::query()->create([
            'user_id' => $user->id,
            'city_id' => $this->city->id,
            'vehicle_type' => 'motorcycle',
            'earning_type' => 'percent_of_delivery_fee',
            'earning_value' => 0,
            'is_online' => true,
            'is_available' => true,
        ]);
    }
}
