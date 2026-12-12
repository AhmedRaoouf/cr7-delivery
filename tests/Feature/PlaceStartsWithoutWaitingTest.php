<?php

namespace Tests\Feature;

use App\Actions\Customer\CreateOrderAction;
use App\Actions\Restaurant\AcceptOrderAction;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Setting;
use App\Support\OrderDeadlines;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Operator, 2026-12-12 — تاج محل: a transfer order is confirmed when the place accepts it,
 * so the kitchen starts once and the order never comes back to «جديد».
 */
class PlaceStartsWithoutWaitingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedLocation();
        Setting::query()->updateOrCreate(['key' => 'ring.enabled'], ['value' => false, 'group' => 'test']);
        Settings::forget('ring.enabled');
    }

    public function test_a_transfer_order_is_confirmed_on_accept_and_the_customer_is_asked_to_pay(): void
    {
        [$order, $customer, $place] = $this->place('instapay', startsWithoutWaiting: true);

        app(AcceptOrderAction::class)->execute($place->owner, $order, 15, null);

        $order->refresh();
        $group = $order->orderGroup->fresh();
        $this->assertSame('confirmed', $order->status->value);
        $this->assertSame('confirmed', $group->rollup_status);
        $this->assertSame('awaiting_proof', $group->payment->status->value);
        $this->assertNotNull($group->payment->deadline_at);
        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $order->id, 'to_status' => 'confirmed', 'reason_code' => 'auto_confirmed_place_starts_without_waiting',
        ]);
        $this->assertDatabaseMissing('order_status_history', ['order_id' => $order->id, 'to_status' => 'awaiting_customer_confirmation']);
        $this->assertSame(1, Notification::query()->where('user_id', $customer->id)->where('type', 'payment.due')->count());
        $this->assertSame(0, Notification::query()->where('user_id', $customer->id)->where('type', 'order.confirmed')->count());
    }

    public function test_a_transfer_that_never_comes_becomes_cash_and_the_food_is_not_cancelled(): void
    {
        [$order, , $place] = $this->place('vodafone_cash', startsWithoutWaiting: true);
        app(AcceptOrderAction::class)->execute($place->owner, $order, 15, null);

        $this->travel(16)->minutes();
        OrderDeadlines::expirePayments();

        $order->refresh();
        $group = $order->orderGroup->fresh();
        $this->assertSame('confirmed', $order->status->value);
        $this->assertSame('cash', $order->payment_method->value ?? $order->payment_method);
        $this->assertSame('cash', $group->payment_method->value);
        $this->assertSame('pending', $group->payment->status->value);
    }

    public function test_off_keeps_the_old_flow(): void
    {
        [$order, , $place] = $this->place('instapay', startsWithoutWaiting: false);

        app(AcceptOrderAction::class)->execute($place->owner, $order, 15, null);

        $this->assertSame('awaiting_customer_confirmation', $order->fresh()->status->value);
    }

    /** @return array{0: Order, 1: \App\Models\User, 2: Restaurant} */
    private function place(string $method, bool $startsWithoutWaiting): array
    {
        $customer = $this->makeCustomer();
        $address = $this->makeAddress($customer);
        $restaurant = $this->makeRestaurant('مكان '.random_int(100, 999));
        $restaurant->update(['starts_without_waiting' => $startsWithoutWaiting]);
        $this->makeCart($customer, [[$restaurant, $this->makeProduct($restaurant, 'وجبة', 40), 2]]);

        $group = app(CreateOrderAction::class)->execute($customer, ['address_id' => $address->id, 'payment_method' => $method], 'idem-'.uniqid());

        return [Order::query()->where('order_group_id', $group->id)->firstOrFail(), $customer, $restaurant->fresh()];
    }
}
