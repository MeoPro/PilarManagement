<?php

use App\Models\Employee;
use App\Models\FinishingAssignment;
use App\Models\Guest;
use App\Models\Order;
use App\Models\PieceworkItem;
use App\Models\Subcontractor;
use App\Models\SubcontractorAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('shows completed production stages separately and hides an unused subcontractor section', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders', 'order_products'],
    ]);
    $guest = Guest::create(['name' => 'Factory Display Guest']);
    $order = Order::create([
        'order_id' => 'FACTORY-DISPLAY-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 10000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Factory Display Chair',
        'qty' => 2,
        'qty_completed' => 1,
        'price' => 5000,
        'factory_sale_price' => 10000,
        'factory_status' => 'Finishing',
        'factory_drawing_image' => 'orders/factory-drawings/display-chair.png',
        'source' => 'Order',
        'status' => 'Produksi',
    ]);
    $tukang = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    $borongan = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Borongan',
    ]);
    $harian = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
    ]);

    PieceworkItem::create([
        'employee_id' => $tukang->id,
        'employee_attendance_id' => null,
        'order_item_id' => $item->id,
        'work_stage' => 'production',
        'product_name' => $item->product,
        'quantity' => 1,
        'quality_result' => 'Bagus',
        'unit_price' => 3000,
        'line_total' => 3000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);
    PieceworkItem::create([
        'employee_id' => $borongan->id,
        'employee_attendance_id' => null,
        'order_item_id' => $item->id,
        'work_stage' => 'finishing',
        'product_name' => $item->product,
        'quantity' => 1,
        'quality_result' => 'Kurang',
        'unit_price' => 2000,
        'line_total' => 2000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);
    FinishingAssignment::create([
        'order_item_id' => $item->id,
        'employee_id' => $harian->id,
        'assigned_by_id' => $admin->id,
        'target_quantity' => 1,
        'completed_quantity' => 1,
        'quality_good_quantity' => 1,
        'quality_less_quantity' => 0,
        'started_at' => now()->subDay(),
        'completed_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('orders.show', $order))
        ->assertSeeText('Hasil Produksi Tukang')
        ->assertSeeText('Hasil Finishing Borongan')
        ->assertSeeText('Hasil Setelan Harian')
        ->assertSeeText('Kurang')
        ->assertDontSeeText('Rincian Produk Subcon');

    $subcontractor = Subcontractor::factory()->create();
    SubcontractorAssignment::create([
        'order_item_id' => $item->id,
        'subcontractor_id' => $subcontractor->id,
        'assigned_quantity' => 1,
        'unit_price' => 1000,
        'qty_completed' => 0,
        'status' => 'Produksi',
    ]);

    $this->get(route('orders.show', $order))
        ->assertSeeText('Rincian Produk Subcon')
        ->assertSeeText($subcontractor->name);

    $this->get(route('order-products.index'))
        ->assertDontSeeText('Harga PF per unit:');
});

it('shows production instead of New when all production units are complete', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders', 'order_products'],
    ]);
    $guest = Guest::create(['name' => 'Completed Production Guest']);
    $order = Order::create([
        'order_id' => 'FACTORY-COMPLETE-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 100000,
        'business_unit' => User::UNIT_FACTORY,
        'status' => 'Proses Produksi',
    ]);
    $completedItem = $order->items()->create([
        'product' => 'Kursi Nanas',
        'qty' => 10,
        'qty_completed' => 10,
        'price' => 10000,
        'factory_status' => 'None',
        'source' => 'Order',
        'status' => 'Produksi',
    ]);
    $order->items()->create([
        'product' => 'In Progress Chair',
        'qty' => 2,
        'qty_completed' => 0,
        'price' => 10000,
        'factory_sale_price' => 20000,
        'factory_status' => 'Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/in-progress-chair.png',
        'source' => 'Order',
        'status' => 'Produksi',
    ]);

    $this->actingAs($admin)
        ->get(route('order-products.index'))
        ->assertSeeText('In Progress Chair')
        ->assertSee('>Produksi</strong>', false)
        ->assertDontSee('>New</strong>', false);

    $this->get(route('orders.show', $order))
        ->assertSeeText('Kursi Nanas')
        ->assertSee('data-factory-summary-status>Finishing</strong>', false)
        ->assertDontSee('data-factory-summary-status>New</strong>', false)
        ->assertSeeInOrder(['data-factory-image-preview', 'data-status-photo-preview', 'data-factory-data-form'], false);
});
