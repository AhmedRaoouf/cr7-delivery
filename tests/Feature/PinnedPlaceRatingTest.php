<?php

namespace Tests\Feature;

use App\Actions\Customer\CreateOrderAction;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Operator, 2026-12-23 — تاج محل: «ترفع تقييم تاج محل لـ 5، ميقلش يفضل ثابت».
 * A place with `rating_pinned` keeps that average after a low rating; the rating is
 * still stored and counted, and the dishes it carried show the pinned value too.
 */
class PinnedPlaceRatingTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_low_rating_does_not_move_a_pinned_place(): void
    {
        $this->seedLocation();

        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $restaurant = $this->makeRestaurant('تاج محل');
        $restaurant->forceFill(['rating_pinned' => 5])->save();
        $product = $this->makeProduct($restaurant, 'فراخ مشوية', 100);
        $this->makeCart($customer, [[$restaurant, $product, 1]]);

        $group = app(CreateOrderAction::class)->execute(
            $customer,
            ['address_id' => $address->id, 'payment_method' => 'cash'],
            'idem-'.uniqid(),
        );

        Order::query()->where('order_group_id', $group->id)
            ->update(['status' => 'delivered', 'delivered_at' => now()]);

        Sanctum::actingAs($customer);

        $this->withHeaders(['X-App' => 'app'])
            ->postJson('/api/v1/orders/'.$group->id.'/ratings', [
                'restaurants' => [['restaurant_id' => $restaurant->id, 'stars' => 1]],
            ])
            ->assertOk();

        $fresh = $restaurant->fresh();
        $this->assertSame('5.00', (string) $fresh->rating_avg);
        $this->assertSame(1, $fresh->rating_count);
        $this->assertSame('5.00', (string) $product->fresh()->rating_avg);
        $this->assertSame(1, (int) $product->fresh()->rating_count);
    }

    public function test_an_unpinned_place_still_shows_its_real_average(): void
    {
        $this->seedLocation();

        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $restaurant = $this->makeRestaurant('ابن البلد');
        $product = $this->makeProduct($restaurant, 'كشري', 50);
        $this->makeCart($customer, [[$restaurant, $product, 1]]);

        $group = app(CreateOrderAction::class)->execute(
            $customer,
            ['address_id' => $address->id, 'payment_method' => 'cash'],
            'idem-'.uniqid(),
        );

        Order::query()->where('order_group_id', $group->id)
            ->update(['status' => 'delivered', 'delivered_at' => now()]);

        Sanctum::actingAs($customer);

        $this->withHeaders(['X-App' => 'app'])
            ->postJson('/api/v1/orders/'.$group->id.'/ratings', [
                'restaurants' => [['restaurant_id' => $restaurant->id, 'stars' => 2]],
            ])
            ->assertOk();

        $this->assertSame('2.00', (string) $restaurant->fresh()->rating_avg);
        $this->assertSame('2.00', (string) $product->fresh()->rating_avg);
    }
}
