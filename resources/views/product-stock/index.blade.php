@extends('layouts.admin')

@section('title', 'Stock Produk')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Operasional</p>
            <h1>Stock Produk</h1>
            <p>Stock Produk mencatat jumlah fisik per unit dan tahap produksi; berbeda dari Katalog Produk yang berisi master semua produk, termasuk yang belum memiliki stok. Penambahan stok tetap dicatat melalui SPK Stock; gunakan Ubah Lokasi untuk memindahkan unit antara Factory dan Bali.</p>
        </div>
        <div class="product-stock-header-actions">
            @if($showFactoryPrice)
                <a href="{{ route('stock-entries.index') }}" class="btn btn-primary">Buat SPK Stock</a>
            @endif
            <details class="product-stock-create-details">
                <summary class="btn btn-primary">Tambah Produk Baru</summary>
                <form
                    action="{{ route('product-stock.products.store') }}"
                    method="POST"
                    enctype="multipart/form-data"
                    class="form-grid stock-entry-create-form"
                >
                    @csrf
                    <div class="stock-entry-form-field">
                        <label for="stock-product-name">Nama produk</label>
                        <input id="stock-product-name" type="text" name="name" value="{{ old('name') }}" maxlength="255" required>
                    </div>
                    <div class="stock-entry-form-field">
                        <label for="stock-product-dimensions">Ukuran</label>
                        <input id="stock-product-dimensions" type="text" name="dimensions" value="{{ old('dimensions') }}" maxlength="100" placeholder="P x L x T" required>
                    </div>
                    <div class="stock-entry-form-field">
                        <label for="stock-product-image">Foto utama</label>
                        <input id="stock-product-image" type="file" name="image" accept="image/jpeg,image/png,image/webp" required>
                        <small>Maks. 5 MB · JPG, PNG, atau WebP</small>
                    </div>
                    <div class="stock-entry-form-field">
                        <label for="stock-product-mockup">Gambar 1 (opsional)</label>
                        <input id="stock-product-mockup" type="file" name="mockups[]" accept="image/jpeg,image/png,image/webp">
                        <small>Maks. 5 MB · JPG, PNG, atau WebP</small>
                    </div>
                    <div class="stock-entry-form-field">
                        <label for="stock-product-factory-mockup">Gambar 2 (opsional)</label>
                        <input id="stock-product-factory-mockup" type="file" name="factory_mockup" accept="image/jpeg,image/png,image/webp">
                        <small>Maks. 5 MB · JPG, PNG, atau WebP</small>
                    </div>
                    <div class="stock-entry-form-field">
                        @if($showFactoryPrice)
                            <label for="stock-product-price">Harga jual Factory ke Pilar Bali (opsional)</label>
                            <input id="stock-product-price" type="number" name="factory_sale_price" min="0" max="9999999999999.99" step="0.01" value="{{ old('factory_sale_price') }}">
                        @else
                            <label for="stock-product-price">Harga jual ke tamu (opsional)</label>
                            <input id="stock-product-price" type="number" name="price" min="0" max="9999999999999.99" step="0.01" value="{{ old('price') }}">
                        @endif
                    </div>
                    <small class="stock-entry-form-field-wide">Form ini hanya membuat produk katalog dan tidak menambahkan jumlah stok.</small>
                    <button type="submit" class="btn-primary">Simpan Produk</button>
                </form>
            </details>
        </div>
    </div>

    @if(session('success'))
        <p class="message" role="status">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif

    <div class="product-stock-filter-bar">
        <nav class="employee-filter-tabs product-stock-filter-tabs" aria-label="Filter stok produk">
            <a class="employee-filter-tab {{ !$showAllProducts ? 'is-active' : '' }}" href="{{ route('product-stock.index') }}" @if(!$showAllProducts) aria-current="page" @endif>Ada stok</a>
            <a class="employee-filter-tab {{ $showAllProducts ? 'is-active' : '' }}" href="{{ route('product-stock.index', ['availability' => 'all']) }}" @if($showAllProducts) aria-current="page" @endif>Semua produk</a>
        </nav>
        @if($showAllProducts)
            <small>Semua produk tampil agar dapat dipilih saat membuat SPK Stock.</small>
        @else
            <small>Menampilkan produk dengan stok Bali atau Factory di atas 0.</small>
        @endif
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>Produk</th>
                    <th>Kategori</th>
                    <th>Ukuran</th>
                    @if($showBaliPrice || $showFactoryPrice)
                        <th>{{ $showBaliPrice ? 'Harga jual PB ke tamu' : 'Harga jual PF ke PB' }}</th>
                    @endif
                    <th>Stok PF</th>
                    <th>Stok PB</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse($products as $product)
                    @php($factoryRawStock = $product->stockBalances->firstWhere(fn ($stock) => $stock->business_unit === \App\Models\User::UNIT_FACTORY && $stock->stock_stage === \App\Models\ProductStock::STAGE_RAW))
                    @php($factoryFinishedStock = $product->stockBalances->firstWhere(fn ($stock) => $stock->business_unit === \App\Models\User::UNIT_FACTORY && $stock->stock_stage === \App\Models\ProductStock::STAGE_FINISHED))
                    @php($baliRawStock = $product->stockBalances->firstWhere(fn ($stock) => $stock->business_unit === \App\Models\User::UNIT_BALI && $stock->stock_stage === \App\Models\ProductStock::STAGE_RAW))
                    @php($baliFinishedStock = $product->stockBalances->firstWhere(fn ($stock) => $stock->business_unit === \App\Models\User::UNIT_BALI && $stock->stock_stage === \App\Models\ProductStock::STAGE_FINISHED))
                    @php($factoryStockQuantity = (int) $product->stockBalances->where('business_unit', \App\Models\User::UNIT_FACTORY)->sum('quantity'))
                    @php($defaultStockSource = $factoryStockQuantity > 0 ? 'factory' : 'bali')
                    <tr>
                        <td>
                            <div class="product-stock-product-identity">
                                @if(filled($product->image))
                                    <img
                                        class="product-stock-main-image"
                                        src="{{ asset('storage/'.$product->image) }}"
                                        alt="Foto produk {{ $product->name }}"
                                        loading="lazy"
                                    >
                                @else
                                    <span class="product-stock-main-image product-stock-main-image-empty" aria-hidden="true">
                                        <x-layout.icon name="products" />
                                    </span>
                                @endif
                                <div class="product-stock-product-details">
                                    <strong>
                                        <a href="{{ route('product-stock.products.show', $product) }}">{{ $product->name }}</a>
                                    </strong>
                                    @if($product->sku)
                                        <small>{{ $product->sku }}</small>
                                    @endif
                                    <details class="product-stock-image-editor">
                                        <summary class="btn">{{ filled($product->image) ? 'Edit foto' : 'Tambah foto' }}</summary>
                                        <form
                                            action="{{ route('product-stock.image.update', $product) }}"
                                            method="POST"
                                            enctype="multipart/form-data"
                                            class="product-stock-image-form"
                                        >
                                            @csrf
                                            @method('PATCH')
                                            <label for="product-main-image-{{ $product->id }}">Foto utama / produk jadi</label>
                                            <input
                                                id="product-main-image-{{ $product->id }}"
                                                type="file"
                                                name="image"
                                                accept="image/jpeg,image/png,image/webp"
                                                required
                                            >
                                            <small>Maks. 5 MB · JPG, PNG, atau WebP</small>
                                            <button type="submit" class="btn btn-primary">Simpan foto</button>
                                        </form>
                                    </details>
                                </div>
                            </div>
                        </td>
                        <td>{{ $product->category?->name ?? '—' }}</td>
                        <td>{{ $product->dimensions ?? '—' }}</td>
                        @if($showBaliPrice)
                            <td>
                                @if($product->price !== null)
                                    Rp {{ number_format((float) $product->price, 0, ',', '.') }}
                                @else
                                    <span class="muted">Belum diisi</span>
                                @endif
                            </td>
                        @elseif($showFactoryPrice)
                            <td>
                                @if($product->factory_sale_price !== null)
                                    Rp {{ number_format((float) $product->factory_sale_price, 0, ',', '.') }}
                                @else
                                    <span class="muted">Belum diisi</span>
                                @endif
                            </td>
                        @endif
                        <td>
                            @if((int) ($factoryRawStock?->quantity ?? 0) > 0)
                                <div>Mentah: {{ $factoryRawStock->quantity }}</div>
                            @endif
                            @if((int) ($factoryFinishedStock?->quantity ?? 0) > 0)
                                <div>Finishing: {{ $factoryFinishedStock->quantity }}</div>
                            @endif
                            @if((int) ($factoryRawStock?->quantity ?? 0) === 0 && (int) ($factoryFinishedStock?->quantity ?? 0) === 0)
                                <div>-</div>
                            @endif
                        </td>
                        <td>
                            @if((int) ($baliRawStock?->quantity ?? 0) > 0)
                                <div>Mentah: {{ $baliRawStock->quantity }}</div>
                            @endif
                            @if((int) ($baliFinishedStock?->quantity ?? 0) > 0)
                                <div>Finishing: {{ $baliFinishedStock->quantity }}</div>
                            @endif
                            @if((int) ($baliRawStock?->quantity ?? 0) === 0 && (int) ($baliFinishedStock?->quantity ?? 0) === 0)
                                <div>-</div>
                            @endif
                        </td>
                        <td>
                            <div class="product-stock-actions">
                                @if($showFactoryPrice && (int) ($factoryRawStock?->quantity ?? 0) > 0)
                                    <details>
                                        <summary class="btn btn-secondary">Ubah Status</summary>
                                        <form action="{{ route('product-stock.finish', $product) }}" method="POST" class="product-stock-quantity-form">
                                            @csrf
                                            <small>Tersedia {{ $factoryRawStock->quantity }} unit. Jumlah stok mentah yang dipilih akan masuk ke order finishing Borongan.</small>
                                            <label class="sr-only" for="finish-stock-{{ $product->id }}">Jumlah stok mentah {{ $product->name }} untuk finishing</label>
                                            <input id="finish-stock-{{ $product->id }}" type="number" name="quantity" min="1" max="{{ $factoryRawStock->quantity }}" step="1" required>
                                            <button type="submit" class="btn primary">Buat order finishing</button>
                                        </form>
                                    </details>
                                @endif
                                @if($showFactoryPrice)
                                    <a href="{{ route('stock-entries.index', ['product_id' => $product->id]) }}" class="btn btn-primary">Tambah lewat SPK</a>
                                @endif
                                <details>
                                    <summary class="btn btn-secondary">Ubah Lokasi</summary>
                                    <form
                                        action="{{ route('product-stock.transfer', $product) }}"
                                        method="POST"
                                        class="product-stock-quantity-form"
                                        data-stock-transfer-form
                                    >
                                        @csrf
                                        <label for="stock-transfer-stage-{{ $product->id }}">Kondisi stok</label>
                                        <select id="stock-transfer-stage-{{ $product->id }}" name="stock_stage" data-stock-source-stage required>
                                            <option value="finished">Selesai finishing</option>
                                            <option value="raw">Selesai produksi, belum finishing</option>
                                        </select>
                                        <label for="stock-transfer-destination-stage-{{ $product->id }}">Kondisi tujuan</label>
                                        <select id="stock-transfer-destination-stage-{{ $product->id }}" name="destination_stock_stage" data-stock-destination-stage required>
                                            <option value="finished">Selesai finishing</option>
                                            <option value="raw">Selesai produksi, belum finishing</option>
                                        </select>
                                        <label for="stock-source-{{ $product->id }}">Dari</label>
                                        <select id="stock-source-{{ $product->id }}" name="source_business_unit" required>
                                            <option value="factory" @selected($defaultStockSource === 'factory')>Factory</option>
                                            <option value="bali" @selected($defaultStockSource === 'bali')>Bali</option>
                                        </select>
                                        <label for="stock-destination-{{ $product->id }}">Ke</label>
                                        <select id="stock-destination-{{ $product->id }}" name="destination_business_unit" required>
                                            <option value="bali" @selected($defaultStockSource === 'factory')>Bali</option>
                                            <option value="factory" @selected($defaultStockSource === 'bali')>Factory</option>
                                        </select>
                                        <label class="sr-only" for="stock-transfer-quantity-{{ $product->id }}">
                                            Jumlah {{ $product->name }} yang dipindahkan
                                        </label>
                                        <input
                                            id="stock-transfer-quantity-{{ $product->id }}"
                                            type="number"
                                            name="quantity"
                                            min="1"
                                            max="1000000"
                                            step="1"
                                            required
                                        >
                                        <button type="submit" class="btn">Pindahkan</button>
                                    </form>
                                </details>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ 6 + (int) $showBaliPrice + (int) $showFactoryPrice }}">{{ $showAllProducts ? 'Belum ada produk katalog.' : 'Belum ada produk dengan stok tersedia.' }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $products->links() }}
@endsection
