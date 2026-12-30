<?php

use App\Models\Employee;
use App\Models\FinishingAssignment;
use App\Models\Guest;
use App\Models\Order;
use App\Models\PieceworkAssignment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function workflowImage(string $filename): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $filename,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'),
    );
}

function createWorkflowOrder(string $orderId, array $itemAttributes = []): array
{
    $guest = Guest::create(['name' => "{$orderId} Guest"]);
    $order = Order::create([
        'order_id' => $orderId,
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 1000,
        'paid_amount' => 100,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create(array_merge([
        'product' => 'Workflow Chair',
        'qty' => 2,
        'qty_completed' => 0,
        'price' => 500,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ], $itemAttributes));

    return [$order, $item];
}

test('PF work stays new until every production item has a work drawing', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders', 'order_products', 'attendance'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-DRAWING', [
        'status' => 'None',
        'factory_status' => 'None',
    ]);
    $order->update(['status' => 'None']);
    $pendingItem = $order->items()->create([
        'product' => 'Pending New Table',
        'qty' => 1,
        'price' => 500,
        'source' => 'Order',
        'status' => 'None',
        'factory_status' => 'None',
    ]);

    $this->actingAs($salesAdmin)
        ->patch(route('orders.production.update', $order), [
            'items' => [[
                'id' => $item->id,
                'status' => 'None',
                'status_images' => [workflowImage('mockup.png')],
            ]],
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Produksi')
        ->and($item->fresh()->factory_status)->toBe('None')
        ->and($order->fresh()->status)->toBe('None');

    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products', 'orders'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertDontSeeText($item->product)
        ->assertDontSeeText('New')
        ->assertDontSeeText('Unggah gambar kerja')
        ->assertDontSeeText($pendingItem->product);
    $this->get(route('orders.index'))
        ->assertSeeText($order->order_id)
        ->assertSeeText($item->product)
        ->assertDontSeeText($pendingItem->product)
        ->assertDontSee('Simpan Status');
    $this->get(route('orders.show', $order))
        ->assertDontSee('Perbarui status order')
        ->assertDontSee('Simpan Status')
        ->assertSee('name="factory_drawing_images[]"', false)
        ->assertDontSeeText($pendingItem->product);

    $this->actingAs($factoryAdmin)
        ->post(route('order-items.piecework-assignments.store', $item), [
            'employee_id' => $employee->id,
            'target_quantity' => 1,
            'unit_price' => '25,000',
            'target_deadline' => now()->addDay()->toDateString(),
        ])
        ->assertSessionHasErrors('target_quantity');

    $this->from(route('order-products.index'))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => workflowImage('drawing-one.png'),
            'factory_sale_price' => '100,000',
        ])->assertRedirect(route('order-products.index'));

    expect($order->fresh()->status)->toBe('None');
    Storage::disk('public')->assertExists($item->fresh()->factory_drawing_image);
    expect($item->fresh()->factory_status)->toBe('Siap Produksi');
    $this->get(route('order-products.index'))
        ->assertSeeText($item->product);

    $this->actingAs($salesAdmin)
        ->from(route('orders.edit', $order))
        ->patch(route('orders.production.update', $order), [
            'items' => [[
                'id' => $pendingItem->id,
                'status' => 'Produksi',
                'status_images' => [workflowImage('pending-table-mockup.png')],
            ]],
        ])
        ->assertRedirect(route('orders.edit', $order));

    expect($order->fresh()->status)->toBe('None')
        ->and($pendingItem->fresh()->factory_status)->toBe('None');

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSeeText($pendingItem->product)
        ->assertSee('name="factory_drawing_images[]"', false);

    $this->actingAs($factoryAdmin)
        ->from(route('order-products.index'))
        ->patch(route('order-products.factory-drawing.update', $pendingItem), [
            'factory_drawing_image' => workflowImage('drawing-two.png'),
            'factory_sale_price' => '100,000',
        ])
        ->assertRedirect(route('order-products.index'));

    expect($pendingItem->fresh()->factory_drawing_image)->not->toBeNull()
        ->and($pendingItem->fresh()->factory_status)->toBe('Siap Produksi')
        ->and($order->fresh()->status)->toBe('Proses Produksi');
    Storage::disk('public')->assertExists($pendingItem->fresh()->factory_drawing_image);
});

test('PF order list counts down to its internal deadline and waits for every work drawing', function () {
    Storage::fake('public');
    $this->travelTo('2026-11-18 10:00:00');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders', 'order_products'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-LIST-START', [
        'factory_status' => 'None',
    ]);
    $order->refresh()->update(['deadline' => today()->addDays(9)->toDateString()]);
    $pendingItem = $order->items()->create([
        'product' => 'Workflow Table',
        'qty' => 1,
        'price' => 500,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.index', ['search' => $order->order_id]))
        ->assertSeeText('New')
        ->assertSee('Nov 20 2026')
        ->assertSeeText('1 hari')
        ->assertDontSee('Target PF:', false)
        ->assertDontSeeText('Sisa:')
        ->assertDontSee('Target kirim PB:', false);

    $this->patch(route('order-products.factory-drawing.update', $item), [
        'factory_drawing_image' => workflowImage('list-start-drawing.png'),
        'factory_sale_price' => '100,000',
    ])->assertRedirect();

    expect($item->fresh()->factory_status)->toBe('Siap Produksi')
        ->and((float) $item->fresh()->factory_sale_price)->toBe(100000.0);

    $this->get(route('orders.index', ['search' => $order->order_id]))
        ->assertSeeText('New')
        ->assertSeeText($item->product);

    $this->patch(route('order-products.factory-drawing.update', $pendingItem), [
        'factory_drawing_image' => workflowImage('list-start-table-drawing.png'),
        'factory_sale_price' => '100,000',
    ])->assertRedirect();

    $this->get(route('orders.index', ['search' => $order->order_id]))
        ->assertSeeText('Proses Produksi');
});

test('PF order list shows revenue only for products already handed over to PB', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders'],
    ]);
    [$order, $handedOverItem] = createWorkflowOrder('WORKFLOW-LIST-REVENUE', [
        'qty' => 2,
        'factory_status' => 'Distribusi',
        'status' => 'Distribusi',
        'factory_sale_price' => 125000,
        'factory_handover_at' => now(),
    ]);
    $order->items()->create([
        'product' => 'Not Handed Over Table',
        'qty' => 1,
        'price' => 500,
        'factory_sale_price' => 90000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.index', ['search' => $order->order_id]))
        ->assertSeeText('Total Pendapatan PF ke PB')
        ->assertSeeText('Omzet PF ke PB')
        ->assertSeeText('Rp 250.000')
        ->assertDontSeeText('Rp 340.000');
});

test('PB order details render as a customer-focused printable receipt', function () {
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    [$order] = createWorkflowOrder('WORKFLOW-PB-ORDER-INFORMATION');
    $order->update([
        'is_urgent' => true,
        'guest_source' => 'Instagram',
        'order_type' => 'Luar Bali',
        'phone' => '081234567890',
        'deadline' => '2026-11-30',
    ]);

    $this->actingAs($salesAdmin)
        ->get(route('orders.show', $order))
        ->assertSeeInOrder([
            '<h2>Informasi Pelanggan</h2>',
            '<h2>Rincian Pesanan</h2>',
        ], false)
        ->assertSee('class="order-customer-receipt"', false)
        ->assertSee('aria-label="Edit order WORKFLOW-PB-ORDER-INFORMATION"', false)
        ->assertSeeText('Cetak nota')
        ->assertSeeText('WORKFLOW-PB-ORDER-INFORMATION Guest')
        ->assertSeeText('Luar Bali')
        ->assertSeeText('081234567890')
        ->assertDontSeeText('Instagram')
        ->assertDontSee('status-badge', false)
        ->assertDontSeeText('URGENT');
});

test('PF order details hide all guest information and PB-only payment controls', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $guest = Guest::create([
        'name' => 'Factory Order Guest',
        'address' => 'Jalan Merdeka 10',
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-ORDER-INFORMATION', [
        'factory_status' => 'None',
    ]);
    $order->update([
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Instagram',
        'order_type' => 'Luar Bali',
        'phone' => '081234567890',
        'note' => 'Gunakan kemasan khusus.',
        'deadline' => '2026-11-30',
    ]);
    $item->update([
        'price' => 123456,
        'factory_sale_price' => 60000,
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSeeInOrder([
            '<h2>Informasi Order</h2>',
            '<h2>List Produk</h2>',
        ], false)
        ->assertSeeText('Target PF')
        ->assertDontSeeText('Informasi Tamu')
        ->assertDontSeeText('Instagram')
        ->assertDontSeeText('Luar Bali')
        ->assertDontSeeText('Factory Order Guest')
        ->assertDontSeeText('081234567890')
        ->assertDontSeeText('Jalan Merdeka 10')
        ->assertDontSeeText('Gunakan kemasan khusus.')
        ->assertDontSeeText('Edit Order')
        ->assertDontSeeText('Riwayat cicilan')
        ->assertSeeText('Rp 60.000')
        ->assertDontSeeText('Harga PB /pcs')
        ->assertDontSeeText('Rp 123.456');

    $owner = User::factory()->owner()->create();
    $this->actingAs($owner)
        ->withSession(['active_business_unit' => User::UNIT_FACTORY])
        ->get(route('orders.show', $order))
        ->assertSeeText('Harga PB /pcs')
        ->assertSeeText('Rp 123,456')
        ->assertSeeText('Harga PF /pcs')
        ->assertSeeText('Rp 60.000');
});

test('PF cannot upload a work drawing before PB starts production', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-DRAWING-TOO-EARLY', [
        'status' => 'None',
        'factory_status' => 'None',
    ]);
    $order->update(['status' => 'None']);

    $this->actingAs($factoryAdmin)
        ->from(route('order-products.index'))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => workflowImage('too-early.png'),
            'factory_sale_price' => '100,000',
        ])
        ->assertSessionHasErrors('factory_drawing_image');

    expect($item->fresh()->factory_drawing_image)->toBeNull()
        ->and($item->fresh()->factory_status)->toBe('None')
        ->and($order->fresh()->status)->toBe('None');
    $this->assertDatabaseCount('order_events', 0);
});

test('PF handover records order value but does not recognize revenue before PB accepts products', function () {
    Storage::fake('public');
    $this->travelTo('2026-11-18 10:00:00');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-PF-TRANSFER');

    $this->actingAs($factoryAdmin)
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => workflowImage('transfer-drawing.png'),
            'factory_sale_price' => '125,000',
        ])
        ->assertRedirect();

    expect((float) $item->fresh()->factory_sale_price)->toBe(125000.0);

    $item->update([
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Proses Kirim',
        'qty_completed' => 1,
    ]);

    $this->actingAs($salesAdmin)
        ->from(route('order-products.index'))
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Distribusi',
                    'status_images' => [workflowImage('partial-handover.png')],
                ],
            ],
        ])
        ->assertSessionHasErrors("items.{$item->id}.status");

    expect($item->fresh()->factory_handover_at)->toBeNull();

    $item->update(['qty_completed' => 2]);

    $this->actingAs($salesAdmin)
        ->from(route('order-products.index'))
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Distribusi',
                    'status_images' => [workflowImage('complete-handover.png')],
                ],
            ],
        ])
        ->assertRedirect(route('order-products.index'));

    expect($item->fresh()->factory_handover_at)->not->toBeNull();

    $factoryRevenueAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['revenue'],
    ]);
    $this->actingAs($factoryRevenueAdmin)
        ->get(route('revenue.index', [
            'from' => '2026-11-01',
            'to' => '2026-11-18',
        ]))
        ->assertSeeText('Nilai order PF ke PB')
        ->assertDontSeeText('Penjualan PF ke PB')
        ->assertSeeText($order->order_id)
        ->assertViewHas('factoryOrderValueTotal', 250000.0)
        ->assertViewHas('factorySaleTotal', 0.0)
        ->assertViewHas('totalIncoming', 0.0)
        ->assertViewHas('factoryNetRevenue', 0.0);
});

test('PF keeps new status after saving only a work drawing until the sale price is saved', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-DRAWING-BEFORE-PRICE', [
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($factoryAdmin)
        ->patchJson(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => workflowImage('drawing-before-price.png'),
        ])
        ->assertOk()
        ->assertJsonPath('factory_status_label', 'New');

    expect($item->fresh()->factory_drawing_image)->not->toBeNull()
        ->and($item->fresh()->factory_sale_price)->toBeNull()
        ->and($item->fresh()->factory_status)->toBe('None');
    Storage::disk('public')->assertExists($item->fresh()->factory_drawing_image);

    $this->patchJson(route('order-products.factory-drawing.update', $item), [
        'factory_sale_price' => '150,000',
    ])
        ->assertOk()
        ->assertJsonPath('factory_status_label', 'Siap Produksi');

    expect((float) $item->fresh()->factory_sale_price)->toBe(150000.0)
        ->and($item->fresh()->factory_status)->toBe('Siap Produksi');
});

test('editing an order does not copy PB production status to PF before its drawing and price exist', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $guest = Guest::create(['name' => 'PF Setup Edit Guest']);
    $product = Product::factory()->create([
        'factory_mockup' => null,
        'factory_sale_price' => null,
    ]);
    $order = Order::create([
        'order_id' => 'WORKFLOW-EDIT-PF-SETUP',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'total_order' => 1000,
        'paid_amount' => 100,
        'status' => 'None',
    ]);
    $item = $order->items()->create([
        'product' => $product->name,
        'product_id' => $product->id,
        'qty' => 2,
        'price' => 500,
        'source' => 'Order',
        'status' => 'None',
        'factory_status' => 'None',
    ]);

    $this->actingAs($salesAdmin)
        ->patch(route('orders.update', $order), [
            'order_id' => $order->order_id,
            'guest_id' => $guest->id,
            'guest_name' => $guest->name,
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 100,
            'items' => [[
                'id' => $item->id,
                'product' => $product->name,
                'product_id' => $product->id,
                'qty' => 2,
                'price' => 500,
                'source' => 'Order',
                'status' => 'None',
                'status_images' => [workflowImage('pb-photo-before-pf-setup.png')],
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    expect($item->fresh()->status)->toBe('Produksi')
        ->and($item->fresh()->factory_status)->toBe('None')
        ->and($item->fresh()->status_evidence_images)->toHaveCount(1);
});

test('PF image updates and deletion return JSON without requiring a page redirect', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $product = Product::factory()->create();
    [$order, $item] = createWorkflowOrder('WORKFLOW-AJAX-FACTORY-IMAGE', [
        'product_id' => $product->id,
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->withHeader('Accept', 'application/json')
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => workflowImage('ajax-factory-image.png'),
            'factory_sale_price' => '125,000',
        ])
        ->assertOk()
        ->assertJsonPath('item_id', $item->id)
        ->assertJsonPath('factory_status_label', 'Siap Produksi')
        ->assertJsonPath('factory_sale_price_label', 'Rp 125.000');

    $imagePath = $item->fresh()->factory_drawing_image;
    Storage::disk('public')->assertExists($imagePath);

    $this->actingAs($factoryAdmin)
        ->deleteJson(route('order-products.images.destroy', [$item, 'pf', 0]))
        ->assertOk()
        ->assertJsonPath('factory_drawing_url', null)
        ->assertJsonPath('factory_status_label', 'New');

    expect($item->fresh()->factory_drawing_image)->toBeNull()
        ->and($product->fresh()->factory_mockup)->toBeNull();
    Storage::disk('public')->assertMissing($imagePath);
});

test('PF accepts up to ten photos and rejects an eleventh photo', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [, $item] = createWorkflowOrder('WORKFLOW-TEN-FACTORY-IMAGES', [
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->withHeader('Accept', 'application/json')
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_images' => array_map(
                fn (int $index): UploadedFile => workflowImage("factory-image-{$index}.png"),
                range(1, 10),
            ),
            'factory_sale_price' => '125,000',
        ])
        ->assertOk()
        ->assertJsonCount(10, 'factory_drawing_urls')
        ->assertJsonPath('factory_status_label', 'Siap Produksi');

    $imagePaths = $item->fresh()->factory_drawing_image_paths;
    expect($imagePaths)->toHaveCount(10)
        ->and($item->fresh()->factory_drawing_image)->toBe($imagePaths[0]);
    foreach ($imagePaths as $imagePath) {
        Storage::disk('public')->assertExists($imagePath);
    }

    $this->patchJson(route('order-products.factory-drawing.update', $item), [
        'factory_drawing_images' => [workflowImage('overflowing-pf-photo.png')],
    ])
        ->assertJsonValidationErrors(['factory_drawing_images'])
        ->assertJsonPath('errors.factory_drawing_images.0', 'Maksimal 10 foto PF.');

    expect($item->fresh()->factory_drawing_image_paths)->toBe($imagePaths);
    foreach ($imagePaths as $imagePath) {
        Storage::disk('public')->assertExists($imagePath);
    }

    [, $limitedItem] = createWorkflowOrder('WORKFLOW-ELEVEN-FACTORY-IMAGES', [
        'factory_status' => 'None',
    ]);
    $this->patchJson(route('order-products.factory-drawing.update', $limitedItem), [
        'factory_drawing_images' => array_map(
            fn (int $index): UploadedFile => workflowImage("too-many-factory-image-{$index}.png"),
            range(1, 11),
        ),
    ])
        ->assertJsonValidationErrors(['factory_drawing_images'])
        ->assertJsonPath('errors.factory_drawing_images.0', 'Maksimal 10 foto PF.');

    expect($limitedItem->fresh()->factory_drawing_image_paths)->toBe([]);
});

test('PF photo uploads append to existing order and catalog photos', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $catalogMockupPath = 'catalog/mockups/pf-original.png';
    $product = Product::factory()->create([
        'factory_mockup' => $catalogMockupPath,
        'factory_sale_price' => 150000,
    ]);
    $existingPaths = [
        'orders/factory-drawings/pf-existing-one.png',
        'orders/factory-drawings/pf-existing-two.png',
    ];
    Storage::disk('public')->put($catalogMockupPath, 'catalog-original');
    Storage::disk('public')->put($existingPaths[0], 'existing-one');
    Storage::disk('public')->put($existingPaths[1], 'existing-two');

    [$order, $item] = createWorkflowOrder('WORKFLOW-APPEND-FACTORY-IMAGES', [
        'product_id' => $product->id,
        'factory_status' => 'Produksi',
        'factory_sale_price' => 150000,
        'factory_drawing_image' => $existingPaths[0],
        'factory_drawing_images' => $existingPaths,
    ]);
    $catalogFallbackItem = $order->items()->create([
        'product_id' => $product->id,
        'product' => 'Catalog Mockup Chair',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->patchJson(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_images' => [workflowImage('pf-appended.png')],
        ])
        ->assertOk()
        ->assertJsonCount(3, 'factory_drawing_urls')
        ->assertJsonCount(3, 'factory_drawing_delete_urls');

    $updatedPaths = $item->fresh()->factory_drawing_image_paths;
    expect(array_slice($updatedPaths, 0, 2))->toBe($existingPaths)
        ->and($updatedPaths)->toHaveCount(3)
        ->and($item->fresh()->factory_drawing_image)->toBe($existingPaths[0])
        ->and($product->fresh()->factory_mockup)->toBe($catalogMockupPath);
    Storage::disk('public')->assertExists([...$existingPaths, $catalogMockupPath, $updatedPaths[2]]);

    $this->patchJson(route('order-products.factory-drawing.update', $catalogFallbackItem), [
        'factory_drawing_images' => [workflowImage('pf-appended-to-catalog.png')],
    ])
        ->assertOk()
        ->assertJsonCount(2, 'factory_drawing_urls');

    $catalogFallbackPaths = $catalogFallbackItem->fresh()->factory_drawing_image_paths;
    expect($catalogFallbackPaths)->toHaveCount(2)
        ->and($catalogFallbackPaths[0])->not->toBe($catalogMockupPath)
        ->and($product->fresh()->factory_mockup)->toBe($catalogMockupPath);
    Storage::disk('public')->assertExists([...$catalogFallbackPaths, $catalogMockupPath]);
});

test('PF stock price updates synchronize the catalog and return the saved total', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $product = Product::factory()->create(['factory_sale_price' => 10000]);
    [, $item] = createWorkflowOrder('WORKFLOW-STOCK-PRICE', [
        'product_id' => $product->id,
        'product' => $product->name,
        'qty' => 3,
        'stock_factory_quantity' => 2,
        'source' => 'Stock',
        'status' => 'Distribusi',
        'factory_status' => 'None',
        'factory_sale_price' => 10000,
        'factory_drawing_image' => 'orders/factory-drawings/stock-price.png',
    ]);

    $this->actingAs($factoryAdmin)
        ->patchJson(route('order-products.factory-drawing.update', $item), [
            'factory_sale_price' => '30,000',
        ])
        ->assertOk()
        ->assertJsonPath('factory_sale_price_label', 'Rp 30.000')
        ->assertJsonPath('factory_total_price_label', 'Rp 60.000');

    $this->assertDatabaseHas('products', [
        'id' => $product->id,
        'factory_sale_price' => 30000,
    ]);
    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'factory_sale_price' => 30000,
    ]);
});

test('PF can add a work drawing while finishing before handover', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $product = Product::factory()->create();
    $oldDrawing = 'orders/factory-drawings/old-finishing-drawing.png';
    Storage::disk('public')->put($oldDrawing, 'old drawing');
    [, $item] = createWorkflowOrder('WORKFLOW-REPLACE-FINISHING-DRAWING', [
        'product_id' => $product->id,
        'factory_status' => 'Finishing',
        'status' => 'Dalam Perjalanan',
        'factory_sale_price' => 70000,
        'factory_drawing_image' => $oldDrawing,
    ]);

    $this->actingAs($factoryAdmin)
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => workflowImage('new-finishing-drawing.png'),
        ])
        ->assertRedirect();

    $item->refresh();
    expect($item->factory_drawing_image)->toBe($oldDrawing)
        ->and($item->factory_drawing_image_paths)->toHaveCount(2)
        ->and($item->fresh()->factory_status)->toBe('Finishing')
        ->and($item->fresh()->factory_handover_at)->toBeNull();
    Storage::disk('public')->assertExists($item->factory_drawing_image_paths[1]);
    Storage::disk('public')->assertExists($oldDrawing);
});

test('factory order detail reveals each later stage after the prior stage has progress', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    [$order, $item] = createWorkflowOrder('WORKFLOW-STAGE-PROGRESS', [
        'qty' => 100,
        'qty_completed' => 0,
        'factory_status' => 'Siap Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/stage-progress.png',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSee('data-factory-stage="production"', false)
        ->assertSee('0/100')
        ->assertDontSee('data-factory-stage="finishing"', false)
        ->assertDontSee('data-factory-stage="shipping"', false);

    $item->update([
        'qty_completed' => 20,
        'factory_status' => 'Produksi',
    ]);

    $this->get(route('orders.show', $order))
        ->assertSee('data-factory-stage="production"', false)
        ->assertSee('20/100')
        ->assertSee('data-factory-stage="finishing"', false)
        ->assertSee('0/20')
        ->assertDontSee('data-factory-stage="shipping"', false);

    $item->update([
        'factory_shipped_quantity' => 5,
        'borongan_finished_quantity' => 5,
        'factory_status' => 'Packing',
        'status' => 'Dalam Perjalanan',
    ]);

    $this->get(route('orders.show', $order))
        ->assertSee('data-factory-stage="finishing"', false)
        ->assertSee('5/20')
        ->assertSee('data-factory-stage="shipping"', false)
        ->assertSee('5/5');

    $salesAdmin = User::factory()->admin()->create();
    $this->actingAs($salesAdmin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Bagus',
            'quantity' => 5,
        ])
        ->assertRedirect();

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSee('data-factory-stage-count="finishing">5/20', false)
        ->assertSee('data-factory-stage-count="shipping">5/5', false);

    $this->actingAs($salesAdmin)
        ->get(route('orders.show', $order))
        ->assertDontSeeText('5/100 Selesai');
    $this->get(route('orders.edit', $order))
        ->assertSeeText('Sudah diterima bagus: 5 unit')
        ->assertSeeText('Belum diterima bagus: 95 unit');
});

test('partial factory shipping stays queued and PB can inspect every dispatched unit', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products', 'orders'],
    ]);
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-PARTIAL-FACTORY-SHIPPING', [
        'qty' => 2,
        'qty_completed' => 2,
        'borongan_finished_quantity' => 2,
        'packed_quantity' => 2,
        'factory_status' => 'Proses Kirim',
        'factory_sale_price' => 100000,
        'factory_drawing_image' => 'orders/factory-drawings/partial-factory-shipping.png',
        'status' => 'Proses Kirim',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertDontSeeText('Simpan hasil kirim')
        ->assertDontSeeText('Hasil pemeriksaan daftar kirim PF');

    $this->get(route('process-shipping.index'))
        ->assertSeeText('Siap Dikirim')
        ->assertSeeText($item->product)
        ->assertDontSeeText('Tugaskan Borongan')
        ->assertDontSee('<th>Karyawan</th>', false)
        ->assertSee('data-shipping-evidence-field hidden', false)
        ->assertSee('data-shipping-evidence-result', false);

    $this->post(route('order-products.factory-shipping-check.store', $item), [
        'result' => 'Bagus',
        'quantity' => 1,
    ])->assertRedirect();

    expect((int) $item->fresh()->packed_quantity)->toBe(1)
        ->and((int) $item->fresh()->factory_shipped_quantity)->toBe(1);

    $this->get(route('process-shipping.index'))
        ->assertSeeText($item->product)
        ->assertSeeText('Siap Dikirim')
        ->assertDontSeeText('Tugaskan Borongan');

    $this->post(route('order-products.factory-shipping-check.store', $item), [
        'result' => 'Rusak Kirim',
        'quantity' => 1,
        'evidence' => workflowImage('partial-shipping-damaged.png'),
    ])->assertRedirect();

    expect((int) $item->fresh()->packed_quantity)->toBe(0)
        ->and((int) $item->fresh()->factory_shipped_quantity)->toBe(2);

    $this->actingAs($salesAdmin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Bagus',
            'quantity' => 1,
        ])
        ->assertRedirect();

    $this->post(route('order-products.quality.store', $item), [
        'result' => 'Kurang',
        'quantity' => 1,
        'evidence' => workflowImage('partial-shipping-short.png'),
    ])->assertRedirect();

    expect($item->fresh()->status)->toBe('Ready')
        ->and((int) $item->fresh()->completed_quantity)->toBe(2)
        ->and((int) $item->fresh()->factory_shipped_quantity)->toBe(0);

    $this->get(route('orders.index', ['search' => $order->order_id]))
        ->assertSeeText('2/2 unit');
});

test('PF can dispatch units packed during finishing so PB can inspect the remaining quantity', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [, $item] = createWorkflowOrder('WORKFLOW-QC-REMAINING-SHIPMENT', [
        'product' => 'Nanas Chair',
        'qty' => 10,
        'qty_completed' => 10,
        'borongan_finished_quantity' => 10,
        'packed_quantity' => 1,
        'factory_shipped_quantity' => 2,
        'quality_good_quantity' => 2,
        'factory_sale_price' => 100000,
        'factory_drawing_image' => 'orders/factory-drawings/qc-remaining-shipment.png',
        'factory_handover_at' => now()->subDay(),
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Finishing',
    ]);

    $this->actingAs($salesAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Hasil pemeriksaan PB: 2/5 unit')
        ->assertSee('max="2"', false)
        ->assertSeeText('1 unit masih tercatat siap dikirim dari PF.');

    $this->actingAs($factoryAdmin)
        ->get(route('process-shipping.index'))
        ->assertSeeText($item->product)
        ->assertSeeText('Siap Dikirim')
        ->assertSeeText('Daftar kirim PF · 1 unit');

    $this->post(route('order-products.factory-shipping-check.store', $item), [
        'result' => 'Bagus',
        'quantity' => 1,
    ])->assertRedirect();

    $this->actingAs($salesAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Hasil pemeriksaan PB: 2/5 unit')
        ->assertSee('max="3"', false);

    $this->post(route('order-products.quality.store', $item), [
        'result' => 'Bagus',
        'quantity' => 3,
    ])->assertRedirect();

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'packed_quantity' => 0,
        'factory_shipped_quantity' => 0,
        'quality_good_quantity' => 5,
    ]);
});

test('PF product stays at the last unfinished finishing stage instead of displaying Packing', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [, $item] = createWorkflowOrder('WORKFLOW-MIXED-FINISHING-AND-SHIPPING', [
        'qty' => 10,
        'qty_completed' => 10,
        'borongan_finished_quantity' => 10,
        'packed_quantity' => 2,
        'factory_shipped_quantity' => 1,
        'factory_status' => 'Packing',
        'factory_sale_price' => 100000,
        'factory_drawing_image' => 'orders/factory-drawings/mixed-finishing.png',
        'status' => 'Dalam Perjalanan',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertOk()
        ->assertSeeText('Finishing')
        ->assertSeeText('Setel: 2/10')
        ->assertSeeText('Siap dikirim dari PF: 2 unit')
        ->assertSeeText('Dalam perjalanan / menunggu pemeriksaan PB: 1 unit')
        ->assertDontSeeText('Packing');

    $this->post(route('order-products.factory-shipping-check.store', $item), [
        'result' => 'Bagus',
        'quantity' => 1,
    ])->assertRedirect();

    expect($item->fresh()->factory_status)->toBe('Finishing')
        ->and((int) $item->fresh()->packed_quantity)->toBe(1)
        ->and((int) $item->fresh()->factory_shipped_quantity)->toBe(2);
});

test('PF uploads update the product catalog mockup without replacing PB mockups', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $product = Product::factory()->create([
        'name' => 'Workflow Chair',
        'mockup' => 'catalog/mockups/pb-chair.png',
        'mockups' => ['catalog/mockups/pb-chair.png'],
        'factory_mockup' => 'catalog/mockups/pf-chair-old.png',
    ]);
    Storage::disk('public')->put('catalog/mockups/pb-chair.png', 'PB mockup');
    Storage::disk('public')->put('catalog/mockups/pf-chair-old.png', 'Old PF mockup');
    [$order, $item] = createWorkflowOrder('WORKFLOW-CATALOG-MOCKUP', [
        'product_id' => $product->id,
    ]);

    $this->actingAs($factoryAdmin)
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => workflowImage('pf-chair.png'),
            'factory_sale_price' => '125,000',
        ])
        ->assertRedirect();

    $catalogProduct = $product->fresh();
    expect($catalogProduct->factory_mockup)->toStartWith('catalog/mockups/')
        ->and($catalogProduct->mockupPaths())->toBe(['catalog/mockups/pb-chair.png'])
        ->and($item->fresh()->factory_drawing_image)->toStartWith('orders/factory-drawings/');
    Storage::disk('public')->assertExists($catalogProduct->factory_mockup);
    Storage::disk('public')->assertExists('catalog/mockups/pf-chair-old.png');
    Storage::disk('public')->assertExists($item->fresh()->factory_drawing_image);

    $this->actingAs(User::factory()->admin()->create([
        'accessible_menus' => ['products'],
    ]))
        ->get(route('products.show', $catalogProduct))
        ->assertSeeText('Mockup PF (gambar kedua)')
        ->assertSee(asset('storage/'.$catalogProduct->factory_mockup), false);

    $this->actingAs($factoryAdmin)
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_sale_price' => '100,000',
        ])->assertRedirect();

    expect((float) $item->fresh()->factory_sale_price)->toBe(100000.0)
        ->and((float) $product->fresh()->factory_sale_price)->toBe(100000.0);

    $this->patch(route('order-products.factory-drawing.update', $item), [
        'factory_sale_price' => '150,000',
    ])->assertRedirect();

    expect((float) $item->fresh()->factory_sale_price)->toBe(150000.0)
        ->and((float) $product->fresh()->factory_sale_price)->toBe(150000.0);
});

test('new orders reuse both catalog mockups and the saved PF price', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $pbMockupPaths = [
        'catalog/mockups/pb-chair-front.png',
        'catalog/mockups/pb-chair-side.png',
    ];
    $pfMockupPath = 'catalog/mockups/pf-chair.png';
    foreach ([...$pbMockupPaths, $pfMockupPath] as $mockupPath) {
        Storage::disk('public')->put($mockupPath, 'catalog image');
    }

    $product = Product::factory()->create([
        'name' => 'Catalog Reuse Chair',
        'mockup' => $pbMockupPaths[0],
        'mockups' => $pbMockupPaths,
        'factory_mockup' => $pfMockupPath,
        'factory_sale_price' => 125000,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'WORKFLOW-CATALOG-REUSE',
            'guest_name' => 'Catalog Reuse Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'category_id' => $product->category_id,
                'dimensions' => '10x20x30',
                'qty' => 2,
                'price' => 250000,
                'source' => 'Order',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $item = Order::query()
        ->where('order_id', 'WORKFLOW-CATALOG-REUSE')
        ->firstOrFail()
        ->items()
        ->firstOrFail();

    expect($item->status)->toBe('Produksi')
        ->and($item->factory_status)->toBe('Siap Produksi')
        ->and((float) $item->factory_sale_price)->toBe(125000.0)
        ->and($item->status_evidence_images)->toHaveCount(2)
        ->and($item->factory_drawing_image)->toStartWith('orders/products/');

    foreach ($item->status_evidence_images as $mockupPath) {
        Storage::disk('public')->assertExists($mockupPath);
    }
    Storage::disk('public')->assertExists($item->factory_drawing_image);
});

test('PF reuses the catalog mockup when saving an existing order without uploading a drawing', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $catalogMockupPath = 'catalog/mockups/pf-chair.png';
    $product = Product::factory()->create([
        'name' => 'Workflow Chair',
        'factory_mockup' => $catalogMockupPath,
    ]);
    Storage::disk('public')->put($catalogMockupPath, 'PF mockup');
    [$order, $item] = createWorkflowOrder('WORKFLOW-REUSE-CATALOG-MOCKUP', [
        'product_id' => $product->id,
        'factory_status' => 'None',
    ]);

    $factoryQueue = $this->actingAs($factoryAdmin)->get(route('order-products.index'));
    $factoryQueue
        ->assertDontSeeText('Mockup PF dari katalog')
        ->assertDontSeeText('Simpan gambar PF')
        ->assertDontSeeText('Unggah gambar kerja');

    $this->from(route('order-products.index'))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_sale_price' => '150,000',
        ])
        ->assertRedirect(route('order-products.index'));

    $updatedItem = $item->fresh();
    expect($updatedItem->factory_drawing_image)->toStartWith('orders/factory-drawings/')
        ->and($updatedItem->factory_status)->toBe('Siap Produksi')
        ->and((float) $updatedItem->factory_sale_price)->toBe(150000.0);
    Storage::disk('public')->assertExists($updatedItem->factory_drawing_image);
    expect($product->fresh()->factory_mockup)->toBe($catalogMockupPath);
});

test('PF can save its sale price before a photo without starting production', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    $product = Product::factory()->create(['name' => 'Workflow Chair']);
    [$order, $item] = createWorkflowOrder('WORKFLOW-NO-CATALOG-MOCKUP', [
        'product_id' => $product->id,
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->from(route('order-products.index'))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_sale_price' => '150,000',
        ])
        ->assertRedirect(route('order-products.index'));

    expect($item->fresh()->factory_drawing_image)->toBeNull()
        ->and($item->fresh()->factory_status)->toBe('None')
        ->and((float) $item->fresh()->factory_sale_price)->toBe(150000.0);

    $orderDetail = $this->get(route('orders.show', $order));
    $orderDetail
        ->assertSeeText('New')
        ->assertSeeText('Harga /pcs')
        ->assertDontSeeText('Harga PF /pcs')
        ->assertSeeText('Total')
        ->assertSeeText('Rp 300.000');
    expect(preg_match('/<input\\s+id="factory-sale-price-'.$item->id.'"[^>]*>/', $orderDetail->getContent(), $salePriceInput))
        ->toBe(1);
    expect($salePriceInput[0])->not->toContain('required');

    $this->from(route('orders.show', $order))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => workflowImage('photo-after-price.png'),
        ])
        ->assertRedirect(route('orders.show', $order));

    expect($item->fresh()->factory_drawing_image)->not->toBeNull()
        ->and($item->fresh()->factory_status)->toBe('Siap Produksi')
        ->and((float) $item->fresh()->factory_sale_price)->toBe(150000.0);
});

test('PF order details allow mockup setup and products enter the queue after image and price are saved', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-DETAIL-FACTORY-SETUP', [
        'factory_status' => 'None',
        'status_image' => 'orders/status/pb-one.png',
        'status_images' => [
            'orders/status/pb-one.png',
            'orders/status/pb-two.png',
        ],
        'factory_drawing_image' => 'orders/factory-drawings/pf-one.png',
        'factory_drawing_images' => [
            'orders/factory-drawings/pf-one.png',
            'orders/factory-drawings/pf-two.png',
        ],
        'sku' => 'PF-CHAIR-001',
    ]);
    $catalogProduct = Product::factory()->create([
        'image' => 'catalog/products/pf-catalog-main.png',
        'factory_mockup' => 'catalog/mockups/pf-catalog.png',
    ]);
    $order->items()->create([
        'product_id' => $catalogProduct->id,
        'product' => $catalogProduct->name,
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'None',
    ]);
    Storage::disk('public')->put('orders/status/pb-one.png', 'pb-one');
    Storage::disk('public')->put('orders/status/pb-two.png', 'pb-two');
    Storage::disk('public')->put('orders/factory-drawings/pf-one.png', 'pf-one');
    Storage::disk('public')->put('orders/factory-drawings/pf-two.png', 'pf-two');
    Storage::disk('public')->put('catalog/products/pf-catalog-main.png', 'catalog-main');
    Storage::disk('public')->put('catalog/mockups/pf-catalog.png', 'catalog-pf');

    $response = $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSeeText('SKU: PF-CHAIR-001')
        ->assertSee('name="factory_drawing_images[]"', false)
        ->assertSeeText('Maks. 10 foto, 5 MB/foto')
        ->assertSeeText('Gambar lain PF')
        ->assertSeeText('New')
        ->assertDontSeeText('Edit foto')
        ->assertSeeText('Tambah foto')
        ->assertDontSeeText('Gambar 3 · Mockup PF')
        ->assertSee('data-factory-stage-label>New</span>', false)
        ->assertSee('data-order-product-main-image', false)
        ->assertSee('src="'.asset('storage/catalog/products/pf-catalog-main.png').'"', false)
        ->assertSee('data-pb-mockup-group', false)
        ->assertSee('data-factory-mockup-group', false)
        ->assertSee('data-additional-factory-mockup hidden', false)
        ->assertSeeInOrder([
            'data-pb-mockup-group',
            'Gambar 1 · Mockup PB',
            'data-pb-mockup-toggle',
            'data-additional-pb-mockup hidden',
            'data-factory-mockup-group',
            'Gambar 2 · Mockup PF',
            'data-factory-mockup-toggle',
            'data-additional-factory-mockup hidden',
        ], false)
        ->assertSee('id="factory-drawing-'.$item->id.'"', false)
        ->assertSee('name="factory_drawing_images[]"', false)
        ->assertSee('data-factory-work-gallery', false)
        ->assertSee('src="'.asset('storage/orders/factory-drawings/pf-one.png').'"', false)
        ->assertSee('data-factory-image-delete', false);

    $responseContent = $response->getContent();
    expect(substr_count($responseContent, 'src="'.asset('storage/orders/factory-drawings/pf-one.png').'"'))->toBe(2)
        ->and(substr_count($responseContent, 'src="'.asset('storage/catalog/mockups/pf-catalog.png').'"'))->toBe(2)
        ->and(substr_count($responseContent, 'data-factory-image-delete'))->toBe(3);

    $this->get(route('order-products.index'))
        ->assertDontSeeText($item->product);

    $this->patch(route('order-products.factory-drawing.update', $item), [
        'factory_drawing_image' => workflowImage('detail-factory-mockup.png'),
        'factory_sale_price' => '150,000',
    ])->assertRedirect();

    expect($item->fresh()->factory_status)->toBe('Siap Produksi')
        ->and((float) $item->fresh()->factory_sale_price)->toBe(150000.0);

    $this->get(route('order-products.index'))
        ->assertSeeText($item->product);
});

test('PF order details show main photos without exposing edit controls', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    $catalogImagePath = 'catalog/products/stock-chair.png';
    $stockProduct = Product::factory()->create([
        'image' => $catalogImagePath,
    ]);
    Storage::disk('public')->put($catalogImagePath, 'catalog image');
    [$stockOrder, $stockItem] = createWorkflowOrder('WORKFLOW-STOCK-MAIN-PHOTO', [
        'product_id' => $stockProduct->id,
        'product' => $stockProduct->name,
        'source' => 'Stock',
        'factory_status' => 'Produksi',
    ]);
    [$regularOrder, $regularItem] = createWorkflowOrder('WORKFLOW-MISSING-MAIN-PHOTO', [
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $stockOrder))
        ->assertSeeText($stockItem->product)
        ->assertSee('src="'.asset('storage/'.$catalogImagePath).'"', false)
        ->assertDontSeeText('Edit foto')
        ->assertDontSeeText('Tambah foto');
    $this->get(route('orders.show', $regularOrder))
        ->assertSeeText($regularItem->product)
        ->assertDontSeeText('Edit foto')
        ->assertDontSeeText('Tambah foto');
});

test('main photo updates are not available through the PF order endpoint', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    $existingImagePath = 'orders/products/existing-main-photo.png';
    [, $item] = createWorkflowOrder('WORKFLOW-LOCKED-MAIN-PHOTO', [
        'factory_status' => 'None',
        'image' => $existingImagePath,
    ]);
    Storage::disk('public')->put($existingImagePath, 'existing image');

    $this->actingAs($factoryAdmin)
        ->patch('/order-products/'.$item->id.'/main-image', [
            'image' => workflowImage('replacement-main-photo.png'),
        ])
        ->assertNotFound();

    expect($item->fresh()->image)->toBe($existingImagePath);
    Storage::disk('public')->assertExists($existingImagePath);
    expect(Storage::disk('public')->allFiles('orders/products'))->toBe([$existingImagePath]);
});

test('sales order receipts display main photos without offering photo edits', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $catalogImagePath = 'catalog/products/sales-main-photo.png';
    $product = Product::factory()->create([
        'image' => $catalogImagePath,
    ]);
    Storage::disk('public')->put($catalogImagePath, 'catalog image');
    [$order, $item] = createWorkflowOrder('WORKFLOW-MAIN-PHOTO-SALES', [
        'product_id' => $product->id,
        'factory_status' => 'None',
    ]);

    $this->actingAs($salesAdmin)
        ->get(route('orders.show', $order))
        ->assertSeeText($item->product)
        ->assertSee('src="'.asset('storage/'.$catalogImagePath).'"', false)
        ->assertDontSeeText('Edit foto')
        ->assertDontSeeText('Tambah foto');
});

test('sales users cannot edit a Stock item photo from an order', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $stockImagePath = 'orders/products/sales-stock-photo.png';
    [$order, $item] = createWorkflowOrder('WORKFLOW-MAIN-PHOTO-STOCK-DENIED', [
        'source' => 'Stock',
        'factory_status' => 'Produksi',
        'image' => $stockImagePath,
    ]);
    Storage::disk('public')->put($stockImagePath, 'stock image');

    $this->actingAs($salesAdmin)
        ->get(route('orders.show', $order))
        ->assertSee('src="'.asset('storage/'.$stockImagePath).'"', false)
        ->assertDontSeeText('Edit foto')
        ->assertDontSeeText('Tambah foto');

    $this->patch('/order-products/'.$item->id.'/main-image', [
        'image' => workflowImage('stock-main-photo-forbidden.png'),
    ])
        ->assertNotFound();

    expect($item->fresh()->image)->toBe($stockImagePath);
    Storage::disk('public')->assertExists($stockImagePath);
    expect(Storage::disk('public')->allFiles('orders/products'))->toBe([$stockImagePath]);
});

test('Factory finishing moves partial quantities to packing and quality checks finish the order', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products', 'orders'],
    ]);
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-FINISHING', [
        'qty_completed' => 2,
        'borongan_finished_quantity' => 2,
        'factory_status' => 'Finishing',
        'status' => 'Finishing',
        'factory_drawing_image' => 'orders/factory-drawings/chair.png',
    ]);
    Storage::disk('public')->put('orders/factory-drawings/chair.png', 'drawing');
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
    ]);

    $this->actingAs($factoryAdmin)
        ->post(route('admin.finishing-assignments.store'), [
            'employee_id' => $employee->id,
            'order_item_id' => $item->id,
            'target_quantity' => 2,
            'is_rework' => 0,
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'Tugas finishing Harian dimulai dan tidak menambah upah harian.');

    $assignment = FinishingAssignment::query()->firstOrFail();
    expect($assignment->started_at)->not->toBeNull();

    $this->patch(route('admin.finishing-assignments.complete', $assignment), [
        'quantity' => 1,
    ])->assertRedirect();

    expect((int) $item->fresh()->packed_quantity)->toBe(1)
        ->and($assignment->fresh()->completion_note)->toBeNull()
        ->and($assignment->fresh()->remaining_quantity)->toBe(1);

    $this->patch(route('admin.finishing-assignments.complete', $assignment), [
        'quantity' => 1,
        'note' => 'Sisa unit selesai',
    ])->assertRedirect();

    expect((int) $item->fresh()->packed_quantity)->toBe(2)
        ->and($assignment->fresh()->completed_at)->not->toBeNull()
        ->and($employee->attendances()->count())->toBe(0);

    $this->actingAs($factoryAdmin)
        ->post(route('order-products.factory-shipping-check.store', $item), [
            'result' => 'Bagus',
            'quantity' => 2,
        ])
        ->assertRedirect();

    $this->actingAs($salesAdmin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Bagus',
            'quantity' => 1,
            'note' => 'Lolos QC',
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Dalam Perjalanan')
        ->and((int) $item->fresh()->quality_good_quantity)->toBe(1)
        ->and((int) $item->fresh()->factory_shipped_quantity)->toBe(1)
        ->and((int) $item->fresh()->packed_quantity)->toBe(0);

    $this->post(route('order-products.quality.store', $item), [
        'result' => 'Bagus',
        'quantity' => 1,
        'note' => 'Lolos QC',
    ])->assertRedirect();

    expect($item->fresh()->status)->toBe('Ready')
        ->and($order->fresh()->status)->toBe('Selesai');
});

test('Harian completion stores quality per partial result without creating attendance pay', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-HARIAN-QUALITY', [
        'qty_completed' => 2,
        'borongan_finished_quantity' => 2,
        'factory_status' => 'Finishing',
        'factory_drawing_image' => 'orders/factory-drawings/harian-quality.png',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('name="quality_result"', false)
        ->assertSeeText('Kualitas hasil');

    $this->actingAs($factoryAdmin)
        ->post(route('admin.finishing-assignments.store'), [
            'employee_id' => $employee->id,
            'order_item_id' => $item->id,
            'target_quantity' => 2,
            'is_rework' => 0,
        ])->assertRedirect();

    $assignment = FinishingAssignment::query()->firstOrFail();
    createWorkflowOrder('WORKFLOW-HARIAN-AVAILABLE-SETEL', [
        'qty' => 1,
        'qty_completed' => 1,
        'borongan_finished_quantity' => 1,
        'factory_status' => 'Finishing',
    ]);

    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSeeInOrder([
            '+ Tugaskan setel',
            'List Setel',
        ], false);

    $this->patch(route('admin.finishing-assignments.complete', $assignment), [
        'quantity' => 1,
        'quality_result' => 'Rusak',
    ])->assertSessionHasErrors('quality_result');
    expect((int) $assignment->fresh()->completed_quantity)->toBe(0);

    $this->patch(route('admin.finishing-assignments.complete', $assignment), [
        'quantity' => 1,
        'quality_result' => 'Bagus',
    ])->assertRedirect();
    $this->assertDatabaseHas('finishing_assignments', [
        'id' => $assignment->id,
        'quality_good_quantity' => 1,
        'quality_less_quantity' => 0,
    ]);

    $this->patch(route('admin.finishing-assignments.complete', $assignment), [
        'quantity' => 1,
        'quality_result' => 'Kurang',
    ])->assertRedirect();

    $this->assertDatabaseHas('finishing_assignments', [
        'id' => $assignment->id,
        'completed_quantity' => 2,
        'quality_good_quantity' => 1,
        'quality_less_quantity' => 1,
    ]);
    expect($assignment->fresh()->completed_at)->not->toBeNull()
        ->and($employee->attendances()->count())->toBe(0);
});

test('cancelling an untouched Tukang task returns its units to ready production', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    $tukang = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-CANCEL-TUKANG', [
        'qty' => 4,
        'factory_status' => 'Produksi',
    ]);
    $assignment = PieceworkAssignment::create([
        'employee_id' => $tukang->id,
        'order_item_id' => $item->id,
        'assigned_by_id' => $factoryAdmin->id,
        'product_name' => $item->product,
        'target_quantity' => 2,
        'unit_price' => 25000,
        'target_deadline' => now()->addDay()->toDateString(),
    ]);

    $this->actingAs($factoryAdmin)
        ->post(route('admin.piecework-assignments.cancel-quantity', $assignment), [
            'quantity' => 2,
            'cancellation_reason' => 'kesalahan_input',
            'note' => 'Pekerjaan dibatalkan sebelum dimulai.',
        ])
        ->assertRedirect();

    expect($assignment->fresh()->cancelled_at)->not->toBeNull()
        ->and($item->fresh()->factory_status)->toBe('Siap Produksi')
        ->and($item->fresh()->factory_production_qty_remaining)->toBe(4)
        ->and($order->fresh()->status)->toBe('Proses Produksi');
});

test('Tukang production must be completed from an assigned task with a selected quality result', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    $tukang = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-TUKANG-QUALITY', [
        'qty' => 4,
        'factory_status' => 'Siap Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/tukang-quality.png',
        'factory_sale_price' => 50000,
    ]);
    $assignment = PieceworkAssignment::create([
        'employee_id' => $tukang->id,
        'assigned_by_id' => $factoryAdmin->id,
        'order_item_id' => $item->id,
        'product_name' => $item->product,
        'target_quantity' => 2,
        'unit_price' => 25000,
        'target_deadline' => now()->addDay()->toDateString(),
    ]);

    $this->actingAs($factoryAdmin)
        ->patch(route('admin.piecework-assignments.complete', $assignment), [
            'quantity' => 2,
        ])
        ->assertSessionHasErrors('quality_result');

    expect((int) $item->fresh()->qty_completed)->toBe(0);
    $this->assertDatabaseCount('piecework_items', 0);

    $this->from(route('orders.show', $order))
        ->patch(route('admin.piecework-assignments.complete', $assignment), [
            'quantity' => 2,
            'quality_result' => 'Kurang',
        ])->assertRedirect(route('orders.show', $order));

    $this->assertDatabaseHas('piecework_items', [
        'piecework_assignment_id' => $assignment->id,
        'order_item_id' => $item->id,
        'work_stage' => 'production',
        'quantity' => 2,
        'quality_result' => 'Kurang',
    ]);
    expect((int) $item->fresh()->qty_completed)->toBe(2);
});

test('damaged products enter PF Service and Harian can repair them without a PF drawing', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products', 'orders'],
    ]);
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-QC', [
        'qty_completed' => 2,
        'factory_shipped_quantity' => 2,
        'factory_status' => 'Packing',
        'status' => 'Dalam Perjalanan',
        'factory_sale_price' => 100000,
        'factory_handover_at' => now()->subDay(),
    ]);

    $this->actingAs($salesAdmin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Rusak',
            'quantity' => 1,
            'note' => 'Sambungan rusak',
            'evidence' => workflowImage('workflow-damaged.png'),
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Produksi')
        ->and($item->fresh()->factory_status)->toBe('Service')
        ->and($item->fresh()->factory_drawing_image)->toBeNull()
        ->and((int) $item->fresh()->quality_damaged_quantity)->toBe(1);
    expect($order->fresh()->status)->toBe('Proses Produksi');

    $factoryQueue = $this->actingAs($factoryAdmin)->get(route('order-products.index'));
    $factoryQueue
        ->assertSeeText('Service')
        ->assertDontSeeText('Gambar PF')
        ->assertDontSeeText('Simpan gambar PF')
        ->assertDontSee('name="factory_sale_price"', false)
        ->assertDontSeeText('Edit harga PF');

    $factoryOrderDetail = $this->get(route('orders.show', $order));
    $factoryOrderDetail
        ->assertSeeText('Service')
        ->assertSeeText('Tidak wajib untuk Service.')
        ->assertSeeText('List Produk')
        ->assertDontSeeText('List Produk Saya')
        ->assertSeeText('Progres')
        ->assertSeeText('Harga PF')
        ->assertDontSeeText('Produksi ulang:')
        ->assertSee('name="factory_sale_price"', false);
    expect(preg_match('/<input\s+id="factory-sale-price-'.$item->id.'"[^>]*>/', $factoryOrderDetail->getContent(), $salePriceInput))
        ->toBe(1);
    expect($salePriceInput[0])->toContain('value="100,000"');

    $this->from(route('orders.show', $order))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_sale_price' => '150,000',
        ])
        ->assertRedirect(route('orders.show', $order));

    expect($item->fresh()->factory_drawing_image)->toBeNull()
        ->and((float) $item->fresh()->factory_sale_price)->toBe(150000.0)
        ->and($item->fresh()->status)->toBe('Produksi')
        ->and($item->fresh()->factory_status)->toBe('Service');
    $this->assertDatabaseHas('order_events', [
        'order_id' => $order->id,
        'order_item_id' => $item->id,
        'type' => 'factory_sale_price_updated',
    ]);

    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
    ]);
    $this->actingAs($factoryAdmin)
        ->post(route('admin.finishing-assignments.store'), [
            'employee_id' => $employee->id,
            'order_item_id' => $item->id,
            'target_quantity' => 1,
            'is_rework' => 1,
        ])
        ->assertRedirect();

    $rework = FinishingAssignment::query()->firstOrFail();
    $this->patch(route('admin.finishing-assignments.complete', $rework), [
        'quantity' => 1,
        'note' => 'Perbaikan selesai',
    ])->assertRedirect();

    expect((int) $item->fresh()->quality_damaged_quantity)->toBe(0)
        ->and((int) $item->fresh()->packed_quantity)->toBe(1)
        ->and((int) $item->fresh()->factory_shipped_quantity)->toBe(1)
        ->and($item->fresh()->status)->toBe('Dalam Perjalanan')
        ->and($item->fresh()->factory_status)->toBe('Proses Kirim');

    $this->actingAs($factoryAdmin)
        ->post(route('order-products.factory-shipping-check.store', $item), [
            'result' => 'Bagus',
            'quantity' => 1,
        ])
        ->assertRedirect();

    $this->actingAs($salesAdmin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Bagus',
            'quantity' => 1,
        ])
        ->assertRedirect();

    $this->post(route('order-products.quality.store', $item), [
        'result' => 'Kurang',
        'quantity' => 1,
        'note' => 'Service Bali',
        'evidence' => workflowImage('workflow-short.png'),
    ])->assertRedirect();

    expect($item->fresh()->status)->toBe('Ready')
        ->and((int) $item->fresh()->quality_good_quantity)->toBe(1)
        ->and((int) $item->fresh()->quality_short_quantity)->toBe(1)
        ->and($order->fresh()->status)->toBe('Selesai');
});

test('PF can assign and produce remaining regular units while damaged units stay in Service', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products', 'orders'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-SERVICE-REMAINDER', [
        'qty' => 1000,
        'qty_completed' => 0,
        'quality_damaged_quantity' => 10,
        'factory_status' => 'Service',
        'factory_sale_price' => 100000,
        'factory_drawing_image' => 'orders/factory-drawings/service-remainder.png',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSeeText('Produksi 0/1000')
        ->assertSeeText('Service 0/10')
        ->assertSeeText('Perbaikan Harian · sisa 10');

    $this->post(route('order-items.piecework-assignments.store', $item), [
        'employee_id' => $employee->id,
        'target_quantity' => 990,
        'unit_price' => '25,000',
        'target_deadline' => now()->addDay()->toDateString(),
    ])->assertRedirect(route('orders.show', $order));

    $assignment = $item->pieceworkAssignments()->firstOrFail();
    expect($assignment->is_rework)->toBeFalse()
        ->and((int) $assignment->target_quantity)->toBe(990)
        ->and($item->fresh()->factory_status)->toBe('Service');

    $this->patch(route('admin.piecework-assignments.complete', $assignment), [
        'quantity' => 990,
        'quality_result' => 'Bagus',
    ])->assertRedirect();

    expect((int) $item->fresh()->qty_completed)->toBe(990)
        ->and((int) $item->fresh()->quality_damaged_quantity)->toBe(10)
        ->and($item->fresh()->factory_status)->toBe('Service');
    $this->assertDatabaseHas('piecework_items', [
        'piecework_assignment_id' => $assignment->id,
        'quantity' => 990,
    ]);

    $this->get(route('orders.show', $order))
        ->assertSeeText('Produksi 990/1000')
        ->assertSeeText('Service 0/10');
});

test('PF can assign unfinished regular units after PB returns damaged units to Service', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products', 'orders'],
    ]);
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-RETURNED-DAMAGE', [
        'qty' => 1000,
        'qty_completed' => 20,
        'factory_shipped_quantity' => 10,
        'factory_status' => 'Packing',
        'factory_sale_price' => 100000,
        'factory_drawing_image' => 'orders/factory-drawings/returned-damage.png',
        'factory_handover_at' => now()->subDay(),
        'status' => 'Dalam Perjalanan',
    ]);

    $this->actingAs($salesAdmin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Rusak',
            'quantity' => 10,
            'evidence' => workflowImage('returned-damage.png'),
        ])
        ->assertRedirect();

    expect($item->fresh()->factory_status)->toBe('Service')
        ->and((int) $item->fresh()->qty_completed)->toBe(10)
        ->and((int) $item->fresh()->factory_production_qty_remaining)->toBe(980);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSeeText('Perbaikan Harian · sisa 10');

    $this->post(route('order-items.piecework-assignments.store', $item), [
        'employee_id' => $employee->id,
        'target_quantity' => 980,
        'unit_price' => '25,000',
        'target_deadline' => now()->addDay()->toDateString(),
    ])->assertRedirect(route('orders.show', $order));

    expect((int) $item->pieceworkAssignments()->firstOrFail()->target_quantity)->toBe(980);
});

test('PF can continue regular production while earlier units are in transit', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products', 'orders'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    [$order, $item] = createWorkflowOrder('WORKFLOW-PARTIAL-SHIPMENT', [
        'qty' => 1000,
        'qty_completed' => 10,
        'quality_damaged_quantity' => 10,
        'factory_status' => 'Proses Kirim',
        'factory_sale_price' => 100000,
        'factory_drawing_image' => 'orders/factory-drawings/partial-shipment.png',
        'status' => 'Dalam Perjalanan',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSeeText('Service');

    $this->post(route('order-items.piecework-assignments.store', $item), [
        'employee_id' => $employee->id,
        'target_quantity' => 980,
        'unit_price' => '25,000',
        'target_deadline' => now()->addDay()->toDateString(),
    ])->assertRedirect(route('orders.show', $order));

    $assignment = $item->pieceworkAssignments()->firstOrFail();
    $this->patch(route('admin.piecework-assignments.complete', $assignment), [
        'quantity' => 980,
        'quality_result' => 'Bagus',
    ])->assertRedirect();

    expect((int) $item->fresh()->qty_completed)->toBe(990);
});

test('PF price editor displays whole rupiah values without decimal zeroes', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products', 'orders'],
    ]);
    [$order] = createWorkflowOrder('WORKFLOW-PF-WHOLE-PRICE', [
        'factory_status' => 'None',
        'factory_sale_price' => 20000,
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('orders.show', $order))
        ->assertSee('value="20,000"', false)
        ->assertDontSee('value="20,000.00"', false);
});

test('PB photo removal deletes one catalog image at a time and resets the item to New when empty', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $catalogImages = ['catalog/mockups/pb-one.png', 'catalog/mockups/pb-two.png'];
    $orderImages = ['orders/status/pb-one.png', 'orders/status/pb-two.png'];
    $product = Product::factory()->create([
        'mockup' => $catalogImages[0],
        'mockups' => $catalogImages,
    ]);
    Storage::disk('public')->put($catalogImages[0], 'image-one');
    Storage::disk('public')->put($catalogImages[1], 'image-two');
    Storage::disk('public')->put($orderImages[0], 'image-one');
    Storage::disk('public')->put($orderImages[1], 'image-two');
    [$order, $item] = createWorkflowOrder('WORKFLOW-PB-PHOTO-DELETE', [
        'product_id' => $product->id,
        'status_images' => $orderImages,
        'status_image' => $orderImages[0],
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->delete(route('order-products.images.destroy', [$item, 'pb', 0]))
        ->assertForbidden();

    $this->actingAs($salesAdmin)
        ->delete(route('order-products.images.destroy', [$item, 'pb', 0]))
        ->assertRedirect();

    expect($item->fresh()->status_evidence_images)->toBe([$orderImages[1]])
        ->and($item->fresh()->status)->toBe('Produksi')
        ->and($product->fresh()->mockupPaths())->toBe([$catalogImages[1]]);
    Storage::disk('public')->assertMissing([$catalogImages[0], $orderImages[0]]);
    Storage::disk('public')->assertExists([$catalogImages[1], $orderImages[1]]);

    $this->delete(route('order-products.images.destroy', [$item, 'pb', 0]))
        ->assertRedirect();

    expect($item->fresh()->status_evidence_images)->toBe([])
        ->and($item->fresh()->status)->toBe('None')
        ->and($item->fresh()->factory_status)->toBe('None')
        ->and($product->fresh()->mockupPaths())->toBe([]);
    Storage::disk('public')->assertMissing([$catalogImages[1], $orderImages[1]]);
    $this->assertDatabaseHas('orders', [
        'id' => $order->id,
        'status' => 'None',
    ]);
});

test('PB can add photos to an existing order item without changing its production status', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $catalogImage = 'catalog/mockups/pb-existing.png';
    $orderImage = 'orders/status/pb-existing.png';
    $product = Product::factory()->create([
        'mockup' => $catalogImage,
        'mockups' => [$catalogImage],
    ]);
    Storage::disk('public')->put($catalogImage, 'existing-pb-photo');
    Storage::disk('public')->put($orderImage, 'existing-pb-photo');
    [$order, $item] = createWorkflowOrder('WORKFLOW-PB-PHOTO-ADD', [
        'product_id' => $product->id,
        'status' => 'Produksi',
        'factory_status' => 'None',
        'status_image' => $orderImage,
        'status_images' => [$orderImage],
    ]);

    $this->actingAs($salesAdmin)
        ->get(route('orders.edit', $order))
        ->assertSee('action="'.route('order-products.pb-images.update', $item).'"', false)
        ->assertSee('name="pb_images[]"', false)
        ->assertSee('action="'.route('order-products.images.destroy', [$item, 'pb', 0]).'"', false)
        ->assertSee('src="'.asset('storage/'.$orderImage).'"', false)
        ->assertSeeText('Tambah foto PB');

    $this->patch(route('order-products.pb-images.update', $item), [
        'pb_images' => [workflowImage('pb-added.png')],
    ])->assertRedirect()
        ->assertSessionHas('success', 'Foto PB berhasil ditambahkan ke order dan katalog produk.');

    $updatedItem = $item->fresh();
    $updatedProduct = $product->fresh();
    $newOrderImage = array_values(array_diff($updatedItem->status_evidence_images, [$orderImage]))[0];
    $newCatalogImage = array_values(array_diff($updatedProduct->mockupPaths(), [$catalogImage]))[0];

    expect($updatedItem->status_evidence_images)->toHaveCount(2)
        ->and($updatedItem->status)->toBe('Produksi')
        ->and($updatedItem->factory_status)->toBe('None')
        ->and($updatedProduct->mockupPaths())->toHaveCount(2);
    Storage::disk('public')->assertExists([$orderImage, $catalogImage, $newOrderImage, $newCatalogImage]);
});

test('only sales users can add PB photos from order details', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders'],
    ]);
    [, $item] = createWorkflowOrder('WORKFLOW-PB-PHOTO-AUTHORIZATION');

    $this->actingAs($factoryAdmin)
        ->patch(route('order-products.pb-images.update', $item), [
            'pb_images' => [workflowImage('pb-forbidden.png')],
        ])
        ->assertForbidden();

    expect($item->fresh()->status_evidence_images)->toBe([]);
    expect(Storage::disk('public')->allFiles('orders/status'))->toBe([]);
});

test('PB photo uploads cannot exceed ten images per product', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $existingImages = array_map(
        fn (int $index): string => "orders/status/pb-existing-{$index}.png",
        range(1, 10),
    );
    foreach ($existingImages as $imagePath) {
        Storage::disk('public')->put($imagePath, 'existing-pb-photo');
    }
    [$order, $item] = createWorkflowOrder('WORKFLOW-PB-PHOTO-LIMIT', [
        'status_images' => $existingImages,
        'status_image' => $existingImages[0],
    ]);

    $this->actingAs($salesAdmin)
        ->patch(route('order-products.pb-images.update', $item), [
            'pb_images' => [workflowImage('pb-too-many.png')],
        ])
        ->assertSessionHasErrors('pb_images');

    expect($item->fresh()->status_evidence_images)->toBe($existingImages);
    expect(Storage::disk('public')->allFiles('orders/status'))->toHaveCount(10);
});

test('PF photo removal is PF-only and resets factory status to New', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    $catalogImage = 'catalog/mockups/factory.png';
    $orderImage = 'orders/factory-drawings/factory.png';
    $product = Product::factory()->create([
        'factory_mockup' => $catalogImage,
        'factory_sale_price' => 100000,
    ]);
    Storage::disk('public')->put($catalogImage, 'factory-image');
    Storage::disk('public')->put($orderImage, 'factory-image');
    [, $item] = createWorkflowOrder('WORKFLOW-PF-PHOTO-DELETE', [
        'product_id' => $product->id,
        'factory_status' => 'Siap Produksi',
        'factory_drawing_image' => $orderImage,
        'factory_sale_price' => 100000,
    ]);

    $this->actingAs($salesAdmin)
        ->delete(route('order-products.images.destroy', [$item, 'pf', 0]))
        ->assertForbidden();

    $this->actingAs($factoryAdmin)
        ->delete(route('order-products.images.destroy', [$item, 'pf', 0]))
        ->assertRedirect();

    expect($item->fresh()->factory_drawing_image)->toBeNull()
        ->and($item->fresh()->factory_status)->toBe('None')
        ->and($product->fresh()->factory_mockup)->toBeNull();
    Storage::disk('public')->assertMissing([$catalogImage, $orderImage]);
});

test('PB produk sampai hides work totals and hides QC evidence until a non-good result is selected', function () {
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [, $item] = createWorkflowOrder('WORKFLOW-PB-PRODUCTS-ARRIVED', [
        'qty' => 1,
        'qty_completed' => 1,
        'factory_shipped_quantity' => 1,
        'factory_status' => 'Packing',
        'status' => 'Dalam Perjalanan',
    ]);

    expect(User::menuOptionsForUnit(User::UNIT_BALI)['order_products'])->toBe('Produk Sampai');

    $this->actingAs($salesAdmin)
        ->get(route('order-products.index'))
        ->assertOk()
        ->assertSeeText('Produk Sampai')
        ->assertSeeText($item->product)
        ->assertDontSee('<th>Jumlah Order</th>', false)
        ->assertDontSee('<th>Sedang Dikerjakan</th>', false)
        ->assertDontSee('<th>Sudah Dikerjakan</th>', false)
        ->assertSee('data-quality-evidence-field hidden', false)
        ->assertSee('data-quality-evidence-result', false)
        ->assertSeeText('Bukti foto (wajib untuk Rusak/Kurang)');
});

test('PB customer shipping tracks partial shipments and includes existing Ready items', function () {
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [, $acceptedItem] = createWorkflowOrder('WORKFLOW-PB-CUSTOMER-SHIPPING', [
        'product' => 'Partially Accepted Chair',
        'qty' => 3,
        'qty_completed' => 3,
        'quality_good_quantity' => 2,
        'quality_short_quantity' => 1,
        'factory_status' => 'Ready',
        'status' => 'Ready',
    ]);
    [, $legacyReadyItem] = createWorkflowOrder('WORKFLOW-PB-LEGACY-READY', [
        'product' => 'Legacy Ready Table',
        'qty' => 2,
        'qty_completed' => 2,
        'factory_status' => 'Ready',
        'status' => 'Ready',
    ]);

    $this->actingAs($salesAdmin)
        ->get(route('customer-shipping.index'))
        ->assertOk()
        ->assertSeeText('Proses Kirim')
        ->assertSeeText($acceptedItem->product)
        ->assertSeeText($legacyReadyItem->product)
        ->assertSeeText('Siap dikirim ke tamu · 2 unit')
        ->assertSeeText('Sudah dikirim: 0 unit')
        ->assertDontSee('<th>Jumlah Order</th>', false)
        ->assertDontSee('<th>Sedang Dikerjakan</th>', false)
        ->assertDontSee('<th>Sudah Dikerjakan</th>', false);

    $this->from(route('customer-shipping.index'))
        ->post(route('order-products.customer-shipping.store', $acceptedItem), [
            'quantity' => 3,
        ])
        ->assertRedirect(route('customer-shipping.index'))
        ->assertSessionHasErrors('quantity');

    expect((int) $acceptedItem->fresh()->customer_shipped_quantity)->toBe(0);

    $this->post(route('order-products.customer-shipping.store', $acceptedItem), [
        'quantity' => 1,
    ])->assertRedirect();

    expect((int) $acceptedItem->fresh()->customer_shipped_quantity)->toBe(1)
        ->and($acceptedItem->fresh()->customer_shipping_available_quantity)->toBe(1);

    $this->post(route('order-products.customer-shipping.store', $acceptedItem), [
        'quantity' => 1,
    ])->assertRedirect();

    $this->get(route('customer-shipping.index'))
        ->assertDontSeeText($acceptedItem->product)
        ->assertSeeText($legacyReadyItem->product);

    $this->post(route('order-products.customer-shipping.store', $legacyReadyItem), [
        'quantity' => 2,
    ])->assertRedirect();

    expect((int) $legacyReadyItem->fresh()->customer_shipped_quantity)->toBe(2);
    $this->assertDatabaseHas('order_events', [
        'order_item_id' => $acceptedItem->id,
        'type' => 'customer_shipped',
        'quantity' => 1,
    ]);

    $this->get(route('customer-shipping.index'))
        ->assertDontSeeText($acceptedItem->product)
        ->assertDontSeeText($legacyReadyItem->product)
        ->assertSeeText('Tidak ada produk pada tahap ini.');
});

test('PB customer shipping routes are forbidden to factory users', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [, $item] = createWorkflowOrder('WORKFLOW-PB-CUSTOMER-SHIPPING-AUTH', [
        'qty' => 1,
        'qty_completed' => 1,
        'quality_good_quantity' => 1,
        'status' => 'Ready',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('customer-shipping.index'))
        ->assertForbidden();

    $this->post(route('order-products.customer-shipping.store', $item), [
        'quantity' => 1,
    ])->assertForbidden();

    expect((int) $item->fresh()->customer_shipped_quantity)->toBe(0);
});

test('PF cannot send products to PB by changing status in Produk Orderan', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products'],
    ]);
    [, $item] = createWorkflowOrder('WORKFLOW-PF-DISPATCH-THROUGH-SHIPPING-ONLY', [
        'qty' => 1,
        'factory_status' => 'Produksi',
        'factory_sale_price' => 100000,
        'factory_drawing_image' => 'orders/factory-drawings/dispatch-only.png',
        'status' => 'Produksi',
    ]);

    $this->actingAs($factoryAdmin)
        ->from(route('order-products.index'))
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => ['status' => 'Proses Kirim'],
            ],
        ])
        ->assertRedirect(route('order-products.index'))
        ->assertSessionHasErrors("items.{$item->id}.status");

    expect($item->fresh()->factory_status)->toBe('Produksi')
        ->and((int) $item->fresh()->packed_quantity)->toBe(0)
        ->and((int) $item->fresh()->factory_shipped_quantity)->toBe(0);

    $this->get(route('process-shipping.index'))
        ->assertDontSeeText($item->product);
});
