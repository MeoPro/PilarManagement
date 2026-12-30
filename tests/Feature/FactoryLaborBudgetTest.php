<?php

use App\Models\Employee;
use App\Models\FactoryPerformanceSetting;
use App\Models\FinishingAssignment;
use App\Models\Guest;
use App\Models\Order;
use App\Models\PieceworkAssignment;
use App\Models\PieceworkItem;
use App\Models\Subcontractor;
use App\Models\SubcontractorAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeFactoryLaborBudgetItem(array $attributes = []): array
{
    $guest = Guest::create(['name' => 'Factory Budget Guest']);
    $order = Order::create([
        'order_id' => 'FACTORY-BUDGET-'.fake()->unique()->numerify('######'),
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 10000,
        'status' => 'Proses Produksi',
        'deadline' => today()->addDays(30)->toDateString(),
    ]);
    $item = $order->items()->create(array_merge([
        'product' => 'Budget Chair',
        'qty' => 1,
        'qty_completed' => 0,
        'price' => 10000,
        'factory_sale_price' => 10000,
        'factory_status' => 'Siap Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/budget-chair.png',
        'source' => 'Order',
        'status' => 'Produksi',
    ], $attributes));

    return [$order, $item];
}

it('limits production and finishing assignments to the remaining PF sale budget', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [$order, $item] = makeFactoryLaborBudgetItem();
    $tukang = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    $borongan = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Borongan',
    ]);

    $this->actingAs($admin)
        ->post(route('order-items.piecework-assignments.store', $item), [
            'employee_id' => $tukang->id,
            'target_quantity' => 1,
            'unit_price' => '6,000',
            'target_deadline' => today()->addDays(2)->toDateString(),
        ])
        ->assertRedirect();

    $item->update([
        'qty_completed' => 1,
        'factory_status' => 'Finishing',
    ]);

    $this->from(route('order-products.index'))
        ->post(route('order-items.piecework-assignments.store', $item), [
            'employee_id' => $borongan->id,
            'work_type' => 'Borongan',
            'target_quantity' => 1,
            'unit_price' => '4,001',
            'target_deadline' => today()->addDays(2)->toDateString(),
        ])
        ->assertInvalid([
            'unit_price' => 'Biaya kerja melebihi sisa anggaran harga jual PF.',
        ]);

    $this->post(route('order-items.piecework-assignments.store', $item), [
        'employee_id' => $borongan->id,
        'work_type' => 'Borongan',
        'target_quantity' => 1,
        'unit_price' => '4,000',
        'target_deadline' => today()->addDays(2)->toDateString(),
    ])->assertRedirect();

    $this->assertDatabaseCount('piecework_assignments', 2);
    $this->assertDatabaseHas('piecework_assignments', [
        'order_item_id' => $item->id,
        'employee_id' => $borongan->id,
        'unit_price' => 4000,
    ]);

    $this->from(route('order-products.index'))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_sale_price' => '9,999',
        ])
        ->assertInvalid([
            'factory_sale_price' => 'Harga jual PF tidak dapat lebih rendah dari biaya kerja yang sudah ditugaskan.',
        ]);

    expect((float) $item->fresh()->factory_sale_price)->toBe(10000.0);
});

it('shows assigned workers by stage when no active subcontractor is present', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    [, $item] = makeFactoryLaborBudgetItem();
    $item->update([
        'qty_completed' => 1,
        'factory_status' => 'Finishing',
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
    foreach ([$tukang, $borongan] as $employee) {
        PieceworkAssignment::create([
            'employee_id' => $employee->id,
            'assigned_by_id' => $admin->id,
            'order_item_id' => $item->id,
            'product_name' => $item->product,
            'target_quantity' => 1,
            'unit_price' => 1000,
            'target_deadline' => today()->addDays(2)->toDateString(),
        ]);
    }
    FinishingAssignment::create([
        'order_item_id' => $item->id,
        'employee_id' => $harian->id,
        'assigned_by_id' => $admin->id,
        'target_quantity' => 1,
        'completed_quantity' => 0,
        'quality_good_quantity' => 0,
        'quality_less_quantity' => 0,
        'is_rework' => false,
        'started_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('order-products.index'))
        ->assertSee('<th>Karyawan</th>', false)
        ->assertDontSee('<th>Subcon</th>', false)
        ->assertSeeText("Tukang: {$tukang->full_name}")
        ->assertSeeText("Borongan: {$borongan->full_name}")
        ->assertSeeText("Finishing: {$harian->full_name}");
});

it('prevents a subcontractor allocation from exceeding the product PF sale budget', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products', 'subcontractors'],
    ]);
    FactoryPerformanceSetting::factory()->create([
        'monthly_capacity_per_employee' => 7000000,
    ]);
    $subcontractor = Subcontractor::factory()->create();
    [, $item] = makeFactoryLaborBudgetItem();

    $this->actingAs($admin)
        ->from(route('order-products.index'))
        ->post(route('order-products.subcontractor-assignments.store', $item), [
            'subcontractor_id' => $subcontractor->id,
            'allocations' => [
                ['quantity' => 1, 'unit_price' => '10,001'],
            ],
        ])
        ->assertInvalid([
            'allocations' => 'Biaya kerja melebihi sisa anggaran harga jual PF.',
        ]);

    $this->post(route('order-products.subcontractor-assignments.store', $item), [
        'subcontractor_id' => $subcontractor->id,
        'allocations' => [
            ['quantity' => 1, 'unit_price' => '10,000'],
        ],
    ])->assertRedirect();

    $this->assertDatabaseCount('subcontractor_assignments', 1);
    $this->assertDatabaseHas('subcontractor_assignments', [
        'order_item_id' => $item->id,
        'unit_price' => 10000,
    ]);
});

it('requires Tukang production results to go through active task completion', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    [$order, $item] = makeFactoryLaborBudgetItem();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    $entry = [
        'order_id' => $order->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'quantity' => 1,
        'quality_result' => 'Bagus',
        'target_deadline' => today()->addDays(2)->toDateString(),
    ];

    $this->actingAs($admin)
        ->from(route('admin.attendance.index', ['work_type' => 'Tukang']))
        ->post(route('admin.employees.piecework-production.store', $employee), [
            'piecework_items' => [$entry + ['unit_price' => '10,000']],
        ])
        ->assertInvalid([
            'piecework_items' => 'Tukang PF hanya dapat mencatat hasil melalui penyelesaian tugas aktif dan pemeriksaan QC.',
        ]);

    expect((int) $item->fresh()->qty_completed)->toBe(0);
    $this->assertDatabaseCount('piecework_items', 0);
});

it('limits direct Borongan finishing entries after Tukang costs have been assigned', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    [$order, $item] = makeFactoryLaborBudgetItem([
        'qty_completed' => 1,
        'factory_status' => 'Finishing',
    ]);
    $tukang = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    $borongan = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Borongan',
    ]);
    PieceworkAssignment::create([
        'employee_id' => $tukang->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'target_quantity' => 1,
        'unit_price' => 6000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);
    $entry = [
        'order_id' => $order->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'quantity' => 1,
        'quality_result' => 'Bagus',
        'target_deadline' => today()->addDays(2)->toDateString(),
    ];

    $this->actingAs($admin)
        ->from(route('admin.attendance.index', ['work_type' => 'Borongan']))
        ->post(route('admin.employees.piecework-production.store', $borongan), [
            'piecework_items' => [$entry + ['unit_price' => '4,001']],
        ])
        ->assertInvalid([
            'piecework_items.0.unit_price' => 'Biaya kerja melebihi sisa anggaran harga jual PF.',
        ]);

    expect((int) $item->fresh()->borongan_finished_quantity)->toBe(0);
    $this->assertDatabaseCount('piecework_items', 0);

    $this->post(route('admin.employees.piecework-production.store', $borongan), [
        'piecework_items' => [$entry + ['unit_price' => '4,000']],
    ])->assertRedirect();

    expect((int) $item->fresh()->borongan_finished_quantity)->toBe(1);
    $this->assertDatabaseCount('piecework_items', 1);
});

it('shows finish and cancel controls beside active tasks in the attendance task column', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    [, $item] = makeFactoryLaborBudgetItem();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    PieceworkAssignment::create([
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'target_quantity' => 1,
        'unit_price' => 1000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['work_type' => 'Tukang']))
        ->assertSeeInOrder([
            '<strong>'.$employee->full_name.'</strong>',
            'List Produksi (1)',
            'data-piecework-action="cancel"',
            'data-piecework-action="damage"',
            'data-piecework-action="complete"',
        ], false)
        ->assertSee('piecework-assignment-details', false)
        ->assertSeeText('Batalkan tugas')
        ->assertSeeText('Selesaikan tugas')
        ->assertSeeText('Rusak')
        ->assertDontSeeText('Catat jumlah selesai')
        ->assertDontSeeText('Pilih produk SPK dan berikan tugas melalui menu Produk Order.')
        ->assertSee('<option value="">Pilih kualitas hasil</option>', false)
        ->assertDontSeeText('Catat produksi Tukang');
});

it('shows active assignment actions on the default attendance page without a work type tab selected', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    [, $item] = makeFactoryLaborBudgetItem();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    PieceworkAssignment::create([
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'target_quantity' => 1,
        'unit_price' => 1000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index'))
        ->assertSeeText('Pilih Harian atau Borongan')
        ->assertSeeText($employee->full_name)
        ->assertSeeText('Batalkan tugas')
        ->assertSeeText('Selesaikan tugas')
        ->assertSee('data-piecework-action-dialog', false);
});

it('keeps active employee task actions visible when the product has an active subcontract allocation', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    [, $item] = makeFactoryLaborBudgetItem();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    PieceworkAssignment::create([
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'target_quantity' => 1,
        'unit_price' => 1000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);
    SubcontractorAssignment::factory()
        ->forOrderItem($item)
        ->create();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['work_type' => 'Tukang']))
        ->assertSeeText('List Produksi (1)')
        ->assertSeeText('Batalkan tugas')
        ->assertSeeText('Selesaikan tugas');
});

it('marks recorded Tukang results as history when no active assignment remains', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    [, $item] = makeFactoryLaborBudgetItem();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    PieceworkItem::create([
        'employee_id' => $employee->id,
        'employee_attendance_id' => null,
        'order_item_id' => $item->id,
        'work_stage' => 'production',
        'product_name' => $item->product,
        'quantity' => 1,
        'quality_result' => 'Bagus',
        'unit_price' => 1000,
        'line_total' => 1000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['work_type' => 'Tukang']))
        ->assertSeeInOrder([
            '<strong>'.$employee->full_name.'</strong>',
            '<div class="attendance-employee-action-stack">',
            '+ Tugaskan Tukang',
        ], false)
        ->assertDontSeeText('Pilih produk SPK dan berikan tugas melalui menu Produk Order.')
        ->assertDontSeeText('Catat produksi Tukang')
        ->assertDontSeeText('Batalkan tugas')
        ->assertDontSeeText('Selesaikan tugas');
});

it('records a damaged Tukang unit without completing the assignment or adding production', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    [$order, $item] = makeFactoryLaborBudgetItem(['qty' => 3]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    $assignment = PieceworkAssignment::create([
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'target_quantity' => 3,
        'unit_price' => 1000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);

    $this->actingAs($admin)
        ->from(route('admin.attendance.index', ['work_type' => 'Tukang']))
        ->post(route('admin.piecework-assignments.damage', $assignment), [
            'quantity' => 1,
            'note' => 'Papan retak saat dirakit',
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('order_events', [
        'order_id' => $order->id,
        'order_item_id' => $item->id,
        'employee_id' => $employee->id,
        'type' => 'piecework_item_damaged',
        'title' => 'Produk rusak saat produksi',
        'description' => "{$order->order_id} - {$item->product}: {$employee->full_name} merusak 1 unit saat produksi. Tugas tetap berjalan untuk dikerjakan ulang. Catatan: Papan retak saat dirakit",
    ]);
    $this->assertDatabaseCount('piecework_items', 0);
    expect($assignment->fresh()->completed_at)->toBeNull()
        ->and($assignment->fresh()->cancelled_at)->toBeNull()
        ->and((int) $item->fresh()->qty_completed)->toBe(0)
        ->and($item->fresh()->factory_status)->toBe('Produksi');

    $this->get(route('admin.employees.attendance-history', $employee))
        ->assertSeeText('Produk Rusak')
        ->assertSeeText('Papan retak saat dirakit')
        ->assertSeeText($item->product);
});

it('rejects damage reports for non-Tukang assignments', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    [, $item] = makeFactoryLaborBudgetItem();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Borongan',
    ]);
    $assignment = PieceworkAssignment::create([
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'target_quantity' => 1,
        'unit_price' => 1000,
        'target_deadline' => today()->addDays(2)->toDateString(),
    ]);

    $this->actingAs($admin)
        ->post(route('admin.piecework-assignments.damage', $assignment), [
            'quantity' => 1,
        ])
        ->assertNotFound();

    $this->assertDatabaseCount('order_events', 0);
});

it('keeps Harian finishing actions inside a collapsed assignment list', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    [, $item] = makeFactoryLaborBudgetItem();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
    ]);
    $assignment = FinishingAssignment::create([
        'order_item_id' => $item->id,
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'target_quantity' => 2,
        'completed_quantity' => 0,
        'quality_good_quantity' => 0,
        'quality_less_quantity' => 0,
        'is_rework' => false,
        'started_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('<details class="piecework-assignment-list">', false)
        ->assertDontSee('<details class="piecework-assignment-list" open>', false)
        ->assertSee('data-piecework-url="'.route('admin.finishing-assignments.cancel', $assignment).'"', false)
        ->assertSee('data-piecework-url="'.route('admin.finishing-assignments.complete', $assignment).'"', false)
        ->assertSeeText('Batalkan tugas')
        ->assertSeeText('Selesaikan tugas');
});
