<?php

use App\Models\Employee;
use App\Models\Guest;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\PieceworkAssignment;
use App\Models\SubcontractorAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('calendar redirects unauthenticated visitors to login', function () {
    $this->get(route('calendar.index'))
        ->assertRedirect(route('login'));
});

test('calendar shows future delivery targets but excludes order history', function () {
    $this->travelTo('2026-03-10 11:00:00');
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Calendar Guest']);
    $order = Order::create([
        'order_id' => 'CAL-INCOMING',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 100,
        'deadline' => '2026-03-18',
        'status' => 'None',
    ]);

    $response = $this->actingAs($admin)->get(route('calendar.index', ['month' => '2026-03']));

    $response->assertSeeText('Kalender Aktivitas')
        ->assertSeeText('Target kirim: CAL-INCOMING')
        ->assertDontSeeText('Order masuk')
        ->assertSee(route('orders.show', $order), false);
});

test('calendar excludes cancelled orders and order-registration history', function () {
    $this->travelTo('2026-03-10 11:00:00');
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Cancelled Calendar Guest']);
    Order::create([
        'order_id' => 'CAL-CANCELLED',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 100,
        'deadline' => '2026-03-18',
        'status' => 'Cancel',
    ]);

    $response = $this->actingAs($admin)->get(route('calendar.index', ['month' => '2026-03']));

    $response->assertDontSeeText('CAL-CANCELLED')
        ->assertDontSeeText('Order masuk');
});

test('calendar excludes order status history but keeps upcoming delivery targets', function () {
    Storage::fake('public');
    $this->travelTo('2026-03-10 11:00:00');
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Calendar Status Guest']);
    $order = Order::create([
        'order_id' => 'CAL-STATUS',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 100,
        'deadline' => '2026-03-20',
        'status' => 'None',
    ]);
    $item = $order->items()->create([
        'product' => 'Side Table',
        'qty' => 1,
        'price' => 100,
        'source' => 'Order',
        'status' => 'None',
    ]);

    $this->actingAs($admin)
        ->put(route('orders.update', $order), [
            'order_id' => $order->order_id,
            'guest_id' => $guest->id,
            'guest_name' => $guest->name,
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'deadline' => '2026-03-22',
            'items' => [[
                'id' => $item->id,
                'product' => $item->product,
                'qty' => 1,
                'price' => 100,
                'source' => 'Order',
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $response = $this->actingAs($admin)
        ->from(route('orders.index'))
        ->patch(route('orders.production.update', $order), [
            'items' => [[
                'id' => $item->id,
                'status' => 'Produksi',
                'status_images' => [
                    UploadedFile::fake()->create('side-table-mockup.jpg', 100, 'image/jpeg'),
                ],
            ]],
        ]);

    $response->assertRedirect(route('orders.index'));
    $this->assertDatabaseHas('order_events', [
        'order_id' => $order->id,
        'type' => 'deadline_changed',
        'description' => 'CAL-STATUS: 2026-03-20 -> 2026-03-22',
    ]);
    $order->events()->create([
        'type' => 'order_status_changed',
        'title' => 'Status order berubah',
        'description' => 'CAL-STATUS: None -> Proses Produksi',
        'occurred_at' => now(),
    ]);
    OrderEvent::create([
        'order_id' => $order->id,
        'order_item_id' => $item->id,
        'type' => 'item_status_changed',
        'title' => 'Status produk berubah',
        'description' => 'CAL-STATUS - Side Table: None -> Produksi',
        'occurred_at' => now(),
    ]);

    $calendarResponse = $this->get(route('calendar.index', ['month' => '2026-03']));

    $calendarResponse->assertSeeText('Target kirim: CAL-STATUS')
        ->assertDontSeeText('Proses Produksi')
        ->assertDontSeeText('Target pengiriman diubah')
        ->assertDontSeeText('Perubahan status');
});

test('calendar shows upcoming active production, piecework, and subcontractor deadlines only', function () {
    $this->travelTo('2026-03-10 11:00:00');
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Calendar Work Guest']);
    $order = Order::create([
        'order_id' => 'CAL-WORK',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 100,
        'deadline' => '2026-03-20',
        'status' => 'Produksi',
    ]);
    $orderItem = $order->items()->create([
        'product' => 'Calendar Work Product',
        'qty' => 5,
        'price' => 100,
        'source' => 'Order',
        'status' => 'Produksi',
    ]);
    $tukang = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    $borongan = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
    ]);

    PieceworkAssignment::factory()->for($tukang)->create([
        'order_item_id' => $orderItem->id,
        'product_name' => 'Produksi Mendatang',
        'target_deadline' => '2026-03-15',
    ]);
    PieceworkAssignment::factory()->for($borongan)->create([
        'order_item_id' => $orderItem->id,
        'product_name' => 'Borongan Mendatang',
        'target_deadline' => '2026-03-16',
    ]);
    PieceworkAssignment::factory()->for($tukang)->create([
        'product_name' => 'Produksi Lampau',
        'target_deadline' => '2026-03-09',
    ]);
    PieceworkAssignment::factory()->for($tukang)->create([
        'product_name' => 'Produksi Selesai',
        'target_deadline' => '2026-03-17',
        'completed_at' => '2026-03-09 15:00:00',
    ]);
    PieceworkAssignment::factory()->for($tukang)->create([
        'product_name' => 'Produksi Dibatalkan',
        'target_deadline' => '2026-03-17',
        'cancelled_at' => '2026-03-09 15:00:00',
    ]);
    SubcontractorAssignment::factory()->forOrderItem($orderItem)->create([
        'assigned_quantity' => 2,
        'qty_completed' => 1,
        'target_deadline' => '2026-03-18',
        'unit_price' => 1000,
    ]);
    SubcontractorAssignment::factory()->forOrderItem($orderItem)->create([
        'assigned_quantity' => 1,
        'qty_completed' => 1,
        'target_deadline' => '2026-03-19',
        'unit_price' => 1000,
    ]);
    $cancelledSubcontractItem = $order->items()->create([
        'product' => 'Subkon Dibatalkan',
        'qty' => 1,
        'price' => 100,
        'source' => 'Order',
        'status' => 'Produksi',
    ]);
    SubcontractorAssignment::factory()->forOrderItem($cancelledSubcontractItem)->create([
        'assigned_quantity' => 1,
        'qty_completed' => 0,
        'target_deadline' => '2026-03-19',
        'unit_price' => 1000,
        'cancelled_at' => '2026-03-09 15:00:00',
    ]);
    $cancelledOrder = Order::create([
        'order_id' => 'CAL-CANCELLED-WORK',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 100,
        'deadline' => '2026-03-20',
        'status' => 'Cancel',
    ]);
    $cancelledOrderItem = $cancelledOrder->items()->create([
        'product' => 'Order Dibatalkan',
        'qty' => 1,
        'price' => 100,
        'source' => 'Order',
        'status' => 'Produksi',
    ]);
    PieceworkAssignment::factory()->for($tukang)->create([
        'order_item_id' => $cancelledOrderItem->id,
        'product_name' => 'Tugas pada Order Dibatalkan',
        'target_deadline' => '2026-03-19',
    ]);
    $completedOrder = Order::create([
        'order_id' => 'CAL-COMPLETED-WORK',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 100,
        'deadline' => '2026-03-20',
        'status' => 'Selesai',
    ]);
    $completedOrderItem = $completedOrder->items()->create([
        'product' => 'Order Selesai',
        'qty' => 1,
        'price' => 100,
        'source' => 'Order',
        'status' => 'Selesai',
    ]);
    PieceworkAssignment::factory()->for($tukang)->create([
        'order_item_id' => $completedOrderItem->id,
        'product_name' => 'Tugas pada Order Selesai',
        'target_deadline' => '2026-03-19',
    ]);

    $response = $this->actingAs($admin)
        ->get(route('calendar.index', ['month' => '2026-03']));

    $response->assertSeeText('Target kirim: CAL-WORK')
        ->assertSeeText('Deadline produksi')
        ->assertSeeText('Produksi Mendatang')
        ->assertSeeText('Deadline borongan')
        ->assertSeeText('Borongan Mendatang')
        ->assertSeeText('Deadline subkon')
        ->assertSeeText('Calendar Work Product')
        ->assertDontSeeText('Produksi Lampau')
        ->assertDontSeeText('Produksi Selesai')
        ->assertDontSeeText('Produksi Dibatalkan')
        ->assertDontSeeText('Subkon Dibatalkan')
        ->assertDontSeeText('Tugas pada Order Dibatalkan')
        ->assertDontSeeText('Tugas pada Order Selesai')
        ->assertDontSeeText('CAL-CANCELLED-WORK')
        ->assertDontSeeText('CAL-COMPLETED-WORK')
        ->assertDontSeeText('Perubahan status');
});

test('formatted prices are normalized before order validation', function () {
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Formatted Price Guest']);

    $response = $this->actingAs($admin)->post(route('orders.store'), [
        'order_id' => 'ORD-FORMATTED-PRICE',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'status' => 'None',
        'items' => [[
            'product' => 'Formatted Price Product',
            'dimensions' => '10 10 10',
            'qty' => 2,
            'price' => '1,250.50',
            'source' => 'Stock',
            'status' => 'None',
        ]],
    ]);

    $response->assertRedirect(route('orders.index'));
    $order = Order::with('items')->where('order_id', 'ORD-FORMATTED-PRICE')->firstOrFail();

    expect($order->items->first()->price)->toBe('1250.50')
        ->and($order->items->first()->dimensions)->toBe('10x10x10')
        ->and($order->total_order)->toBe('2501.00');
});

test('order validation rejects malformed price grouping', function () {
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Invalid Price Guest']);

    $response = $this->actingAs($admin)
        ->from(route('orders.create'))
        ->post(route('orders.store'), [
            'order_id' => 'ORD-INVALID-PRICE',
            'guest_id' => $guest->id,
            'guest_name' => $guest->name,
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'status' => 'None',
            'items' => [[
                'product' => 'Invalid Price Product',
                'dimensions' => '10x10x10',
                'qty' => 1,
                'price' => '1,25',
                'source' => 'Stock',
                'status' => 'None',
            ]],
        ]);

    $response->assertSessionHasErrors('items.0.price');
    $this->assertDatabaseMissing('orders', [
        'order_id' => 'ORD-INVALID-PRICE',
    ]);
});
