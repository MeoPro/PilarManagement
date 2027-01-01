@extends('layouts.admin')

@section('title', 'Katalog Produk')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Master data</p>
            <h1>Katalog Produk</h1>
            <p>Katalog adalah master semua produk, termasuk yang belum memiliki stok. Jumlah stok fisik per unit dan tahap produksi tercatat terpisah di Stock Produk.</p>
        </div>
        <a href="{{ route('products.create') }}" class="btn btn-primary">+ Tambah Produk</a>
    </div>

    <form method="GET" action="{{ route('products.index') }}" class="order-list-filters catalog-stock-filter">
        <label for="catalog-stock-filter">Stok</label>
        <select id="catalog-stock-filter" name="stock">
            <option value="all" @selected($stockFilter === 'all')>Semua produk</option>
            <option value="available" @selected($stockFilter === 'available')>Ada stok</option>
            <option value="empty" @selected($stockFilter === 'empty')>Belum ada stok</option>
        </select>
        <button type="submit" class="btn">Terapkan</button>
        <nav class="catalog-stock-menu" aria-label="Filter stok produk">
            <a href="{{ route('products.index', ['stock' => 'all']) }}" @if($stockFilter === 'all') aria-current="page" @endif>Semua produk</a>
            <a href="{{ route('products.index', ['stock' => 'available']) }}" @if($stockFilter === 'available') aria-current="page" @endif>Ada stok</a>
            <a href="{{ route('products.index', ['stock' => 'empty']) }}" @if($stockFilter === 'empty') aria-current="page" @endif>Belum ada stok</a>
        </nav>
    </form>

    @if(session('success'))
        <p class="message" role="status">{{ session('success') }}</p>
    @endif

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>SKU</th>
                    <th>Foto</th>
                    <th>Produk</th>
                    <th>Kategori</th>
                    <th>Ukuran</th>
                    <th>Warna</th>
                    <th>Harga jual PB ke tamu</th>
                    <th>Stok</th>
                    @if($showFactorySalePrice)
                        <th>Harga jual PF ke PB</th>
                    @endif
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse($products as $product)
                    @php($baliRawStock = $product->stockBalances->where('business_unit', \App\Models\User::UNIT_BALI)->where('stock_stage', \App\Models\ProductStock::STAGE_RAW)->sum('quantity'))
                    @php($baliFinishedStock = $product->stockBalances->where('business_unit', \App\Models\User::UNIT_BALI)->where('stock_stage', \App\Models\ProductStock::STAGE_FINISHED)->sum('quantity'))
                    @php($factoryRawStock = $product->stockBalances->where('business_unit', \App\Models\User::UNIT_FACTORY)->where('stock_stage', \App\Models\ProductStock::STAGE_RAW)->sum('quantity'))
                    @php($factoryFinishedStock = $product->stockBalances->where('business_unit', \App\Models\User::UNIT_FACTORY)->where('stock_stage', \App\Models\ProductStock::STAGE_FINISHED)->sum('quantity'))
                    <tr>
                        <td>{{ $product->sku ?? '—' }}</td>
                        <td>
                            @if($product->image)
                                <img
                                    class="product-catalog-photo"
                                    src="{{ asset('storage/'.$product->image) }}"
                                    alt="Foto {{ $product->name }}"
                                    loading="lazy"
                                >
                            @else
                                <span class="muted">Belum ada foto</span>
                            @endif
                        </td>
                        <td>
                            <a href="{{ route('products.show', $product) }}">{{ $product->name }}</a>
                        </td>
                        <td>{{ $product->category?->name ?? '—' }}</td>
                        <td>{{ $product->dimensions ?? '—' }}</td>
                        <td>{{ implode(', ', $product->colors ?? []) ?: '—' }}</td>
                        <td>{{ $product->price !== null ? 'Rp '.number_format((float) $product->price, 0, '.', ',') : '—' }}</td>
                        <td>
                            <span>PB · Mentah {{ $baliRawStock }}</span>
                            <small>PB · Finishing {{ $baliFinishedStock }}</small>
                            <small>PF · Mentah {{ $factoryRawStock }}</small>
                            <small>PF · Finishing {{ $factoryFinishedStock }}</small>
                        </td>
                        @if($showFactorySalePrice)
                            <td>{{ $product->factory_sale_price !== null ? 'Rp '.number_format((float) $product->factory_sale_price, 0, ',', '.') : '—' }}</td>
                        @endif
                        <td>
                            <a
                                href="{{ route('products.edit', $product) }}"
                                class="btn btn-warning"
                                aria-label="Ubah {{ $product->name }}"
                            >
                                <x-layout.icon name="pencil" />
                            </a>
                            <form
                                action="{{ route('products.destroy', $product) }}"
                                method="POST"
                                class="inline-form"
                                onsubmit="return confirm('Hapus produk katalog ini?')"
                            >
                                @csrf
                                @method('DELETE')
                                <button
                                    type="submit"
                                    class="btn btn-danger icon-button"
                                    aria-label="Hapus {{ $product->name }}"
                                    title="Hapus produk"
                                >
                                    <x-layout.icon name="trash" />
                                </button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $showFactorySalePrice ? 10 : 9 }}">Belum ada produk katalog.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $products->links() }}
@endsection
