<?php

use App\Models\Guest;
use App\Models\Order;
use App\Models\OrderItemCancellation;
use App\Models\Product;
use App\Models\ProductStock;
use App\Models\StockEntry;
use App\Models\StockLoss;
use App\Models\Subcontractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('new stock orders wait for PF confirmation without reserving inventory', function () {
    $admin = User::factory()->admin()->create();
    $product = Product::factory()->create([
        'name' => 'Stock Split Chair',
        'price' => 100000,
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'quantity' => 1,
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'quantity' => 2,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'STOCK-SPLIT-ORDER',
            'guest_name' => 'Stock Split Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 5,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $order = Order::query()->where('order_id', 'STOCK-SPLIT-ORDER')->firstOrFail();
    $item = $order->items()->firstOrFail();

    expect($order->items)->toHaveCount(1)
        ->and($item->source)->toBe('Stock')
        ->and($item->qty)->toBe(5)
        ->and($item->stock_review_status)->toBe('pending_factory')
        ->and((float) $order->total_order)->toBe(500000.0);
    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'status' => 'None',
        'stock_bali_quantity' => 0,
        'stock_factory_quantity' => 0,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'quantity' => 1,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'quantity' => 2,
    ]);
});

test('a stock item cannot be edited or deleted while PF review is pending', function () {
    $admin = User::factory()->admin()->create();
    $product = Product::factory()->create([
        'name' => 'Locked Stock Chair',
        'price' => 100000,
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'LOCKED-STOCK-REVIEW',
            'guest_name' => 'Locked Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 2,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $order = Order::query()->where('order_id', 'LOCKED-STOCK-REVIEW')->firstOrFail();
    $item = $order->items()->firstOrFail();

    $this->actingAs($admin)
        ->put(route('orders.update', $order), [
            'order_id' => $order->order_id,
            'guest_name' => $order->guest_name,
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'id' => $item->id,
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 1,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertSessionHasErrors('items.0.qty');

    expect($item->fresh()->qty)->toBe(2)
        ->and((float) $order->fresh()->total_order)->toBe(200000.0);

    $this->actingAs($admin)
        ->delete(route('orders.destroy', $order))
        ->assertSessionHas('error');

    $this->assertModelExists($order);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);
});

test('PF and PB cannot submit the other role\'s Stock review decision', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'name' => 'Role Restricted Stock Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 1,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'ROLE-RESTRICTED-STOCK',
            'guest_name' => 'Role Restricted Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 1,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $item = Order::query()->where('order_id', 'ROLE-RESTRICTED-STOCK')->firstOrFail()->items()->firstOrFail();

    $this->actingAs($admin)
        ->patch(route('order-items.stock-review.factory', $item), [
            'action' => 'confirm',
            'available_quantity' => 1,
        ])
        ->assertForbidden();

    $this->actingAs($factoryAdmin)
        ->patch(route('order-items.stock-review.respond', $item), [
            'decision' => 'accept',
        ])
        ->assertForbidden();

    expect($item->fresh()->stock_review_status)->toBe('pending_factory');
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 1,
    ]);
});

test('PF confirmation asks PB how to handle a short stock quantity', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'name' => 'Short Stock Approval Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 3,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'SHORT-STOCK-APPROVAL',
            'guest_name' => 'Short Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 5,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $item = Order::query()->where('order_id', 'SHORT-STOCK-APPROVAL')->firstOrFail()->items()->firstOrFail();

    $this->actingAs($factoryAdmin)
        ->get(route('order-products.index'))
        ->assertSeeText('Menunggu konfirmasi stok fisik')
        ->assertSee('name="available_quantity"', false);

    $this->actingAs($factoryAdmin)
        ->patch(route('order-items.stock-review.factory', $item), [
            'action' => 'confirm',
            'available_quantity' => 3,
        ])
        ->assertRedirect();

    expect($item->fresh()->stock_review_status)->toBe('pending_bali')
        ->and($item->fresh()->stock_confirmed_quantity)->toBe(3)
        ->and((int) $item->fresh()->qty)->toBe(5);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 0,
    ]);

    $this->actingAs($admin)
        ->get(route('orders.show', $item->order))
        ->assertSeeText('Stok terkonfirmasi 3 unit')
        ->assertSee('name="produce_remainder"', false);

    $this->actingAs($admin)
        ->patch(route('order-items.stock-review.respond', $item), [
            'decision' => 'accept',
            'produce_remainder' => 1,
        ])
        ->assertRedirect();

    $orderItems = $item->order->fresh()->items()->orderBy('source')->get();
    expect($orderItems)->toHaveCount(2)
        ->and($orderItems->firstWhere('source', 'Stock')->qty)->toBe(3)
        ->and($orderItems->firstWhere('source', 'Order')->qty)->toBe(2)
        ->and($orderItems->firstWhere('source', 'Order')->status)->toBe('None')
        ->and($item->fresh()->stock_review_status)->toBe('approved')
        ->and((float) $item->order->fresh()->total_order)->toBe(500000.0);
});

test('PB can accept confirmed Stock without producing the remainder', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'name' => 'Accepted Partial Stock Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 4,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'ACCEPT-PARTIAL-STOCK',
            'guest_name' => 'Accepted Partial Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 5,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $item = Order::query()->where('order_id', 'ACCEPT-PARTIAL-STOCK')->firstOrFail()->items()->firstOrFail();

    $this->actingAs($factoryAdmin)
        ->patch(route('order-items.stock-review.factory', $item), [
            'action' => 'confirm',
            'available_quantity' => 3,
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->patch(route('order-items.stock-review.respond', $item), [
            'decision' => 'accept',
        ])
        ->assertRedirect();

    expect($item->fresh()->stock_review_status)->toBe('approved')
        ->and($item->fresh()->qty)->toBe(3)
        ->and($item->order->fresh()->items)->toHaveCount(1)
        ->and((float) $item->order->fresh()->total_order)->toBe(300000.0);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 1,
    ]);
});

test('PB rejection restores Stock reserved during PF review', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'name' => 'Rejected Partial Stock Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 4,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'REJECT-PARTIAL-STOCK',
            'guest_name' => 'Rejected Partial Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 5,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $order = Order::query()->where('order_id', 'REJECT-PARTIAL-STOCK')->firstOrFail();
    $item = $order->items()->firstOrFail();

    $this->actingAs($factoryAdmin)
        ->patch(route('order-items.stock-review.factory', $item), [
            'action' => 'confirm',
            'available_quantity' => 3,
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->patch(route('order-items.stock-review.respond', $item), [
            'decision' => 'reject',
        ])
        ->assertRedirect();

    expect($item->fresh()->stock_review_status)->toBe('declined')
        ->and($item->fresh()->status)->toBe('Cancel')
        ->and($item->fresh()->qty)->toBe(0)
        ->and((float) $order->fresh()->total_order)->toBe(0.0);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 4,
    ]);
});

test('PF cannot confirm more Stock than recorded inventory', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'name' => 'Overreported Stock Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'OVERREPORTED-STOCK',
            'guest_name' => 'Overreported Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 3,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $item = Order::query()->where('order_id', 'OVERREPORTED-STOCK')->firstOrFail()->items()->firstOrFail();

    $this->actingAs($factoryAdmin)
        ->patch(route('order-items.stock-review.factory', $item), [
            'action' => 'confirm',
            'available_quantity' => 3,
        ])
        ->assertSessionHasErrors('available_quantity');

    expect($item->fresh()->stock_review_status)->toBe('pending_factory');
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);
});

test('PF missing Stock proposes a regular Order to PB for approval', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'name' => 'Missing Stock Approval Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'MISSING-STOCK-APPROVAL',
            'guest_name' => 'Missing Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 2,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $item = Order::query()->where('order_id', 'MISSING-STOCK-APPROVAL')->firstOrFail()->items()->firstOrFail();

    $this->actingAs($factoryAdmin)
        ->patch(route('order-items.stock-review.factory', $item), [
            'action' => 'confirm',
            'available_quantity' => 0,
        ])
        ->assertRedirect();

    expect($item->fresh()->source)->toBe('Stock')
        ->and($item->fresh()->stock_review_status)->toBe('pending_bali');

    $this->actingAs($admin)
        ->get(route('orders.show', $item->order))
        ->assertSeeText('PF tidak menemukan Stock fisik.')
        ->assertSeeText('Terima sebagai Order');

    $this->actingAs($admin)
        ->patch(route('order-items.stock-review.respond', $item), [
            'decision' => 'accept',
        ])
        ->assertRedirect();

    expect($item->fresh()->source)->toBe('Order')
        ->and($item->fresh()->stock_review_status)->toBe('declined')
        ->and($item->fresh()->status)->toBe('None')
        ->and((int) $item->fresh()->qty)->toBe(2)
        ->and((float) $item->order->fresh()->total_order)->toBe(200000.0);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);
});

test('PB can reject a production suggestion when PF finds no Stock', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'name' => 'Rejected No Stock Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'REJECT-NO-STOCK-PROPOSAL',
            'guest_name' => 'Rejected No Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 2,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $order = Order::query()->where('order_id', 'REJECT-NO-STOCK-PROPOSAL')->firstOrFail();
    $item = $order->items()->firstOrFail();

    $this->actingAs($factoryAdmin)
        ->patch(route('order-items.stock-review.factory', $item), [
            'action' => 'confirm',
            'available_quantity' => 0,
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->patch(route('order-items.stock-review.respond', $item), [
            'decision' => 'reject',
        ])
        ->assertRedirect();

    expect($item->fresh()->source)->toBe('Stock')
        ->and($item->fresh()->stock_review_status)->toBe('declined')
        ->and($item->fresh()->status)->toBe('Cancel')
        ->and($item->fresh()->qty)->toBe(0)
        ->and((float) $order->fresh()->total_order)->toBe(0.0);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);
});

test('raw stock status changes by creating a finishing stock order for the selected quantity', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['product_stock'],
    ]);
    $product = Product::factory()->create([
        'factory_sale_price' => 40000,
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 5,
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('product-stock.index'))
        ->assertSeeText('Ubah Status')
        ->assertSeeText('Tambah lewat SPK')
        ->assertSeeText('Ubah Lokasi');

    $this->from(route('product-stock.index'))
        ->post(route('product-stock.finish', $product), ['quantity' => 3])
        ->assertRedirect(route('product-stock.index'));

    $stockOrder = Order::query()->where('is_stock_order', true)->firstOrFail();

    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 2,
    ]);
    $this->assertDatabaseHas('orders', [
        'id' => $stockOrder->id,
        'guest_name' => 'Stok Internal PF',
        'status' => 'Finishing',
        'is_stock_order' => true,
    ]);
    $this->assertDatabaseHas('order_items', [
        'order_id' => $stockOrder->id,
        'product_id' => $product->id,
        'qty' => 3,
        'qty_completed' => 3,
        'factory_status' => 'Finishing',
        'stock_stage' => ProductStock::STAGE_RAW,
        'stock_reserved_quantity' => 3,
    ]);
});

test('orders cannot use stock when no product stock is available', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->get(route('orders.create'))
        ->assertSee('name="items[${productIndex}][source]"', false)
        ->assertSee('<option value="Stock">Stock</option>', false);

    $this->actingAs($admin)
        ->from(route('orders.create'))
        ->post(route('orders.store'), [
            'order_id' => 'UNRECORDED-STOCK-ORDER',
            'guest_name' => 'Unrecorded Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => 'Unrecorded Stock Chair',
                'dimensions' => '10x20x30',
                'qty' => 2,
                'price' => 100000,
                'source' => 'Stock',
                'stock_stage' => ProductStock::STAGE_FINISHED,
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.create'))
        ->assertSessionHasErrors([
            'items.0.source' => 'Stok produk sudah habis. Pilih sumber Order untuk jumlah ini.',
        ]);

    $this->assertDatabaseMissing('orders', ['order_id' => 'UNRECORDED-STOCK-ORDER']);
    $this->assertDatabaseMissing('products', ['name' => 'Unrecorded Stock Chair']);
    $this->assertDatabaseCount('product_stocks', 0);
});

test('selecting order keeps available product stock untouched', function () {
    $admin = User::factory()->admin()->create();
    $product = Product::factory()->create([
        'name' => 'Production Only Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'quantity' => 2,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'PRODUCTION-ONLY-ORDER',
            'guest_name' => 'Production Only Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [[
                'product' => $product->name,
                'product_id' => $product->id,
                'dimensions' => '10x20x30',
                'qty' => 2,
                'price' => 100000,
                'source' => 'Order',
                'status' => 'None',
            ]],
        ])
        ->assertRedirect(route('orders.index'));

    $order = Order::query()->where('order_id', 'PRODUCTION-ONLY-ORDER')->firstOrFail();

    $this->assertDatabaseHas('order_items', [
        'order_id' => $order->id,
        'source' => 'Order',
        'qty' => 2,
        'status' => 'None',
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'quantity' => 2,
    ]);
});

test('PB cancellation returns received products to Bali stock after PF approval', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'Ready Cancellation Guest']);
    $product = Product::factory()->create([
        'factory_sale_price' => 25000,
    ]);
    $order = Order::create([
        'order_id' => 'READY-CANCELLATION',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 50000,
        'status' => 'Selesai',
    ]);
    $item = $order->items()->create([
        'product' => $product->name,
        'product_id' => $product->id,
        'qty' => 2,
        'price' => 25000,
        'source' => 'Order',
        'status' => 'Ready',
        'factory_status' => 'Ready',
        'factory_sale_price' => 25000,
        'stock_received_quantity' => 1,
    ]);

    $this->actingAs($admin)
        ->from(route('orders.show', $order))
        ->post(route('order-items.cancellations.store', $item), ['quantity' => 1])
        ->assertRedirect(route('orders.show', $order));

    $cancellation = OrderItemCancellation::query()->where('order_item_id', $item->id)->firstOrFail();
    $this->assertDatabaseMissing('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
    ]);

    $this->actingAs($factoryAdmin)
        ->patch(route('order-item-cancellations.update', $cancellation), [
            'decision' => 'approved',
            'approved_quantity' => 1,
        ])
        ->assertRedirect(route('orders.show', $order));

    expect($item->fresh()->qty)->toBe(1)
        ->and((float) $order->fresh()->total_order)->toBe(25000.0);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 1,
    ]);
    $this->assertDatabaseHas('order_item_cancellations', [
        'order_item_id' => $item->id,
        'quantity' => 1,
        'decision' => 'approved',
        'approved_quantity' => 1,
    ]);
});

test('PB cancellation stock from PF production and finishing is selectable for a new order', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'PF Cancellation Guest']);
    $product = Product::factory()->create([
        'name' => 'Cancelled Stock Chair',
        'factory_sale_price' => 40000,
        'dimensions' => '10x20x30',
    ]);
    $order = Order::create([
        'order_id' => 'PF-CANCELLATION',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 1000,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => $product->name,
        'product_id' => $product->id,
        'dimensions' => '10x20x30',
        'qty' => 10,
        'qty_completed' => 5,
        'packed_quantity' => 2,
        'price' => 100,
        'factory_sale_price' => 40000,
        'source' => 'Order',
        'status' => 'Finishing',
        'factory_status' => 'Finishing',
    ]);

    $this->actingAs($admin)
        ->post(route('order-items.cancellations.store', $item), ['quantity' => 3])
        ->assertRedirect();
    $cancellation = OrderItemCancellation::query()->where('order_item_id', $item->id)->firstOrFail();

    $this->actingAs($factoryAdmin)
        ->patch(route('order-item-cancellations.update', $cancellation), [
            'decision' => 'approved',
            'approved_quantity' => 3,
        ])
        ->assertRedirect();

    expect($item->fresh()->qty)->toBe(7)
        ->and((float) $order->fresh()->total_order)->toBe(700.0)
        ->and($cancellation->fresh()->decision)->toBe('approved')
        ->and($cancellation->fresh()->approved_quantity)->toBe(3);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 1,
    ]);

    $this->actingAs($admin)
        ->post(route('orders.store'), [
            'order_id' => 'PB-CANCEL-STOCK-ORDER',
            'guest_name' => 'PB Cancel Stock Guest',
            'guest_source' => 'Lokal',
            'order_type' => 'Bali',
            'paid_amount' => 0,
            'items' => [
                [
                    'product' => $product->name,
                    'product_id' => $product->id,
                    'dimensions' => '10x20x30',
                    'qty' => 2,
                    'price' => 100000,
                    'source' => 'Stock',
                    'stock_stage' => ProductStock::STAGE_FINISHED,
                    'status' => 'None',
                ],
                [
                    'product' => $product->name,
                    'product_id' => $product->id,
                    'dimensions' => '10x20x30',
                    'qty' => 1,
                    'price' => 100000,
                    'source' => 'Stock',
                    'stock_stage' => ProductStock::STAGE_RAW,
                    'status' => 'None',
                ],
            ],
        ])
        ->assertRedirect(route('orders.index'));

    $newOrder = Order::query()->where('order_id', 'PB-CANCEL-STOCK-ORDER')->firstOrFail();
    $this->assertDatabaseHas('order_items', [
        'order_id' => $newOrder->id,
        'source' => 'Stock',
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'qty' => 2,
    ]);
    $this->assertDatabaseHas('order_items', [
        'order_id' => $newOrder->id,
        'source' => 'Stock',
        'stock_stage' => ProductStock::STAGE_RAW,
        'qty' => 1,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 1,
    ]);

    $internalOrderIds = Order::query()->where('is_stock_order', true)->pluck('order_id');
    foreach ($internalOrderIds as $internalOrderId) {
        $this->actingAs($admin)
            ->get(route('orders.index', ['search' => $internalOrderId]))
            ->assertDontSeeText($internalOrderId);
    }
});

test('internal stock output can be added during production and is added only once', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $product = Product::factory()->create([
        'factory_sale_price' => 40000,
    ]);
    $order = Order::create([
        'order_id' => 'INTERNAL-STOCK-FINISHING',
        'guest_name' => 'Stok Internal PF',
        'total_order' => 0,
        'status' => 'Proses Produksi',
        'is_stock_order' => true,
    ]);
    $item = $order->items()->create([
        'product' => $product->name,
        'product_id' => $product->id,
        'qty' => 2,
        'qty_completed' => 1,
        'price' => 0,
        'factory_sale_price' => 40000,
        'source' => 'Order',
        'factory_drawing_image' => 'orders/factory-drawings/internal-stock.jpg',
        'status' => 'Produksi',
        'factory_status' => 'Siap Produksi',
    ]);

    $this->actingAs($factoryAdmin)
        ->patch(route('order-products.update', $item), [
            'items' => [
                $item->id => [
                    'status' => 'Produksi',
                ],
            ],
        ])
        ->assertRedirect();

    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'quantity' => 1,
    ]);
    expect($item->fresh()->stock_added_quantity)->toBe(1);

    $this->patch(route('order-products.update', $item), [
        'items' => [
            $item->id => [
                'status' => 'Produksi',
            ],
        ],
    ])->assertRedirect();

    expect(ProductStock::query()
        ->where('product_id', $product->id)
        ->where('business_unit', User::UNIT_FACTORY)
        ->value('quantity'))->toBe(1);
});

test('PF rejection leaves the order quantity and stock unchanged', function () {
    $admin = User::factory()->admin()->create();
    $factoryAdmin = User::factory()->factoryAdmin()->create();
    $guest = Guest::create(['name' => 'Rejected Cancellation Guest']);
    $product = Product::factory()->create(['factory_sale_price' => 40000]);
    $order = Order::create([
        'order_id' => 'REJECT-CANCELLATION',
        'guest_id' => $guest->id,
        'guest_name' => $guest->name,
        'total_order' => 300,
        'status' => 'Proses Produksi',
    ]);
    $item = $order->items()->create([
        'product' => $product->name,
        'product_id' => $product->id,
        'qty' => 3,
        'price' => 100,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
    ]);

    $this->actingAs($admin)
        ->post(route('order-items.cancellations.store', $item), ['quantity' => 1])
        ->assertRedirect();
    $cancellation = OrderItemCancellation::query()->where('order_item_id', $item->id)->firstOrFail();

    $this->actingAs($factoryAdmin)
        ->patch(route('order-item-cancellations.update', $cancellation), [
            'decision' => 'rejected',
        ])
        ->assertRedirect();

    expect($item->fresh()->qty)->toBe(3)
        ->and((float) $order->fresh()->total_order)->toBe(300.0)
        ->and($cancellation->fresh()->decision)->toBe('rejected');
    $this->assertDatabaseMissing('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
    ]);
    $this->assertDatabaseMissing('orders', [
        'is_stock_order' => true,
    ]);
});

test('SPK stock adds stock, updates PF price, and supports both destination locations', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['product_stock', 'stock_entries'],
    ]);
    $product = Product::factory()->create([
        'price' => 80000,
        'factory_sale_price' => 30000,
    ]);
    $subcontractor = Subcontractor::factory()->create(['name' => 'Subcon Kursi']);

    $this->actingAs($admin)
        ->post(route('stock-entries.store'), [
            'product_id' => $product->id,
            'source_type' => StockEntry::SOURCE_SUBCONTRACTOR,
            'subcontractor_id' => $subcontractor->id,
            'business_unit' => User::UNIT_FACTORY,
            'stock_stage' => ProductStock::STAGE_FINISHED,
            'quantity' => 10,
            'hpp_unit_cost' => 18000,
            'sale_price_to_bali' => 40000,
            'occurred_at' => '2026-12-23',
        ])
        ->assertRedirect(route('stock-entries.index'));

    $this->assertDatabaseHas('stock_entries', [
        'product_id' => $product->id,
        'source_type' => StockEntry::SOURCE_SUBCONTRACTOR,
        'subcontractor_id' => $subcontractor->id,
        'source_name' => 'Subcon Kursi',
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 10,
        'hpp_unit_cost' => 18000,
        'sale_price_to_bali' => 40000,
    ]);
    $this->assertDatabaseHas('products', [
        'id' => $product->id,
        'factory_sale_price' => 40000,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 10,
    ]);

    $this->post(route('product-stock.transfer', $product), [
        'source_business_unit' => User::UNIT_FACTORY,
        'destination_business_unit' => User::UNIT_BALI,
        'quantity' => 4,
    ])->assertRedirect();
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'quantity' => 6,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'quantity' => 4,
    ]);

    $this->post(route('product-stock.transfer', $product), [
        'source_business_unit' => User::UNIT_BALI,
        'destination_business_unit' => User::UNIT_FACTORY,
        'quantity' => 2,
    ])->assertRedirect();
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'quantity' => 8,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);

    $this->post(route('stock-entries.store'), [
        'product_id' => $product->id,
        'source_type' => StockEntry::SOURCE_FACTORY,
        'business_unit' => User::UNIT_BALI,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 3,
        'hpp_unit_cost' => 20000,
        'sale_price_to_bali' => 45000,
        'occurred_at' => '2026-12-23',
    ])->assertRedirect(route('stock-entries.index'));

    $this->assertDatabaseHas('stock_entries', [
        'product_id' => $product->id,
        'source_type' => StockEntry::SOURCE_FACTORY,
        'source_name' => 'PF',
        'business_unit' => User::UNIT_BALI,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 3,
    ]);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 3,
    ]);

    $this->get(route('product-stock.index'))
        ->assertSeeText('Harga jual PF ke PB')
        ->assertSeeText('Stok PF')
        ->assertSeeText('Stok PB')
        ->assertDontSeeText('Tambah stok')
        ->assertSeeText('Tambah lewat SPK')
        ->assertSeeText('Ubah Lokasi')
        ->assertSeeText('Finishing: 8')
        ->assertSeeText('Finishing: 2')
        ->assertSeeInOrder(['Mentah: 3', 'Finishing: 2'])
        ->assertDontSeeText('Mentah: 0')
        ->assertSeeText('Rp 45.000')
        ->assertDontSeeText('Rp 80.000');

    $this->get(route('stock-entries.index'))
        ->assertSeeText('Harga Satuan / unit')
        ->assertSeeText('Harga jual Factory ke Pilar Bali / unit')
        ->assertSeeText('Subcon Kursi')
        ->assertSeeText('Rp 40.000')
        ->assertDontSeeText('Rp 80.000');

    $this->get(route('product-stock.index'))
        ->assertSeeText('Harga jual PF ke PB')
        ->assertSeeText('Rp 45.000')
        ->assertDontSeeText('Rp 80.000');

    $baliAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['product_stock'],
    ]);
    $this->actingAs($baliAdmin)
        ->get(route('product-stock.index'))
        ->assertSeeText('Harga jual PB ke tamu')
        ->assertSeeText('Rp 80.000')
        ->assertDontSeeText('Rp 45.000');
});

test('PB admins cannot access SPK stock and direct stock additions are unavailable', function () {
    $baliAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['product_stock'],
    ]);
    $product = Product::factory()->create();

    $this->actingAs($baliAdmin)
        ->get(route('stock-entries.index'))
        ->assertForbidden();

    $this->post("/product-stock/{$product->id}/add", ['quantity' => 1])
        ->assertNotFound();
});

test('owners can access SPK stock while using the PF workspace', function () {
    $owner = User::factory()->owner()->create();

    $this->actingAs($owner)
        ->put(route('admin.business-unit-preferences.update'), [
            'business_unit' => User::UNIT_FACTORY,
        ]);

    $response = $this->actingAs($owner)
        ->get(route('stock-entries.index'))
        ->assertSeeText('Buat SPK Stock')
        ->assertSeeText('Harga jual Factory ke Pilar Bali per unit')
        ->assertSeeText('Harga Satuan per unit')
        ->assertSee('data-stock-entry-subcontractor-field', false)
        ->assertSee('data-stock-entry-subcontractor', false);

    expect(preg_match('/data-stock-entry-subcontractor-field\s+hidden/', $response->getContent()))->toBe(1)
        ->and(preg_match('/data-stock-entry-subcontractor\s+disabled/', $response->getContent()))->toBe(1);
});

test('SPK stock rejects inactive subcontractors without changing stock or PF price', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['stock_entries'],
    ]);
    $product = Product::factory()->create(['factory_sale_price' => 30000]);
    $subcontractor = Subcontractor::factory()->create(['is_active' => false]);

    $this->actingAs($factoryAdmin)
        ->from(route('stock-entries.index'))
        ->post(route('stock-entries.store'), [
            'product_id' => $product->id,
            'source_type' => StockEntry::SOURCE_SUBCONTRACTOR,
            'subcontractor_id' => $subcontractor->id,
            'business_unit' => User::UNIT_FACTORY,
            'stock_stage' => ProductStock::STAGE_FINISHED,
            'quantity' => 2,
            'hpp_unit_cost' => 18000,
            'sale_price_to_bali' => 40000,
            'occurred_at' => '2026-12-23',
        ])
        ->assertRedirect(route('stock-entries.index'))
        ->assertSessionHasErrors([
            'subcontractor_id' => 'Subcon yang dipilih tidak aktif atau tidak ditemukan.',
        ]);

    $this->assertDatabaseCount('stock_entries', 0);
    $this->assertDatabaseCount('product_stocks', 0);
    $this->assertDatabaseHas('products', [
        'id' => $product->id,
        'factory_sale_price' => 30000,
    ]);
});

test('SPK stock requires a subcontractor when its source is a subcontractor', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['stock_entries'],
    ]);
    $product = Product::factory()->create(['factory_sale_price' => 30000]);

    $this->actingAs($factoryAdmin)
        ->from(route('stock-entries.index'))
        ->post(route('stock-entries.store'), [
            'product_id' => $product->id,
            'source_type' => StockEntry::SOURCE_SUBCONTRACTOR,
            'business_unit' => User::UNIT_FACTORY,
            'stock_stage' => ProductStock::STAGE_FINISHED,
            'quantity' => 2,
            'hpp_unit_cost' => 18000,
            'sale_price_to_bali' => 40000,
            'occurred_at' => '2026-12-23',
        ])
        ->assertRedirect(route('stock-entries.index'))
        ->assertSessionHasErrors([
            'subcontractor_id' => 'Pilih subcon sebagai sumber stok.',
        ]);

    $this->assertDatabaseCount('stock_entries', 0);
    $this->assertDatabaseCount('product_stocks', 0);
});

test('stock losses deduct stock and record an SPK reference', function () {
    $this->travelTo('2026-12-23 10:00:00');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['stock_losses'],
    ]);
    $product = Product::factory()->create([
        'name' => 'Lost Stock Chair',
        'factory_sale_price' => 40000,
    ]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 5,
    ]);
    view()->share('activeBusinessUnit', User::UNIT_FACTORY);

    $this->actingAs($factoryAdmin)
        ->get(route('stock-losses.index'))
        ->assertSee('data-stock-stages="finished"', false);

    $this->actingAs($factoryAdmin)
        ->from(route('stock-losses.index'))
        ->post(route('stock-losses.store'), [
            'product_id' => $product->id,
            'stock_stage' => ProductStock::STAGE_RAW,
            'quantity' => 1,
            'loss_type' => 'Rusak',
            'occurred_at' => '2026-12-23',
        ])
        ->assertSessionHasErrors('stock_stage');

    $this->assertDatabaseCount('stock_losses', 0);
    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 5,
    ]);

    $this->actingAs($factoryAdmin)
        ->post(route('stock-losses.store'), [
            'product_id' => $product->id,
            'stock_stage' => ProductStock::STAGE_FINISHED,
            'quantity' => 3,
            'loss_type' => 'Rusak',
            'occurred_at' => '2026-12-23',
            'note' => 'Kaki kursi patah',
        ])
        ->assertRedirect(route('stock-losses.index'));

    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);
    $this->assertDatabaseHas('stock_losses', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 3,
        'loss_type' => 'Rusak',
        'occurred_at' => '2026-12-23 00:00:00',
        'note' => 'Kaki kursi patah',
    ]);
    $loss = StockLoss::query()->firstOrFail();
    expect($loss->reference_number)->toStartWith('KRG-20261223-');

    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 4,
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('stock-losses.index'))
        ->assertSee('data-stock-stages="finished,raw"', false);

    $this->actingAs($factoryAdmin)
        ->post(route('stock-losses.store'), [
            'product_id' => $product->id,
            'stock_stage' => ProductStock::STAGE_RAW,
            'quantity' => 1,
            'loss_type' => 'Hilang',
            'occurred_at' => '2026-12-23',
        ])
        ->assertRedirect(route('stock-losses.index'));

    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_RAW,
        'quantity' => 3,
    ]);

    $this->post(route('stock-losses.store'), [
        'product_id' => $product->id,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 4,
        'loss_type' => 'Hilang',
        'occurred_at' => '2026-12-23',
    ])
        ->assertSessionHasErrors('quantity');

    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 2,
    ]);
    expect(StockLoss::query()->count())->toBe(2);
});

test('stock transfer rejects unavailable quantities without changing either balance', function () {
    $admin = User::factory()->admin()->create(['accessible_menus' => ['product_stock']]);
    $product = Product::factory()->create(['factory_sale_price' => 40000]);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'quantity' => 2,
    ]);

    $this->actingAs($admin)
        ->from(route('product-stock.index'))
        ->post(route('product-stock.transfer', $product), [
            'source_business_unit' => User::UNIT_FACTORY,
            'destination_business_unit' => User::UNIT_BALI,
            'quantity' => 3,
        ])
        ->assertRedirect(route('product-stock.index'))
        ->assertSessionHasErrors([
            'quantity' => 'Saldo stok Factory hanya 2 unit; jumlah yang diminta 3 unit.',
        ]);

    $this->assertDatabaseHas('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'quantity' => 2,
    ]);
    $this->assertDatabaseMissing('product_stocks', [
        'product_id' => $product->id,
        'business_unit' => User::UNIT_BALI,
    ]);
});

test('owner only sees the active unit price on the stock list', function () {
    $owner = User::factory()->owner()->create();
    Product::factory()->create([
        'name' => 'Product with separate prices',
        'price' => 80000,
        'factory_sale_price' => 40000,
    ]);

    $this->actingAs($owner)
        ->get(route('product-stock.index', ['availability' => 'all']))
        ->assertSeeText('Harga jual PB ke tamu')
        ->assertSeeText('Stok PF')
        ->assertSeeText('Stok PB')
        ->assertDontSeeText('Buat SPK Stock')
        ->assertSeeText('Rp 80.000')
        ->assertDontSeeText('Rp 40.000');

    $this->actingAs($owner)
        ->put(route('admin.business-unit-preferences.update'), [
            'business_unit' => User::UNIT_FACTORY,
        ]);

    $this->actingAs($owner)
        ->get(route('product-stock.index', ['availability' => 'all']))
        ->assertSeeText('Harga jual PF ke PB')
        ->assertSeeText('Stok PF')
        ->assertSeeText('Stok PB')
        ->assertSeeText('Buat SPK Stock')
        ->assertSeeText('Rp 40.000')
        ->assertDontSeeText('Rp 80.000');
});

test('empty Factory and Bali stock balances display a dash', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['product_stock'],
    ]);
    $product = Product::factory()->create(['name' => 'Empty Stock Product']);

    $response = $this->actingAs($factoryAdmin)
        ->get(route('product-stock.index', ['availability' => 'all']));

    preg_match(
        '/<tr>.*?'.preg_quote($product->name, '/').'.*?<\/tr>/s',
        $response->getContent(),
        $productRow,
    );

    expect($productRow)->not->toBeEmpty()
        ->and(substr_count($productRow[0], '<div>-</div>'))->toBe(2);
});

test('stock product names open read-only details for Factory stock admins', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['product_stock'],
    ]);
    $product = Product::factory()->create(['name' => 'Stock Detail Chair']);
    ProductStock::create([
        'product_id' => $product->id,
        'business_unit' => User::UNIT_FACTORY,
        'stock_stage' => ProductStock::STAGE_FINISHED,
        'quantity' => 3,
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('product-stock.index'))
        ->assertSee(route('product-stock.products.show', $product), false);

    $this->get(route('product-stock.products.show', $product))
        ->assertOk()
        ->assertSeeText('Stock Detail Chair')
        ->assertSeeText('Kembali ke Stok Produk')
        ->assertDontSee(route('products.edit', $product), false)
        ->assertDontSee(route('products.index'), false);

    $catalogAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['products'],
    ]);

    $this->actingAs($catalogAdmin)
        ->get(route('product-stock.products.show', $product))
        ->assertForbidden();
});

test('stock products can have their main photo added or replaced from the stock list', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['product_stock'],
    ]);
    $existingImagePath = 'catalog/products/stock-chair-before.png';
    $stockProduct = Product::factory()->create([
        'name' => 'Photo Stock Chair',
        'image' => $existingImagePath,
    ]);
    $productWithoutImage = Product::factory()->create([
        'name' => 'Photo Missing Chair',
        'image' => null,
    ]);
    ProductStock::create([
        'product_id' => $stockProduct->id,
        'business_unit' => User::UNIT_FACTORY,
        'quantity' => 3,
    ]);
    Storage::disk('public')->put($existingImagePath, 'old catalog image');

    $this->actingAs($factoryAdmin)
        ->get(route('product-stock.index'))
        ->assertSeeText('Edit foto')
        ->assertSeeInOrder([
            'src="'.asset('storage/'.$existingImagePath).'"',
            '<a href="'.route('product-stock.products.show', $stockProduct).'">'.$stockProduct->name.'</a>',
        ], false)
        ->assertDontSeeText($productWithoutImage->name);
    $this->get(route('product-stock.index', ['availability' => 'all']))
        ->assertSeeText('Tambah foto')
        ->assertSee(route('product-stock.image.update', $productWithoutImage), false);

    $createImage = fn (string $filename): UploadedFile => UploadedFile::fake()->createWithContent(
        $filename,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'),
    );
    $this->patch(route('product-stock.image.update', $stockProduct), [
        'image' => $createImage('stock-chair-finished.png'),
    ])->assertRedirect()
        ->assertSessionHas('success', 'Foto produk berhasil diperbarui.');
    $this->patch(route('product-stock.image.update', $productWithoutImage), [
        'image' => $createImage('missing-chair-finished.png'),
    ])->assertRedirect();

    $stockImagePath = $stockProduct->fresh()->image;
    $missingProductImagePath = $productWithoutImage->fresh()->image;
    expect($stockImagePath)->toStartWith('catalog/products/')
        ->and($missingProductImagePath)->toStartWith('catalog/products/');
    Storage::disk('public')->assertExists([$stockImagePath, $missingProductImagePath]);
    Storage::disk('public')->assertMissing($existingImagePath);

    $this->get(route('product-stock.index', ['availability' => 'all']))
        ->assertSee('src="'.asset('storage/'.$stockImagePath).'"', false)
        ->assertSee('src="'.asset('storage/'.$missingProductImagePath).'"', false);
});

test('users without Stock Produk access cannot update a product photo', function () {
    Storage::fake('public');
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);
    $product = Product::factory()->create([
        'image' => 'catalog/products/restricted-chair.png',
    ]);
    Storage::disk('public')->put($product->image, 'existing catalog image');

    $this->actingAs($salesAdmin)
        ->patch(route('product-stock.image.update', $product), [
            'image' => UploadedFile::fake()->createWithContent(
                'restricted-chair.png',
                base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'),
            ),
        ])
        ->assertForbidden();

    expect($product->fresh()->image)->toBe('catalog/products/restricted-chair.png');
    Storage::disk('public')->assertExists($product->image);
    expect(Storage::disk('public')->allFiles('catalog/products'))->toBe([$product->image]);
});

test('Stock Produk creates a catalog product without price or stock', function () {
    Storage::fake('public');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['product_stock'],
    ]);
    $mainImage = UploadedFile::fake()->createWithContent(
        'catalog-main.png',
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'),
    );

    $this->actingAs($factoryAdmin)
        ->post(route('product-stock.products.store'), [
            'name' => 'Unpriced Catalog Chair',
            'dimensions' => '40 x 50 x 60',
            'image' => $mainImage,
        ])
        ->assertRedirect(route('product-stock.index', ['availability' => 'all']))
        ->assertSessionHas('success', 'Produk berhasil ditambahkan ke katalog tanpa menambah stok.');

    $product = Product::query()->where('name', 'Unpriced Catalog Chair')->firstOrFail();
    expect($product->dimensions)->toBe('40x50x60')
        ->and($product->price)->toBeNull()
        ->and($product->factory_sale_price)->toBeNull()
        ->and($product->mockupPaths())->toBe([]);
    Storage::disk('public')->assertExists($product->image);
    $this->assertDatabaseCount('product_stocks', 0);
    $this->assertDatabaseCount('stock_entries', 0);

    $this->get(route('product-stock.index', ['availability' => 'all']))
        ->assertSeeText('Unpriced Catalog Chair')
        ->assertSeeText('Belum diisi')
        ->assertSee('name="factory_sale_price"', false);
});

test('Stock Produk saves the optional Bali price and reference images without adding stock', function () {
    Storage::fake('public');
    $baliAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['product_stock'],
    ]);
    $createImage = fn (string $filename): UploadedFile => UploadedFile::fake()->createWithContent(
        $filename,
        base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADUlEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'),
    );

    $this->actingAs($baliAdmin)
        ->get(route('product-stock.index'))
        ->assertSeeText('Harga jual ke tamu (opsional)')
        ->assertSee('name="price"', false);

    $this->post(route('product-stock.products.store'), [
        'name' => 'Bali Catalog Table',
        'dimensions' => '80x40x50',
        'image' => $createImage('bali-main.png'),
        'mockups' => [$createImage('bali-reference-1.png')],
        'factory_mockup' => $createImage('bali-reference-2.png'),
        'price' => '82500',
    ])->assertRedirect(route('product-stock.index', ['availability' => 'all']));

    $product = Product::query()->where('name', 'Bali Catalog Table')->firstOrFail();
    expect((float) $product->price)->toBe(82500.0)
        ->and($product->factory_sale_price)->toBeNull()
        ->and($product->mockupPaths())->toHaveCount(1);
    Storage::disk('public')->assertExists([
        $product->image,
        $product->mockupPaths()[0],
        $product->factory_mockup,
    ]);
    $this->assertDatabaseCount('product_stocks', 0);
});

test('Stock Produk requires a main photo and does not create an incomplete product', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['product_stock'],
    ]);

    $this->actingAs($factoryAdmin)
        ->from(route('product-stock.index'))
        ->post(route('product-stock.products.store'), [
            'name' => 'Missing Main Photo',
            'dimensions' => '40x50x60',
        ])
        ->assertRedirect(route('product-stock.index'))
        ->assertSessionHasErrors([
            'image' => 'Unggah foto utama produk.',
        ]);

    $this->assertDatabaseMissing('products', ['name' => 'Missing Main Photo']);
    $this->assertDatabaseCount('product_stocks', 0);
});

test('users without Stock Produk access cannot create catalog products', function () {
    $salesAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['orders'],
    ]);

    $this->actingAs($salesAdmin)
        ->post(route('product-stock.products.store'), [])
        ->assertForbidden();

    $this->assertDatabaseCount('products', 0);
});
