<?php

use App\Models\User;
use App\Models\WoodStock;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('adds wood stock at PF without a required unit price and transfers it to Jangkar', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['wood_stock'],
    ]);

    $this->actingAs($factoryAdmin)
        ->from(route('wood-stocks.index'))
        ->post(route('wood-stocks.store'), [
            'wood_type' => 'Jati',
            'diameter' => '25.50',
            'quantity' => 12,
            'unit_price' => '',
        ])
        ->assertRedirect(route('wood-stocks.index'));

    $woodStock = WoodStock::query()->firstOrFail();

    $this->assertDatabaseHas('wood_stocks', [
        'id' => $woodStock->id,
        'wood_type' => 'Jati',
        'diameter' => '25.50',
        'quantity' => 12,
        'unit_price' => null,
        'location' => WoodStock::LOCATION_FACTORY,
    ]);

    $this->actingAs($factoryAdmin)
        ->from(route('wood-stocks.index'))
        ->post(route('wood-stocks.transfer', $woodStock))
        ->assertRedirect(route('wood-stocks.index'));

    $this->assertDatabaseHas('wood_stocks', [
        'id' => $woodStock->id,
        'location' => WoodStock::LOCATION_JANGKAR,
    ]);

    $this->get(route('wood-stocks.index'))
        ->assertSeeText('Stock Kayu')
        ->assertSeeText('Jangkar')
        ->assertSeeText('12 batang');
});

it('requires valid wood stock details and restricts access to authorized factory users', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['wood_stock'],
    ]);

    $this->actingAs($factoryAdmin)
        ->from(route('wood-stocks.index'))
        ->post(route('wood-stocks.store'), [
            'wood_type' => 'Jati',
            'diameter' => '0',
            'quantity' => '0',
            'unit_price' => '1000',
        ])
        ->assertSessionHasErrors(['diameter', 'quantity']);

    expect(WoodStock::query()->exists())->toBeFalse();

    $unauthorizedFactoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['product_stock'],
    ]);

    $this->actingAs($unauthorizedFactoryAdmin)
        ->get(route('wood-stocks.index'))
        ->assertForbidden();
});

it('does not show factory wood stock to PB admins', function () {
    $baliAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['product_stock', 'wood_stock'],
    ]);

    $this->actingAs($baliAdmin)
        ->get(route('product-stock.index'))
        ->assertOk()
        ->assertDontSeeText('Stock Kayu');

    $this->get(route('wood-stocks.index'))
        ->assertForbidden();
});

it('accepts comma-separated whole prices and displays them without decimal zeros', function () {
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['wood_stock'],
    ]);

    $this->actingAs($factoryAdmin)
        ->from(route('wood-stocks.index'))
        ->post(route('wood-stocks.store'), [
            'wood_type' => 'Mahoni',
            'diameter' => '30',
            'quantity' => 4,
            'unit_price' => '1,000,000',
        ])
        ->assertRedirect(route('wood-stocks.index'));

    $woodStock = WoodStock::query()->firstOrFail();
    expect((float) $woodStock->unit_price)->toBe(1000000.0);

    $this->get(route('wood-stocks.index'))
        ->assertSeeText('Rp 1,000,000')
        ->assertDontSeeText('1,000,000.00')
        ->assertSee('data-money-integer', false);
});
