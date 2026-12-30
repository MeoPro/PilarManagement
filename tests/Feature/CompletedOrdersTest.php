<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function createCompletedOrder(string $orderId, string $guestSource, string $orderType, float $paidAmount): Order
{
    return Order::create([
        'order_id' => $orderId,
        'guest_name' => 'Guest '.$orderId,
        'guest_source' => $guestSource,
        'order_type' => $orderType,
        'total_order' => 1000,
        'paid_amount' => $paidAmount,
        'status' => 'Selesai',
    ]);
}

it('keeps unpaid completed orders in the order list and shows their one-month settlement deadline', function () {
    $admin = User::factory()->admin()->create();

    $this->travelTo('2026-01-31 10:00:00');
    $order = Order::create([
        'order_id' => 'COMPLETED-UNPAID-ORDER',
        'guest_name' => 'Unpaid Completed Guest',
        'guest_source' => 'Instagram',
        'order_type' => 'Bali',
        'total_order' => 1000,
        'paid_amount' => 500,
        'status' => 'None',
    ]);
    $order->update(['status' => 'Selesai']);

    $this->travelTo('2026-03-01 10:00:00');

    $this->actingAs($admin)
        ->get(route('orders.index'))
        ->assertSee('COMPLETED-UNPAID-ORDER')
        ->assertSee('Feb 28, 2026')
        ->assertSee('Terlambat 1 hari');

    expect($order->refresh()->completed_at?->toDateTimeString())->toBe('2026-01-31 10:00:00');
});

it('shows only fully paid completed orders and filters them by guest source and destination', function () {
    $admin = User::factory()->admin()->create();
    $matchingOrder = createCompletedOrder('PAID-INSTAGRAM-BALI', 'Instagram', 'Bali', 1000);
    createCompletedOrder('PAID-WALKIN-OUTSIDE-BALI', 'Walk-in', 'Luar Bali', 1000);
    createCompletedOrder('UNPAID-INSTAGRAM-BALI', 'Instagram', 'Bali', 500);

    $this->actingAs($admin)
        ->get(route('completed-orders.index', [
            'guest_source' => 'Instagram',
            'order_type' => 'Bali',
        ]))
        ->assertSee($matchingOrder->order_id)
        ->assertDontSee('PAID-WALKIN-OUTSIDE-BALI')
        ->assertDontSee('UNPAID-INSTAGRAM-BALI')
        ->assertSee('name="guest_source"', false)
        ->assertSee('name="order_type"', false);
});

it('clears the completion timestamp when a completed order is reopened', function () {
    $this->travelTo('2026-01-31 10:00:00');
    $order = createCompletedOrder('REOPENED-ORDER', 'Instagram', 'Bali', 1000);
    expect($order->completed_at)->not->toBeNull();

    $order->update(['status' => 'None']);

    expect($order->refresh()->completed_at)->toBeNull();
});
