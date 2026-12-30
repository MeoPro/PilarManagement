<?php

use App\Models\Employee;
use App\Models\FinishingAssignment;
use App\Models\Guest;
use App\Models\Order;
use App\Models\OrderComment;
use App\Models\PieceworkAssignment;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\Subcontractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('order forms group product fields in the requested columns', function () {
    $admin = User::factory()->admin()->create();
    $order = Order::create([
        'order_id' => 'ORDER-FORM-COLUMN-LAYOUT',
        'guest_name' => 'Order Form Layout Guest',
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'paid_amount' => 10000,
        'total_order' => 10000,
        'status' => 'None',
    ]);
    $order->items()->create([
        'product' => 'Order Form Layout Chair',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'None',
        'factory_status' => 'None',
    ]);

    $this->actingAs($admin)
        ->get(route('orders.create'))
        ->assertSeeInOrder([
            '<th>Produk</th>',
            '<th>Kategori</th>',
            '<th>Ukuran / Warna</th>',
            '<th>Harga / Qty</th>',
            '<th>Sumber</th>',
            '<th>Status</th>',
            '<th>Gambar</th>',
            '<th>Aksi</th>',
        ], false)
        ->assertSeeInOrder([
            'name="items[${productIndex}][product]"',
            'name="items[${productIndex}][sku]"',
            'name="items[${productIndex}][dimensions]"',
            'name="items[${productIndex}][color]"',
            'name="items[${productIndex}][price]"',
            'name="items[${productIndex}][qty]"',
        ], false)
        ->assertSee('data-clear-zero-on-focus', false)
        ->assertDontSee('name="items[${productIndex}][status_images][]"', false)
        ->assertSeeText('Foto dapat ditambahkan setelah order disimpan melalui detail order.')
        ->assertSee('placeholder="Nama produk"', false)
        ->assertSee('placeholder="Kategori"', false)
        ->assertSee('placeholder="Warna"', false)
        ->assertSee('order-category-add-button', false)
        ->assertDontSee('order-edit-status-upload', false);

    $this->get(route('orders.edit', $order))
        ->assertSeeInOrder([
            '<th>Produk</th>',
            '<th>Kategori</th>',
            '<th>Ukuran / Warna</th>',
            '<th>Harga / Qty</th>',
            '<th>Sumber</th>',
            '<th>Status</th>',
            '<th>Gambar</th>',
            '<th>Aksi</th>',
        ], false)
        ->assertSeeInOrder([
            'name="items[0][product]"',
            'name="items[0][sku]"',
            'name="items[0][dimensions]"',
            'name="items[0][color]"',
            'name="items[0][price]"',
            'name="items[0][qty]"',
        ], false)
        ->assertSee('name="items[${productIndex}][status_images][]"', false)
        ->assertSee('Maks. 10 Foto')
        ->assertSee('placeholder="Nama produk"', false)
        ->assertSee('placeholder="Kategori"', false)
        ->assertSee('placeholder="Warna"', false)
        ->assertSee('order-category-add-button', false)
        ->assertSee('order-form-image-cell', false)
        ->assertSee('Choose File')
        ->assertSee('Maks. 10 Foto');
});

test('order forms keep the price blank for catalog products without a price', function () {
    $admin = User::factory()->admin()->create();
    Product::factory()->create([
        'name' => 'Product Without Catalog Price',
        'price' => null,
    ]);

    $this->actingAs($admin)
        ->get(route('orders.create'))
        ->assertSee('"name":"Product Without Catalog Price"', false)
        ->assertSee('"price":null', false);
});

function stockProductImage(string $filename): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $filename,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'),
    );
}

test('Factory users cannot bypass production workflow through legacy status endpoints', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'Automatic Order Status Guest']);
    $order = Order::create([
        'order_id' => 'AUTOMATIC-ORDER-STATUS',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 20000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Chair',
        'qty' => 2,
        'qty_completed' => 0,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($factoryAdmin)
        ->patch(route('orders.production.update', $order), [
            'items' => [[
                'id' => $item->id,
                'status' => 'None',
            ]],
        ])
        ->assertForbidden();

    $this->patch(route('order-products.update', $item), [
        'items' => [
            $item->id => ['status' => 'Produksi', 'qty_completed' => 2],
        ],
    ])->assertSessionHasErrors("items.{$item->id}.qty_completed");

    $this->assertDatabaseHas('orders', [
        'id' => $order->id,
        'status' => 'Proses Produksi',
    ]);
    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'qty_completed' => 0,
    ]);
});

test('order detail requires a new status photo and saves it without replacing the product image', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Status Photo Guest']);
    $order = Order::create([
        'order_id' => 'STATUS-PHOTO-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 10000,
        'paid_amount' => 1000,
        'status' => 'None',
    ]);
    $catalogProduct = Product::factory()->create([
        'name' => 'Status Photo Chair',
        'mockup' => 'catalog/mockups/status-photo-chair.png',
    ]);
    $item = $order->items()->create([
        'product' => 'Status Photo Chair',
        'product_id' => $catalogProduct->id,
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'None',
        'image' => 'orders/products/product.jpg',
    ]);

    $this->actingAs($salesAdmin)
        ->get(route('orders.edit', $order))
        ->assertSee('name="items[0][status_images][]"', false)
        ->assertSee('multiple', false);

    $this->from(route('orders.edit', $order))
        ->patch(route('orders.production.update', $order), [
            'items' => [['id' => $item->id, 'status' => 'Produksi']],
        ])
        ->assertSessionHasErrors('items.0.status_images');

    expect($item->fresh()->status)->toBe('None');

    $this->from(route('orders.edit', $order))
        ->patch(route('orders.production.update', $order), [
            'items' => [[
                'id' => $item->id,
                'status' => 'Produksi',
                'status_images' => [
                    UploadedFile::fake()->create('production-one.jpg', 100, 'image/jpeg'),
                    UploadedFile::fake()->create('production-two.jpg', 100, 'image/jpeg'),
                ],
            ]],
        ])
        ->assertRedirect(route('orders.edit', $order));

    expect($item->fresh()->image)->toBe('orders/products/product.jpg')
        ->and($item->fresh()->status_evidence_images)->toHaveCount(2);
    foreach ($item->fresh()->status_evidence_images as $statusImage) {
        Storage::disk('public')->assertExists($statusImage);
    }
    $this->actingAs($salesAdmin)
        ->get(route('orders.edit', $order))
        ->assertDontSee('alt="Foto order Status Photo Chair"', false)
        ->assertSee('alt="Foto produk Status Photo Chair"', false)
        ->assertSee('alt="Foto PB 1 Status Photo Chair"', false)
        ->assertSee('alt="Gambar 1 · Mockup PB Status Photo Chair"', false)
        ->assertSee(asset('storage/orders/products/product.jpg'), false)
        ->assertSee('aria-label="Hapus foto PB 1 Status Photo Chair"', false);
});

test('owner in factory context sees PB and PF prices together on order details', function () {
    $owner = User::factory()->owner()->create();
    $guest = Guest::create(['name' => 'Factory Price Summary Guest']);
    $order = Order::create([
        'order_id' => 'FACTORY-PRICE-SUMMARY',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 20000,
        'status' => 'Proses Produksi',
    ]);
    $order->items()->create([
        'product' => 'Factory Price Summary Chair',
        'qty' => 2,
        'price' => 10000,
        'factory_sale_price' => 12000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/summary.png',
    ]);

    $this->actingAs($owner)
        ->withSession(['active_business_unit' => User::UNIT_FACTORY])
        ->get(route('orders.show', $order))
        ->assertOk()
        ->assertSee('Harga PB /pcs')
        ->assertSee('Total PB')
        ->assertSee('Harga PF /pcs')
        ->assertSee('Total PF')
        ->assertSeeText('Rp 10,000')
        ->assertSeeText('Rp 20,000')
        ->assertSeeText('Rp 12.000')
        ->assertSeeText('Rp 24.000');
});

test('factory sale price can be saved before a required work drawing', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'Queue Status Photo Guest']);
    $order = Order::create([
        'order_id' => 'QUEUE-STATUS-PHOTO-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Queue Status Photo Chair',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->from(route('order-products.index'))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_sale_price' => '10,000',
        ])
        ->assertRedirect(route('order-products.index'));

    expect($item->fresh()->factory_drawing_image)->toBeNull()
        ->and($item->fresh()->factory_status)->toBe('None')
        ->and((float) $item->fresh()->factory_sale_price)->toBe(10000.0);
    $this->assertDatabaseHas('order_events', [
        'order_id' => $order->id,
        'type' => 'factory_sale_price_updated',
    ]);
});

test('production update stores multiple status evidence photos', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'MULTIPLE-STATUS-PHOTOS',
            'guest_name' => 'Multiple Status Photos Guest',
            'guest_source' => 'Website',
            'order_type' => 'Bali',
            'status' => 'None',
            'paid_amount' => '2,000',
            'items' => [[
                'product' => 'Multiple Status Photos Chair',
                'dimensions' => '100x50x40',
                'qty' => 2,
                'price' => '10000',
                'source' => 'Order',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $order = Order::query()
        ->where('order_id', 'MULTIPLE-STATUS-PHOTOS')
        ->firstOrFail();
    $item = $order->items()->firstOrFail();

    $this->from(route('orders.index'))
        ->patch(route('orders.production.update', $order), [
            'items' => [[
                'id' => $item->id,
                'status' => 'Produksi',
                'status_images' => [
                    UploadedFile::fake()->create('status-one.jpg', 100, 'image/jpeg'),
                    UploadedFile::fake()->create('status-two.jpg', 100, 'image/jpeg'),
                ],
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $item->refresh();

    expect($item->status_evidence_images)->toHaveCount(2);
    foreach ($item->status_evidence_images as $statusImage) {
        Storage::disk('public')->assertExists($statusImage);
    }
});

test('new products added to an order can upload mockups before they are saved', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'New Order Item Guest']);
    $order = Order::create([
        'order_id' => 'NEW-ORDER-ITEM',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'total_order' => 10000,
        'status' => 'None',
    ]);
    $existingItem = $order->items()->create([
        'product' => 'Existing Chair',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'None',
        'factory_status' => 'None',
    ]);

    $this->actingAs($admin)
        ->get(route('orders.edit', $order))
        ->assertSee('name="items[${productIndex}][source]"', false)
        ->assertSee('name="items[${productIndex}][sku]"', false)
        ->assertSee('class="order-product-sku-input"', false)
        ->assertSee('<option value="Stock">Stock</option>', false)
        ->assertSee('name="items[${productIndex}][status]" value="None"', false)
        ->assertSee('name="items[${productIndex}][status_images][]"', false)
        ->assertSee('multiple', false)
        ->assertSee('Choose File')
        ->assertSee('Maks. 10 Foto');

    $existingProduct = [
        'id' => $existingItem->id,
        'product' => 'Existing Chair',
        'dimensions' => '10x10x10',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'None',
    ];
    $newProduct = [
        'product' => 'New Chair',
        'dimensions' => '10x10x10',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'status_images' => [
            UploadedFile::fake()->create('new-chair-mockup.jpg', 100, 'image/jpeg'),
        ],
    ];
    $payload = [
        'order_id' => $order->order_id,
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'paid_amount' => 0,
    ];

    $this->from(route('orders.edit', $order))
        ->put(route('orders.update', $order), $payload + [
            'items' => [$existingProduct, $newProduct],
        ])
        ->assertSessionHasErrors('items.1.status');

    $this->assertDatabaseCount('order_items', 1);

    $newProduct['status'] = 'None';
    $this->put(route('orders.update', $order), $payload + [
        'items' => [$existingProduct, $newProduct],
    ])->assertRedirect(route('orders.index'));

    $savedItem = $order->items()->where('product', 'New Chair')->firstOrFail();
    expect($savedItem->status)->toBe('Produksi')
        ->and($savedItem->dimensions)->toBe('10x10x10')
        ->and($savedItem->product_id)->not->toBeNull()
        ->and($savedItem->status_evidence_images)->toHaveCount(1);
    Storage::disk('public')->assertExists($savedItem->status_evidence_images[0]);

    $this->get(route('orders.edit', $order))
        ->assertSee('value="10x10x10"', false);

    $this->assertDatabaseHas('products', [
        'id' => $savedItem->product_id,
        'name' => 'New Chair',
        'dimensions' => '10x10x10',
    ]);
});

test('new order photos can be added from the order detail page', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'NEW-ORDER-WITH-MOCKUP',
            'guest_name' => 'New Order Mockup Guest',
            'guest_source' => 'Website',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => 'New Order Mockup Chair',
                'dimensions' => '100x50x40',
                'qty' => 1,
                'price' => 10000,
                'source' => 'Order',
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $order = Order::query()->where('order_id', 'NEW-ORDER-WITH-MOCKUP')->firstOrFail();
    $item = $order->items()->firstOrFail();
    expect($item->status)->toBe('None')
        ->and($item->status_evidence_images)->toBe([]);

    $this->put(route('orders.update', $order), [
        'order_id' => $order->order_id,
        'guest_name' => $order->guest_name,
        'guest_source' => $order->guest_source,
        'order_type' => $order->order_type,
        'paid_amount' => 0,
        'items' => [[
            'id' => $item->id,
            'product' => $item->product,
            'product_id' => $item->product_id,
            'dimensions' => $item->dimensions,
            'qty' => $item->qty,
            'price' => $item->price,
            'source' => $item->source,
            'status' => 'None',
            'status_images' => [
                UploadedFile::fake()->create('order-mockup-one.jpg', 100, 'image/jpeg'),
                UploadedFile::fake()->create('order-mockup-two.jpg', 100, 'image/jpeg'),
            ],
        ]],
    ])->assertRedirect(route('orders.index'));

    $item = $item->fresh();
    expect($item->status)->toBe('Produksi')
        ->and($item->factory_status)->toBe('None')
        ->and($item->status_evidence_images)->toHaveCount(2);
    foreach ($item->status_evidence_images as $statusImage) {
        Storage::disk('public')->assertExists($statusImage);
    }
});

test('Factory product queue requires the second work drawing uploaded from order details', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders', 'order_products'],
    ]);
    $guest = Guest::create(['name' => 'Product Progress Guest']);
    $order = Order::create([
        'order_id' => 'PRODUCT-PROGRESS-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Dining Chair',
        'qty' => 10,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertDontSeeText('Dining Chair')
        ->assertDontSeeText('New')
        ->assertDontSeeText('Unggah gambar kerja')
        ->assertDontSeeText('Lihat gambar kerja');

    $this->get(route('orders.show', $order))
        ->assertSeeText('New')
        ->assertSeeText('Pilih foto')
        ->assertSee('name="factory_drawing_images[]"', false)
        ->assertSee('name="factory_sale_price"', false);

    $this->from(route('orders.show', $order))
        ->patch(route('order-products.factory-drawing.update', $item), [
            'factory_drawing_image' => UploadedFile::fake()->create('factory-drawing.jpg', 100, 'image/jpeg'),
            'factory_sale_price' => '10,000',
        ])
        ->assertRedirect(route('orders.show', $order));

    $this->get(route('order-products.index'))
        ->assertSeeText('Dining Chair')
        ->assertSeeText('Save')
        ->assertDontSeeText('Lihat gambar kerja')
        ->assertDontSeeText('Ganti gambar kerja')
        ->assertDontSeeText('Harga jual ke PB:')
        ->assertDontSeeText('Total harga PF:')
        ->assertSee('id="update-order-product-'.$item->id.'"', false);

    $this->get(route('orders.show', $order))
        ->assertSeeText('Tambah foto');
});

test('Factory product queue assigns Tukang to the remaining production quantity with PF drawing and price', function () {
    $this->travelTo('2026-11-16 08:15:00');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders', 'order_products'],
    ]);
    $employee = Employee::factory()->create([
        'full_name' => 'Factory Tukang Assignment Worker',
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    $guest = Guest::create(['name' => 'Tukang Assignment Guest']);
    $order = Order::create([
        'order_id' => 'TUKANG-ASSIGNMENT-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 10000,
        'factory_deadline' => '2026-11-23',
        'status' => 'Proses Produksi',
    ]);
    $readyItem = $order->items()->create([
        'product' => 'Tukang Ready Chair',
        'qty' => 4,
        'price' => 2500,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Siap Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/tukang-ready.png',
        'factory_sale_price' => 25000,
    ]);
    $order->items()->create([
        'product' => 'Tukang New Chair',
        'qty' => 4,
        'price' => 2500,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'None',
        'factory_drawing_image' => 'orders/factory-drawings/tukang-new.png',
        'factory_sale_price' => 5000,
    ]);
    $order->items()->create([
        'product' => 'Tukang Missing Drawing Chair',
        'qty' => 4,
        'price' => 2500,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Siap Produksi',
        'factory_sale_price' => 5000,
    ]);
    $order->items()->create([
        'product' => 'Tukang Missing Price Chair',
        'qty' => 4,
        'price' => 2500,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Siap Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/tukang-no-price.png',
    ]);
    $startedItem = $order->items()->create([
        'product' => 'Tukang Started Chair',
        'qty' => 4,
        'qty_completed' => 1,
        'price' => 2500,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/tukang-started.png',
        'factory_sale_price' => 25000,
    ]);

    $response = $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'));

    $response
        ->assertSeeText('Tukang Ready Chair')
        ->assertSeeText('Tukang Started Chair')
        ->assertDontSeeText('Tukang New Chair')
        ->assertDontSeeText('Tukang Missing Drawing Chair')
        ->assertDontSeeText('Tukang Missing Price Chair')
        ->assertDontSeeText('Sedang Dikerjakan')
        ->assertDontSeeText('Belum Dikerjakan')
        ->assertSeeText('Tugaskan Tukang')
        ->assertSeeText('Tarif Tukang per unit');
    expect(substr_count($response->getContent(), 'Tugaskan Tukang'))->toBe(2);

    $this->from(route('order-products.index'))
        ->post(route('order-items.piecework-assignments.store', $readyItem), [
            'employee_id' => $employee->id,
            'target_quantity' => 2,
            'unit_price' => '25,000',
            'target_deadline' => '2026-11-23',
        ])
        ->assertRedirect(route('order-products.index'))
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('piecework_assignments', [
        'order_item_id' => $readyItem->id,
        'employee_id' => $employee->id,
        'target_quantity' => 2,
        'unit_price' => 25000,
        'target_deadline' => '2026-11-23 00:00:00',
    ]);
    expect($readyItem->fresh()->status)->toBe('Produksi')
        ->and($readyItem->fresh()->factory_status)->toBe('Produksi')
        ->and($order->fresh()->status)->toBe('Produksi');
    expect(PieceworkAssignment::query()->count())->toBe(1);

    $this->from(route('order-products.index'))
        ->post(route('order-items.piecework-assignments.store', $startedItem), [
            'employee_id' => $employee->id,
            'target_quantity' => 1,
            'unit_price' => 25000,
            'target_deadline' => '2026-11-23',
        ])
        ->assertRedirect(route('order-products.index'));
    $this->assertDatabaseHas('piecework_assignments', [
        'order_item_id' => $startedItem->id,
        'employee_id' => $employee->id,
        'target_quantity' => 1,
    ]);
    expect(PieceworkAssignment::query()->count())->toBe(2);
});

test('Factory queue assigns Borongan finishing and records output against the assignment', function () {
    $this->travelTo('2026-11-16 08:15:00');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Borongan',
    ]);
    $dailyEmployee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
    ]);
    $guest = Guest::create(['name' => 'Borongan Assignment Guest']);
    $order = Order::create([
        'order_id' => 'BORONGAN-ASSIGNMENT-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Borongan Finishing Chair',
        'qty' => 10,
        'qty_completed' => 5,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/borongan-assignment.png',
        'factory_sale_price' => 20000,
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Produksi: 5/10')
        ->assertSeeText('Finishing: 0/5')
        ->assertSeeText('Tugaskan Borongan');

    $this->post(route('order-items.piecework-assignments.store', $item), [
        'employee_id' => $employee->id,
        'work_type' => 'Borongan',
        'target_quantity' => 5,
        'unit_price' => '25,000',
        'target_deadline' => '2026-11-20',
    ])->assertRedirect(route('order-products.index'));

    $assignment = PieceworkAssignment::query()->firstOrFail();
    $attendanceResponse = $this->get(route('admin.attendance.index', [
        'work_type' => 'Borongan',
        'employee_id' => $employee->id,
    ]));
    $attendanceResponse
        ->assertSeeText('List Finishing Borongan (1)')
        ->assertDontSeeText('Tugas aktif')
        ->assertDontSeeText('tanpa penugasan');
    expect(preg_match(
        '/<td>\s*<a\b[^>]*>\s*<strong>'.preg_quote($employee->full_name, '/').'<\/strong>\s*<\/a>(?:(?!<\/td>).)*List Finishing Borongan/s',
        $attendanceResponse->getContent(),
    ))->toBe(1);

    $this->post(route('admin.employees.piecework-production.store', $employee), [
        'piecework_items' => [[
            'assignment_id' => $assignment->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'product_name' => $item->product,
            'quantity' => 2,
            'unit_price' => '1',
            'target_deadline' => '2026-11-20',
        ]],
    ])->assertRedirect(route('admin.attendance.index', ['work_type' => 'Borongan']));

    $this->assertDatabaseHas('piecework_items', [
        'piecework_assignment_id' => $assignment->id,
        'order_item_id' => $item->id,
        'quantity' => 2,
        'unit_price' => 25000,
        'line_total' => 50000,
    ]);
    expect((int) $item->fresh()->borongan_finished_quantity)->toBe(2);

    $this->get(route('order-products.index'))
        ->assertSeeText('Finishing: 2/5')
        ->assertSeeText('Tugaskan Harian')
        ->assertSeeText('Jumlah setel');

    $this->get(route('admin.attendance.index', [
        'work_type' => 'Harian',
        'employee_id' => $dailyEmployee->id,
    ]))
        ->assertSeeText('Borongan Finishing Chair · Finishing (2 unit)')
        ->assertDontSeeText('Rusak / Service')
        ->assertDontSeeText('rusak 0');

    $this->post(route('admin.finishing-assignments.store'), [
        'employee_id' => $dailyEmployee->id,
        'order_item_id' => $item->id,
        'target_quantity' => 2,
        'is_rework' => 0,
    ])->assertRedirect();

    $attendanceResponse = $this->get(route('admin.attendance.index', [
        'work_type' => 'Harian',
        'employee_id' => $dailyEmployee->id,
    ]))->assertSeeText('List Setel (1)');
    expect(preg_match(
        '/<td>\s*<a\b[^>]*>\s*<strong>'.preg_quote($dailyEmployee->full_name, '/').'<\/strong>\s*<\/a>(?:(?!<\/td>).)*List Setel/s',
        $attendanceResponse->getContent(),
    ))->toBe(1);
});

test('SPK remains in production while another product is still awaiting production', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    $dailyEmployee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
    ]);
    $guest = Guest::create(['name' => 'Finishing Stage Guest']);
    $order = Order::create([
        'order_id' => 'FINISHING-STAGE-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'status' => 'Proses Produksi',
    ]);
    $finishedProductionItem = $order->items()->create([
        'product' => 'Finished Production Chair',
        'qty' => 3,
        'qty_completed' => 3,
        'borongan_finished_quantity' => 3,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/finishing-stage.png',
    ]);
    $pendingProductionItem = $order->items()->create([
        'product' => 'Pending Production Table',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Siap Produksi',
    ]);

    $this->actingAs($factoryAdmin)
        ->post(route('admin.finishing-assignments.store'), [
            'employee_id' => $dailyEmployee->id,
            'order_item_id' => $finishedProductionItem->id,
            'target_quantity' => 1,
            'is_rework' => 0,
        ])
        ->assertRedirect();

    expect($finishedProductionItem->fresh()->factory_status)->toBe('Finishing')
        ->and($finishedProductionItem->fresh()->status)->toBe('Finishing')
        ->and($pendingProductionItem->fresh()->factory_status)->toBe('Siap Produksi')
        ->and($order->fresh()->status)->toBe('Proses Produksi');
});

test('Factory work queue includes production and packing but excludes Bali-only transit items', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $baliAdmin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Shipping Progress Guest']);
    $order = Order::create([
        'order_id' => 'SHIPPING-PROGRESS-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'status' => 'Proses Produksi',
    ]);
    $order->items()->create([
        'product' => 'Active Factory Product',
        'qty' => 2,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'factory_sale_price' => 10000,
        'factory_drawing_image' => 'orders/factory-drawings/active.png',
    ]);
    $order->items()->create([
        'product' => 'Packed Factory Product',
        'qty' => 1,
        'qty_completed' => 1,
        'packed_quantity' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Packing',
        'factory_drawing_image' => 'orders/factory-drawings/packed.png',
    ]);
    $order->items()->create([
        'product' => 'Bali Transit Product',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Dalam Perjalanan',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Active Factory Product')
        ->assertSeeText('Packed Factory Product')
        ->assertDontSeeText('Bali Transit Product');

    $this->actingAs($baliAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Bali Transit Product')
        ->assertSeeText('Packed Factory Product')
        ->assertDontSeeText('Active Factory Product');
});

test('factory queue shows finishing availability only when units are ready', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'Finishing Availability Guest']);
    $order = Order::create([
        'order_id' => 'FINISHING-AVAILABILITY-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Finishing Availability Chair',
        'qty' => 10,
        'qty_completed' => 5,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'factory_sale_price' => 10000,
        'factory_drawing_image' => 'orders/factory-drawings/finishing-availability.png',
        'factory_sale_price' => 20000,
        'borongan_finished_quantity' => 0,
    ]);
    $order->items()->create([
        'product' => 'Not Yet Produced Chair',
        'qty' => 10,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/not-produced.png',
        'factory_sale_price' => 20000,
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Produksi: 5/10')
        ->assertSeeText('Finishing: 0/5')
        ->assertDontSeeText('Finishing tersedia:')
        ->assertDontSeeText('Setel:');

    $item->update(['borongan_finished_quantity' => 1]);
    $this->get(route('order-products.index'))
        ->assertSeeText('Produksi: 5/10')
        ->assertSeeText('Finishing: 1/5')
        ->assertSeeText('Setel: 0/1');

    $item->update([
        'factory_status' => 'Finishing',
        'borongan_finished_quantity' => 0,
    ]);
    $this->get(route('order-products.index'))
        ->assertSeeText('Finishing: 0/5')
        ->assertDontSeeText('Setel:');

    $item->update(['borongan_finished_quantity' => 1]);
    $this->get(route('order-products.index'))
        ->assertSeeText('Setel: 0/1');

    $item->update(['packed_quantity' => 1]);
    $this->get(route('order-products.index'))
        ->assertSeeText('Setel: 1/1');
});

test('hides Tukang, Borongan, and Harian assignment buttons when each stage has no remaining work', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['order_products', 'attendance', 'subcontractors'],
    ]);
    foreach (['Tukang', 'Borongan', 'Harian'] as $employeeType) {
        Employee::factory()->create([
            'business_unit' => User::UNIT_FACTORY,
            'employee_type' => $employeeType,
        ]);
    }

    $guest = Guest::create(['name' => 'No Remaining Work Guest']);
    $order = Order::create([
        'order_id' => 'NO-REMAINING-WORK-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'status' => 'Proses Produksi',
    ]);
    $order->items()->create([
        'product' => 'No Remaining Work Chair',
        'qty' => 1,
        'qty_completed' => 1,
        'packed_quantity' => 1,
        'borongan_finished_quantity' => 1,
        'price' => 10000,
        'factory_sale_price' => 10000,
        'factory_drawing_image' => 'orders/factory-drawings/no-remaining-work.png',
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Produksi: 1/1')
        ->assertSeeText('Finishing: 1/1')
        ->assertSeeText('Setel: 1/1')
        ->assertDontSeeText('Tugaskan Tukang')
        ->assertDontSeeText('Tugaskan Borongan')
        ->assertDontSeeText('Tugaskan Harian');
});

test('shows Borongan assignment for remaining finishing work after the factory deadline', function () {
    $this->travelTo('2026-12-29 10:00:00');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'order_products'],
    ]);
    $borongan = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Borongan',
    ]);
    $tukang = Employee::factory()->create([
        'full_name' => 'Basuki',
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    $guest = Guest::create(['name' => 'Late Factory Deadline Guest']);
    $order = Order::create([
        'order_id' => 'LATE-FACTORY-DEADLINE-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'deadline' => '2026-12-30',
        'factory_deadline' => '2026-12-28',
        'factory_started_at' => '2026-12-20 08:00:00',
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Kursi nanas',
        'qty' => 10,
        'qty_completed' => 10,
        'borongan_finished_quantity' => 1,
        'price' => 10000,
        'factory_sale_price' => 20000,
        'factory_drawing_image' => 'orders/factory-drawings/kursi-nanas.png',
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Finishing',
    ]);
    PieceworkAssignment::create([
        'employee_id' => $tukang->id,
        'order_item_id' => $item->id,
        'assigned_by_id' => $factoryAdmin->id,
        'product_name' => $item->product,
        'target_quantity' => 1,
        'unit_price' => 1000,
        'target_deadline' => '2026-12-30',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Tugaskan Borongan')
        ->assertSeeText($borongan->full_name)
        ->assertSee('data-order-deadline-warning', false)
        ->assertSee('value="2026-12-29"', false)
        ->assertDontSee('max="2026-12-28"', false)
        ->assertSee('<small class="employee-assignment-quantity">1 unit</small>', false);
});

test('Stock requests require PF confirmation before entering the PB readiness queue', function () {
    $salesAdmin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'name' => 'Stock Dining Chair',
        'dimensions' => '10x10x10',
        'factory_sale_price' => 5000,
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'quantity' => 2,
    ]);

    $this->actingAs($salesAdmin)
        ->post(route('orders.store'), [
            'order_id' => 'STOCK-DIRECT-TO-PB',
            'guest_name' => 'Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'status' => 'None',
            'items' => [[
                'product' => 'Stock Dining Chair',
                'product_id' => $product->id,
                'dimensions' => '10x10x10',
                'qty' => 2,
                'price' => 10000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $order = Order::query()
        ->where('order_id', 'STOCK-DIRECT-TO-PB')
        ->firstOrFail();
    $item = $order->items()->firstOrFail();

    expect($item->status)->toBe('None')
        ->and($item->factory_status)->toBe('None');

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Menunggu konfirmasi stok fisik')
        ->assertSee('name="available_quantity"', false);

    $this->actingAs($factoryAdmin)
        ->patch(route('order-items.stock-review.factory', $item), [
            'action' => 'confirm',
            'available_quantity' => 2,
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Distribusi')
        ->and($item->fresh()->stock_review_status)->toBe('approved')
        ->and($item->fresh()->factory_status)->toBe('None');

    $this->actingAs($salesAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Stock Dining Chair')
        ->assertSee('data-stock-quality-result="Bagus"', false)
        ->assertSee('data-stock-quality-result="Rusak"', false)
        ->assertSee('data-stock-quality-result="Kurang"', false)
        ->assertSee('data-stock-quality-dialog', false)
        ->assertSee('data-stock-quality-severity', false)
        ->assertSee('data-stock-quality-evidence', false)
        ->assertSeeText('Semua')
        ->assertDontSee('name="items['.$item->id.'][status]"', false)
        ->assertDontSee('name="items['.$item->id.'][status_images][]"', false)
        ->assertDontSee('id="update-order-product-'.$item->id.'"', false)
        ->assertDontSeeText('Subcon');

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertDontSeeText('Stock Dining Chair');

    $this->actingAs($salesAdmin)
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Ready',
                    'qty_completed' => 0,
                ],
            ],
        ])
        ->assertForbidden();

    $this->from(route('orders.edit', $order))
        ->patch(route('orders.production.update', $order), [
            'items' => [[
                'id' => $item->id,
                'status' => 'Produksi',
                'status_images' => [stockProductImage('stock-mockup.png')],
            ]],
        ])
        ->assertSessionHasErrors('items.0.status');

    expect($item->fresh()->status)->toBe('Distribusi')
        ->and($item->fresh()->factory_status)->toBe('None');

    $this->post(route('order-products.quality.store', $item), [
        'result' => 'Bagus',
        'quantity' => 2,
    ])->assertRedirect();

    expect($item->fresh()->status)->toBe('Ready')
        ->and($item->fresh()->factory_status)->toBe('Ready')
        ->and((int) $item->fresh()->quality_good_quantity)->toBe(2);
    expect($item->fresh()->pb_accepted_at)->not->toBeNull();
});

test('Stock products marked short become ready without entering Factory', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $order = Order::create([
        'order_id' => 'STOCK-SHORT-TO-READY',
        'guest_name' => 'Stock Short Guest',
        'total_order' => 20000,
        'status' => 'None',
    ]);
    $item = $order->items()->create([
        'product' => 'Stock Short Chair',
        'qty' => 2,
        'price' => 10000,
        'source' => 'Stock',
        'status' => 'Distribusi',
        'factory_status' => 'None',
    ]);

    $this->actingAs($admin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Kurang',
            'quantity' => 2,
            'evidence' => stockProductImage('stock-short.png'),
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Ready')
        ->and($item->fresh()->factory_status)->toBe('Ready')
        ->and((int) $item->fresh()->quality_short_quantity)->toBe(2);
});

test('damaged and short QC results require photo evidence and save it to the order history', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $order = Order::create([
        'order_id' => 'QC-PHOTO-EVIDENCE',
        'guest_name' => 'QC Photo Guest',
        'total_order' => 30000,
        'status' => 'Dalam Perjalanan',
    ]);
    $item = $order->items()->create([
        'product' => 'QC Photo Chair',
        'qty' => 3,
        'qty_completed' => 3,
        'factory_shipped_quantity' => 3,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Proses Kirim',
        'factory_handover_at' => now()->subDay(),
    ]);

    $this->actingAs($admin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Rusak',
            'quantity' => 1,
        ])
        ->assertSessionHasErrors('evidence');

    $this->post(route('order-products.quality.store', $item), [
        'result' => 'Kurang',
        'quantity' => 1,
    ])->assertSessionHasErrors('evidence');

    $this->assertDatabaseCount('order_events', 0);

    $this->post(route('order-products.quality.store', $item), [
        'result' => 'Rusak',
        'quantity' => 1,
        'evidence' => stockProductImage('qc-damage-evidence.png'),
    ])->assertRedirect();

    $qualityEvent = $order->events()
        ->where('type', 'item_quality_checked')
        ->firstOrFail();
    Storage::disk('public')->assertExists($qualityEvent->image_path);

    $this->get(route('orders.show', $order))
        ->assertDontSeeText('Bukti foto QC/Service (1)');
    $this->get(route('orders.edit', $order))
        ->assertDontSee('alt="Bukti QC/Service QC Photo Chair"', false)
        ->assertDontSeeText('Lihat foto QC');

    $goodItem = $order->items()->create([
        'product' => 'Good QC Photo Chair',
        'qty' => 1,
        'qty_completed' => 1,
        'factory_shipped_quantity' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Proses Kirim',
        'factory_handover_at' => now()->subDay(),
    ]);

    $this->post(route('order-products.quality.store', $goodItem), [
        'result' => 'Bagus',
        'quantity' => 1,
        'evidence' => stockProductImage('qc-good-evidence.png'),
    ])->assertRedirect();

    $goodQualityEvent = $order->events()
        ->where('order_item_id', $goodItem->id)
        ->where('type', 'item_quality_checked')
        ->firstOrFail();
    Storage::disk('public')->assertExists($goodQualityEvent->image_path);
});

test('PB sees a printable customer receipt while received-good progress stays in edit order', function () {
    $admin = User::factory()->admin()->create();
    $order = Order::create([
        'order_id' => 'CUSTOMER-RECEIPT-ORDER',
        'guest_name' => 'Receipt Customer',
        'phone' => '08123456789',
        'order_type' => 'Bali',
        'total_order' => 200000,
        'paid_amount' => 50000,
        'status' => 'Dalam Perjalanan',
    ]);
    $item = $order->items()->create([
        'product' => 'Receipt Dining Table',
        'qty' => 10,
        'qty_completed' => 10,
        'packed_quantity' => 6,
        'quality_good_quantity' => 4,
        'price' => 20000,
        'source' => 'Order',
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Proses Kirim',
        'factory_handover_at' => now()->subDay(),
    ]);

    $this->actingAs($admin)
        ->get(route('orders.show', $order))
        ->assertSeeText('Nota Pesanan')
        ->assertSeeText('Receipt Customer')
        ->assertSeeText('Receipt Dining Table')
        ->assertSeeText('Rp 200.000')
        ->assertSee('onclick="window.print()"', false)
        ->assertDontSeeText('Sudah diterima bagus')
        ->assertDontSeeText('Diskusi Order')
        ->assertDontSee('data-order-product-status-filter', false)
        ->assertDontSee('Ajukan cancel seluruh order', false);

    $this->get(route('orders.edit', $order))
        ->assertSeeText('Sudah diterima bagus: 4 unit')
        ->assertSeeText('Belum diterima bagus: 6 unit')
        ->assertSeeText('Diskusi Order')
        ->assertSeeText('Permintaan Pembatalan Produk');
});

test('Service results sent back to PF require and retain photo evidence', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $order = Order::create([
        'order_id' => 'SERVICE-PHOTO-EVIDENCE',
        'guest_name' => 'Service Photo Guest',
        'total_order' => 10000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Service Photo Chair',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Stock',
        'status' => 'Produksi',
        'factory_status' => 'Service',
    ]);
    $service = $item->services()->create([
        'quantity' => 1,
        'status' => 'Service',
        'severity' => 'Parah',
    ]);

    $this->actingAs($admin)
        ->post(route('order-item-services.result.store', $service), [
            'result' => 'Rusak',
            'quantity' => 1,
        ])
        ->assertSessionHasErrors('evidence');

    expect($service->fresh()->status)->toBe('Service');

    $this->post(route('order-item-services.result.store', $service), [
        'result' => 'Rusak',
        'quantity' => 1,
        'evidence' => stockProductImage('service-damage-evidence.png'),
    ])->assertRedirect();

    $serviceEvent = $order->events()
        ->where('type', 'item_service_result_recorded')
        ->firstOrFail();
    Storage::disk('public')->assertExists($serviceEvent->image_path);
});

test('damaged Stock products enter PF Service and are assigned to Harian without a drawing', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders', 'order_products', 'subcontractors', 'attendance'],
    ]);
    $subcontractor = Subcontractor::factory()->create();
    $pieceworkEmployee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Borongan',
    ]);
    $dailyEmployee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
    ]);
    $order = Order::create([
        'order_id' => 'STOCK-DAMAGED-TO-PF',
        'guest_name' => 'Stock Damaged Guest',
        'total_order' => 20000,
        'status' => 'None',
    ]);
    $item = $order->items()->create([
        'product' => 'Stock Damaged Chair',
        'qty' => 2,
        'price' => 10000,
        'source' => 'Stock',
        'status' => 'Distribusi',
        'factory_status' => 'None',
    ]);

    $this->actingAs($admin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Rusak',
            'quantity' => 2,
            'evidence' => stockProductImage('stock-damaged-missing-severity.png'),
        ])
        ->assertSessionHasErrors('severity');

    expect((int) $item->fresh()->quality_damaged_quantity)->toBe(0)
        ->and((int) $item->fresh()->service_quantity)->toBe(0);

    $this->actingAs($admin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Rusak',
            'quantity' => 2,
            'severity' => 'Ringan',
            'evidence' => stockProductImage('stock-damaged.png'),
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Produksi')
        ->and($item->fresh()->factory_status)->toBe('Service')
        ->and($item->fresh()->factory_drawing_image)->toBeNull()
        ->and((int) $item->fresh()->quality_damaged_quantity)->toBe(2)
        ->and((int) $item->fresh()->service_quantity)->toBe(0)
        ->and($order->fresh()->status)->toBe('Proses Produksi');
    $this->assertDatabaseHas('order_item_services', [
        'order_item_id' => $item->id,
        'quantity' => 2,
        'status' => 'Produksi',
        'severity' => 'Ringan',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Stock Damaged Chair')
        ->assertSeeText('Service')
        ->assertDontSeeText('Gambar PF')
        ->assertDontSeeText('Simpan gambar PF');
    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSeeText('Stock Damaged Chair')
        ->assertSeeText('Rusak / Service (2 unit)')
        ->assertDontSeeText('Setel baru');

    $this->actingAs($factoryAdmin)
        ->post(route('order-items.piecework-assignments.store', $item), [
            'employee_id' => $pieceworkEmployee->id,
            'work_type' => 'Borongan',
            'target_quantity' => 1,
            'unit_price' => '25,000',
            'target_deadline' => now()->addDay()->toDateString(),
        ])
        ->assertSessionHasErrors('target_quantity');
    $this->post(route('admin.finishing-assignments.store'), [
        'employee_id' => $pieceworkEmployee->id,
        'order_item_id' => $item->id,
        'target_quantity' => 1,
        'is_rework' => 1,
    ])->assertNotFound();

    $this->post(route('order-products.subcontractor-assignments.store', $item), [
        'subcontractor_id' => $subcontractor->id,
        'quantity' => 1,
    ])->assertSessionHasErrors('subcontractor_id');

    $this->actingAs($factoryAdmin)
        ->post(route('admin.finishing-assignments.store'), [
            'employee_id' => $dailyEmployee->id,
            'order_item_id' => $item->id,
            'target_quantity' => 2,
            'is_rework' => 1,
        ])
        ->assertRedirect();

    $assignment = FinishingAssignment::query()->firstOrFail();
    $this->patch(route('admin.finishing-assignments.complete', $assignment), [
        'quantity' => 2,
        'note' => 'Service selesai',
    ])->assertRedirect();

    expect($item->fresh()->factory_drawing_image)->toBeNull()
        ->and($item->fresh()->factory_status)->toBe('Proses Kirim')
        ->and($item->fresh()->status)->toBe('Dalam Perjalanan')
        ->and((int) $item->fresh()->quality_damaged_quantity)->toBe(0);
});

test('severe Stock damage enters Factory production without local Service', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders', 'order_products'],
    ]);
    $order = Order::create([
        'order_id' => 'STOCK-SEVERE-DAMAGE',
        'guest_name' => 'Severe Stock Guest',
        'total_order' => 20000,
        'status' => 'Distribusi',
    ]);
    $item = $order->items()->create([
        'product' => 'Severely Damaged Chair',
        'qty' => 2,
        'price' => 10000,
        'source' => 'Stock',
        'status' => 'Distribusi',
        'factory_status' => 'None',
    ]);

    $this->actingAs($admin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Rusak',
            'quantity' => 1,
            'severity' => 'Parah',
            'evidence' => stockProductImage('stock-severe-damage.png'),
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Produksi')
        ->and($item->fresh()->factory_status)->toBe('Service')
        ->and((int) $item->fresh()->quality_damaged_quantity)->toBe(1)
        ->and((int) $item->fresh()->service_quantity)->toBe(0)
        ->and($order->fresh()->status)->toBe('Proses Produksi');

    $this->assertDatabaseHas('order_item_services', [
        'order_item_id' => $item->id,
        'quantity' => 1,
        'status' => 'Produksi',
        'severity' => 'Parah',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Severely Damaged Chair')
        ->assertSeeText('Service')
        ->assertDontSeeText('Gambar PF')
        ->assertDontSeeText('Simpan gambar PF');
});

test('partial Stock QC keeps damaged units in production until PB inspection is complete', function () {
    Storage::fake('public');
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['orders', 'order_products', 'attendance', 'subcontractors'],
    ]);
    $order = Order::create([
        'order_id' => 'STOCK-PARTIAL-QC',
        'guest_name' => 'Stock Partial Guest',
        'total_order' => 20000,
        'status' => 'None',
    ]);
    $item = $order->items()->create([
        'product' => 'Stock Partial Chair',
        'qty' => 2,
        'price' => 10000,
        'source' => 'Stock',
        'status' => 'Distribusi',
        'factory_status' => 'None',
    ]);

    $this->actingAs($admin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Rusak',
            'quantity' => 3,
            'severity' => 'Ringan',
            'evidence' => stockProductImage('stock-partial-over-limit.png'),
        ])
        ->assertSessionHasErrors('quantity');

    expect((int) $item->fresh()->quality_damaged_quantity)->toBe(0);

    $this->actingAs($admin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Rusak',
            'quantity' => 1,
            'severity' => 'Ringan',
            'evidence' => stockProductImage('stock-partial-damaged.png'),
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Produksi')
        ->and((int) $item->fresh()->quality_damaged_quantity)->toBe(1)
        ->and((int) $item->fresh()->service_quantity)->toBe(0)
        ->and($item->fresh()->quality_unchecked_quantity)->toBe(1);

    $this->get(route('orders.show', $order))
        ->assertSeeText('Nota Pesanan')
        ->assertDontSeeText('1 Produksi')
        ->assertDontSeeText('Service');

    $this->get(route('order-products.index'))
        ->assertSeeText('Stock Partial Chair')
        ->assertSee('data-stock-quality-max="1"', false);

    $this->actingAs($admin)
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Bagus',
            'quantity' => 1,
        ])
        ->assertRedirect();

    expect($item->fresh()->status)->toBe('Produksi')
        ->and((int) $item->fresh()->quality_good_quantity)->toBe(1)
        ->and((int) $item->fresh()->quality_damaged_quantity)->toBe(1)
        ->and((int) $item->fresh()->service_quantity)->toBe(0)
        ->and($item->fresh()->quality_unchecked_quantity)->toBe(0);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Stock Partial Chair')
        ->assertDontSeeText('Gambar PF')
        ->assertDontSeeText('Simpan gambar PF');

    $this->patch(route('order-products.factory-drawing.update', $item), [
        'factory_drawing_image' => stockProductImage('partial-stock-factory-drawing.png'),
    ])->assertRedirect();

    expect($item->fresh()->factory_status)->toBe('Service')
        ->and((int) $item->fresh()->quality_good_quantity)->toBe(1)
        ->and((int) $item->fresh()->quality_damaged_quantity)->toBe(1);

    $this->actingAs($admin)
        ->get(route('orders.show', $order))
        ->assertDontSeeText('1/2 Selesai')
        ->assertDontSeeText('1 Produksi');
    $this->get(route('orders.edit', $order))
        ->assertSeeText('Sudah diterima bagus: 1 unit')
        ->assertSeeText('Belum diterima bagus: 1 unit');
});

test('orders cannot remove products that have Service history', function () {
    $admin = User::factory()->admin()->create();
    $order = Order::create([
        'order_id' => 'STOCK-SERVICE-EDIT-LOCK',
        'guest_name' => 'Service Edit Guest',
        'total_order' => 10000,
        'status' => 'None',
    ]);
    $item = $order->items()->create([
        'product' => 'Service Locked Chair',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Stock',
        'status' => 'Distribusi',
    ]);
    $item->services()->create([
        'quantity' => 1,
        'status' => 'Service',
    ]);

    $this->actingAs($admin)
        ->put(route('orders.update', $order), [
            'order_id' => $order->order_id,
            'guest_name' => $order->guest_name,
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => 'Replacement Chair',
                'dimensions' => '10x10x10',
                'qty' => 1,
                'price' => 10000,
                'source' => 'Order',
                'status' => 'None',
            ]],
        ])
        ->assertSessionHasErrors('items');

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'product' => 'Service Locked Chair',
    ]);
});

test('Stock products cannot be assigned to a subcontractor before entering PF work', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $subcontractor = Subcontractor::factory()->create();
    $order = Order::create([
        'order_id' => 'STOCK-NO-SUBCON-BEFORE-PF',
        'guest_name' => 'Stock Assignment Guest',
        'total_order' => 10000,
        'status' => 'None',
    ]);
    $item = $order->items()->create([
        'product' => 'Stock Assignment Chair',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Stock',
        'status' => 'Distribusi',
        'factory_status' => 'None',
    ]);

    $this->actingAs($factoryAdmin)
        ->post(route('order-products.subcontractor-assignments.store', $item), [
            'subcontractor_id' => $subcontractor->id,
            'quantity' => 1,
        ])
        ->assertSessionHasErrors('subcontractor_id');

    expect($item->subcontractorAssignments()->exists())->toBeFalse();
});

test('orders become urgent when their delivery deadline is within fourteen days', function () {
    $this->travelTo('2026-03-10 09:00:00');
    $urgentOrder = Order::create([
        'order_id' => 'URGENT-FOURTEEN-DAYS',
        'guest_name' => 'Urgent Guest',
        'total_order' => 0,
        'deadline' => '2026-03-24',
        'status' => 'Proses Produksi',
    ]);
    $notYetUrgentOrder = Order::create([
        'order_id' => 'NOT-YET-URGENT',
        'guest_name' => 'Not Urgent Guest',
        'total_order' => 0,
        'deadline' => '2026-03-25',
        'status' => 'Proses Produksi',
    ]);

    expect($urgentOrder->is_urgent)->toBeTrue()
        ->and($notYetUrgentOrder->is_urgent)->toBeFalse();
});

test('orders without activity for seven days become urgent and move above active orders', function () {
    $this->travelTo('2026-03-10 09:00:00');
    $admin = User::factory()->admin()->create();
    $staleOrder = Order::create([
        'order_id' => 'STALE-ORDER',
        'guest_name' => 'Stale Guest',
        'total_order' => 100,
        'deadline' => today()->addDays(30),
        'status' => 'Proses Produksi',
    ]);
    $item = $staleOrder->items()->create([
        'product' => 'Stale Product',
        'qty' => 1,
        'price' => 100,
        'source' => 'Order',
        'status' => 'Produksi',
    ]);
    $staleOrder->forceFill([
        'last_edit' => now()->subDays(8),
        'created_at' => now()->subDays(30),
        'updated_at' => now()->subDays(8),
    ])->saveQuietly();
    $activeOrder = Order::create([
        'order_id' => 'ACTIVE-ORDER',
        'guest_name' => 'Active Guest',
        'total_order' => 100,
        'deadline' => today()->addDay(),
        'status' => 'Proses Produksi',
    ]);

    $response = $this->actingAs($admin)
        ->get(route('orders.index', ['search' => 'ORDER']))
        ->assertSee('STALE-ORDER')
        ->assertSee('ACTIVE-ORDER')
        ->assertSee('URGENT');
    $responseContent = $response->getContent();

    expect($staleOrder->fresh()->is_urgent)->toBeTrue()
        ->and(strpos($responseContent, 'SPK STALE-ORDER'))
        ->toBeLessThan(strpos($responseContent, 'SPK ACTIVE-ORDER'));

    $item->update(['color' => 'Oak']);

    expect($staleOrder->fresh()->is_urgent)->toBeFalse();

    $staleOrder->forceFill([
        'last_edit' => now()->subDays(8),
        'updated_at' => now()->subDays(8),
    ])->saveQuietly();
    OrderComment::create([
        'order_id' => $staleOrder->id,
        'user_id' => $admin->id,
        'business_unit' => 'bali',
        'body' => 'Ada pembaruan order.',
    ]);

    expect($staleOrder->fresh()->is_urgent)->toBeFalse();
});

test('users cannot update products assigned to the other unit', function () {
    $baliAdmin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Cross Unit Product Guest']);
    $order = Order::create([
        'order_id' => 'CROSS-UNIT-PRODUCT-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 10000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Factory Chair',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
    ]);

    $this->actingAs($baliAdmin)
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Distribusi',
                    'qty_completed' => 1,
                ],
            ],
        ])
        ->assertForbidden();

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'status' => 'Produksi',
        'qty_completed' => 0,
    ]);
});

test('completed product quantity cannot exceed the order quantity', function () {
    $baliAdmin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Product Quantity Guest']);
    $order = Order::create([
        'order_id' => 'PRODUCT-QUANTITY-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 100000,
        'status' => 'Dalam Perjalanan',
    ]);
    $item = $order->items()->create([
        'product' => 'Dining Chair',
        'qty' => 10,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Packing',
    ]);

    $this->actingAs($baliAdmin)
        ->from(route('order-products.index'))
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Dalam Perjalanan',
                    'qty_completed' => 11,
                ],
            ],
        ])
        ->assertSessionHasErrors("items.{$item->id}.qty_completed");

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'status' => 'Dalam Perjalanan',
        'qty_completed' => 0,
    ]);
});

test('quality checks are rejected before a product reaches Bali transit', function () {
    $baliAdmin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Unfinished Shipping Guest']);
    $order = Order::create([
        'order_id' => 'UNFINISHED-SHIPPING-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 120000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Dining Chair',
        'qty' => 12,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($baliAdmin)
        ->from(route('order-products.index'))
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Bagus',
            'quantity' => 1,
        ])
        ->assertSessionHasErrors('result');

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'status' => 'Produksi',
        'quality_good_quantity' => 0,
    ]);
});

test('editing an order cannot reduce product quantity below completed progress', function () {
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Edited Quantity Guest']);
    $deadline = today()->addDays(20)->toDateString();
    $order = Order::create([
        'order_id' => 'EDITED-QUANTITY-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'total_order' => 100000,
        'paid_amount' => 10000,
        'deadline' => $deadline,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Dining Chair',
        'qty' => 10,
        'qty_completed' => 7,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
    ]);

    $this->actingAs($admin)
        ->from(route('orders.edit', $order))
        ->put(route('orders.update', $order), [
            'order_id' => $order->order_id,
            'guest_id' => $guest->id,
            'guest_name' => $guest->name,
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 10000,
            'deadline' => $deadline,
            'status' => 'Proses Produksi',
            'items' => [[
                'id' => $item->id,
                'product' => 'Dining Chair',
                'qty' => 5,
                'price' => 10000,
                'source' => 'Order',
                'status' => 'Produksi',
            ]],
        ])
        ->assertSessionHasErrors('items.0.qty');

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'qty' => 10,
        'qty_completed' => 7,
    ]);
});

test('order metadata remains editable while a production product is locked', function () {
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Locked Product Metadata Guest']);
    $deadline = today()->addDays(20)->toDateString();
    $order = Order::create([
        'order_id' => 'LOCKED-PRODUCT-METADATA',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'phone' => '0811111111',
        'note' => 'Catatan lama',
        'total_order' => 10000,
        'paid_amount' => 1000,
        'deadline' => $deadline,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Locked Chair',
        'qty' => 1,
        'qty_completed' => 0,
        'price' => 10000,
        'color' => 'Natural',
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($admin)
        ->put(route('orders.update', $order), [
            'order_id' => $order->order_id,
            'guest_id' => $guest->id,
            'guest_name' => $guest->name,
            'guest_source' => 'Instagram',
            'order_type' => 'Luar Bali',
            'phone' => '0822222222',
            'paid_amount' => 1000,
            'deadline' => $deadline,
            'status' => 'Proses Produksi',
            'note' => 'Catatan baru',
            'items' => [[
                'id' => $item->id,
                'product' => 'Locked Chair',
                'qty' => 1,
                'price' => 10000,
                'color' => 'Natural',
                'source' => 'Order',
                'status' => 'Produksi',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $this->assertDatabaseHas('orders', [
        'id' => $order->id,
        'guest_source' => 'Instagram',
        'order_type' => 'Luar Bali',
        'phone' => '0822222222',
        'deadline' => $deadline.' 00:00:00',
        'note' => 'Catatan baru',
    ]);
    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'product' => 'Locked Chair',
        'qty' => 1,
        'price' => 10000,
        'color' => 'Natural',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ]);
});

test('completed product progress prevents deleting the item from an order', function () {
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Removed Product Guest']);
    $order = Order::create([
        'order_id' => 'REMOVED-PRODUCT-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'total_order' => 100000,
        'paid_amount' => 10000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Dining Chair',
        'qty' => 10,
        'qty_completed' => 7,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
    ]);

    $this->actingAs($admin)
        ->from(route('orders.edit', $order))
        ->put(route('orders.update', $order), [
            'order_id' => $order->order_id,
            'guest_id' => $guest->id,
            'guest_name' => $guest->name,
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'status' => 'Proses Produksi',
            'items' => [[
                'product' => 'Replacement Chair',
                'dimensions' => '10x10x10',
                'qty' => 1,
                'price' => 10000,
                'source' => 'Order',
                'status' => 'None',
            ]],
        ])
        ->assertSessionHasErrors('items');

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'product' => 'Dining Chair',
        'qty_completed' => 7,
    ]);
    $this->assertDatabaseCount('order_items', 1);
});

test('unauthenticated users are redirected when updating product progress', function () {
    $this->patch(route('order-products.update', 1))
        ->assertRedirect(route('login'));
});

test('only the oldest unfinished product without progress for seven days receives a warning', function () {
    $this->travelTo('2026-03-01 09:00:00');
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'Stagnant Product Guest']);
    $order = Order::create([
        'order_id' => 'STAGNANT-PRODUCT-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 30000,
        'status' => 'Proses Produksi',
    ]);
    $oldestItem = $order->items()->create([
        'product' => 'Stagnant First',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_sale_price' => 10000,
        'factory_drawing_image' => 'orders/factory-drawings/stagnant-first.png',
    ]);

    $this->travelTo('2026-03-03 09:00:00');
    $secondStagnantItem = $order->items()->create([
        'product' => 'Stagnant Second',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_sale_price' => 10000,
        'factory_drawing_image' => 'orders/factory-drawings/stagnant-second.png',
    ]);

    $this->travelTo('2026-03-11 09:00:00');
    $recentItem = $order->items()->create([
        'product' => 'Recent Item',
        'qty' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_sale_price' => 10000,
        'factory_drawing_image' => 'orders/factory-drawings/recent.png',
    ]);

    $response = $this->actingAs($factoryAdmin)->get(route('order-products.index'));

    $response->assertSeeInOrder(['Stagnant First', 'Stagnant Second', 'Recent Item']);
    expect(substr_count($response->getContent(), 'data-stagnant-product-warning'))->toBe(1)
        ->and($oldestItem->fresh()->qty_progress_updated_at->toDateString())->toBe('2026-03-01')
        ->and($secondStagnantItem->fresh()->qty_progress_updated_at->toDateString())->toBe('2026-03-03')
        ->and($recentItem->fresh()->qty_progress_updated_at->toDateString())->toBe('2026-03-11');
});

test('Factory users cannot bypass QC to return a distributed product to production', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'Returned Product Guest']);
    $order = Order::create([
        'order_id' => 'RETURNED-PRODUCT-ORDER',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 10000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Returned Chair',
        'qty' => 1,
        'qty_completed' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Distribusi',
    ]);

    $this->actingAs($factoryAdmin)
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Produksi',
                    'comment' => 'Ditemukan cacat pada kaki kursi.',
                ],
            ],
        ])
        ->assertSessionHasErrors("items.{$item->id}.status");

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'status' => 'Distribusi',
        'qty_completed' => 1,
    ]);
    $this->assertDatabaseMissing('order_events', [
        'order_id' => $order->id,
        'order_item_id' => $item->id,
        'type' => 'item_rework_requested',
    ]);
});

test('Factory users cannot change production status from the order detail', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'Order Detail Rework Guest']);
    $order = Order::create([
        'order_id' => 'ORDER-DETAIL-REWORK',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 10000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => 'Rework Detail Chair',
        'qty' => 1,
        'qty_completed' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Distribusi',
    ]);

    $this->actingAs($factoryAdmin)
        ->patch(route('orders.production.update', $order), [
            'items' => [
                ['id' => $item->id, 'status' => 'Produksi'],
            ],
        ])
        ->assertForbidden();

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'status' => 'Distribusi',
        'qty_completed' => 1,
    ]);
    $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'Proses Produksi']);
});

test('editing a distributed order item is rejected without changing its production state', function () {
    $admin = User::factory()->admin()->create();
    $guest = Guest::create(['name' => 'Order Edit Rework Guest']);
    $order = Order::create([
        'order_id' => 'ORDER-EDIT-REWORK',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'total_order' => 10000,
        'status' => 'None',
    ]);
    $item = $order->items()->create([
        'product' => 'Rework Edit Chair',
        'qty' => 1,
        'qty_completed' => 1,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Distribusi',
    ]);
    $orderData = [
        'order_id' => $order->order_id,
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'guest_source' => 'Lokal',
        'order_type' => 'Bali',
        'paid_amount' => 0,
        'status' => 'None',
        'items' => [[
            'id' => $item->id,
            'product' => $item->product,
            'qty' => 1,
            'price' => 10000,
            'source' => 'Order',
            'status' => 'Produksi',
            'status_image' => UploadedFile::fake()->create('production.jpg', 100, 'image/jpeg'),
        ]],
    ];

    $this->actingAs($admin)
        ->from(route('orders.edit', $order))
        ->put(route('orders.update', $order), $orderData)
        ->assertSessionHasErrors('items.0.status');

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'status' => 'Distribusi',
        'qty_completed' => 1,
    ]);
    $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'None']);
});

test('production progress cannot be edited in the product queue', function () {
    $baliAdmin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $order = Order::create([
        'order_id' => 'FACTORY-OWNED-PROGRESS',
        'guest_name' => 'Factory Progress Guest',
        'total_order' => 100000,
        'status' => 'Dalam Perjalanan',
    ]);
    $item = $order->items()->create([
        'product' => 'Factory Progress Chair',
        'qty' => 10,
        'qty_completed' => 2,
        'price' => 10000,
        'factory_sale_price' => 5000,
        'factory_drawing_image' => 'orders/factory-drawings/factory-progress-chair.png',
        'source' => 'Order',
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($baliAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText($item->product)
        ->assertDontSee('name="items['.$item->id.'][qty_completed]"', false);

    $this->from(route('order-products.index'))
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Dalam Perjalanan',
                    'qty_completed' => 5,
                ],
            ],
        ])
        ->assertSessionHasErrors("items.{$item->id}.qty_completed");

    expect((int) $item->fresh()->qty_completed)->toBe(2);

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText($item->product)
        ->assertDontSee('name="items['.$item->id.'][qty_completed]"', false);

    $this->from(route('order-products.index'))
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Produksi',
                    'qty_completed' => 5,
                ],
            ],
        ])
        ->assertSessionHasErrors("items.{$item->id}.qty_completed");

    expect((int) $item->fresh()->qty_completed)->toBe(2);
});

test('PB quality inspection is limited to finished units and tracks inspected progress', function () {
    $admin = User::factory()->admin()->create();
    $order = Order::create([
        'order_id' => 'FINISHING-QC-PROGRESS',
        'guest_name' => 'Finishing QC Guest',
        'total_order' => 1000000,
        'status' => 'Dalam Perjalanan',
    ]);
    $item = $order->items()->create([
        'product' => 'Finishing QC Cabinet',
        'qty' => 100,
        'qty_completed' => 10,
        'factory_shipped_quantity' => 10,
        'price' => 10000,
        'source' => 'Order',
        'status' => 'Dalam Perjalanan',
        'factory_status' => 'Packing',
    ]);

    $this->actingAs($admin)
        ->get(route('order-products.index'))
        ->assertDontSee('<th>Jumlah Order</th>', false)
        ->assertDontSee('<th>Sedang Dikerjakan</th>', false)
        ->assertDontSee('<th>Sudah Dikerjakan</th>', false)
        ->assertSeeText('Hasil pemeriksaan PB: 0/10 unit')
        ->assertSee('data-quality-evidence-result', false)
        ->assertSee('max="10"', false);

    $this->from(route('order-products.index'))
        ->post(route('order-products.quality.store', $item), [
            'result' => 'Kurang',
            'quantity' => 11,
            'evidence' => stockProductImage('finishing-qc-over-limit.png'),
        ])
        ->assertSessionHasErrors('quantity');

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'factory_shipped_quantity' => 10,
        'quality_short_quantity' => 0,
    ]);

    $this->post(route('order-products.quality.store', $item), [
        'result' => 'Bagus',
        'quantity' => 4,
    ])->assertRedirect();

    $item->fresh()->update([
        'qty_completed' => 50,
        'factory_shipped_quantity' => 46,
    ]);

    $this->get(route('order-products.index'))
        ->assertSeeText('Hasil pemeriksaan PB: 4/50 unit')
        ->assertSee('max="46"', false);
});
