@extends('layouts.admin')

@section('title', 'Detail Produk')

@section('content')
    <div class="page-heading product-detail-heading">
        <div>
            <p class="page-eyebrow">Katalog Produk</p>
            <h1>{{ $product->name }}</h1>
            <p>Ringkasan produk, harga, dan ketersediaan stok.</p>
        </div>
        <div class="actions">
            @if($fromProductStock)
                <a href="{{ route('product-stock.index') }}" class="btn">Kembali ke Stok Produk</a>
            @else
                <a href="{{ route('products.edit', $product) }}" class="btn btn-primary">Edit Produk</a>
                <a href="{{ route('products.index') }}" class="btn">Kembali ke Katalog</a>
            @endif
        </div>
    </div>

    <div class="product-detail-layout">
        <section class="card product-detail-gallery-card" aria-label="Galeri produk">
            <div class="product-detail-main-image">
                @if($product->image)
                    <img src="{{ asset('storage/'.$product->image) }}" alt="Foto produk {{ $product->name }}">
                @else
                    <div class="product-detail-empty-image">Belum ada foto produk</div>
                @endif
            </div>

            <div class="product-detail-gallery-heading">
                <div>
                    <p class="page-eyebrow">Galeri</p>
                    <h2>Gambar Produk</h2>
                </div>
                <span>{{ count($product->mockupPaths()) + ($product->factory_mockup ? 1 : 0) }} mockup</span>
            </div>

            <div class="product-detail-mockups">
                @forelse($product->mockupPaths() as $mockupPath)
                    <figure>
                        <img src="{{ asset('storage/'.$mockupPath) }}" alt="Mockup PB {{ $product->name }}" loading="lazy">
                        <figcaption>Mockup PB</figcaption>
                    </figure>
                @empty
                    <p class="product-detail-empty-mockup">Belum ada mockup PB.</p>
                @endforelse

                @if($product->factory_mockup)
                    <figure>
                        <img src="{{ asset('storage/'.$product->factory_mockup) }}" alt="Mockup PF {{ $product->name }}" loading="lazy">
                        <figcaption>Mockup PF</figcaption>
                    </figure>
                @else
                    <p class="product-detail-empty-mockup">Belum ada mockup PF.</p>
                @endif
            </div>
        </section>

        <div class="product-detail-sidebar">
            <section class="card product-detail-info-card">
                <div class="product-detail-title-row">
                    <div>
                        <p class="page-eyebrow">Informasi Produk</p>
                        <h2>{{ $product->name }}</h2>
                    </div>
                    <span class="product-detail-category">{{ $product->category?->name ?? 'Tanpa kategori' }}</span>
                </div>

                <dl class="product-detail-info-grid">
                    <div>
                        <dt>SKU</dt>
                        <dd>{{ $product->sku ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Ukuran (P × L × T)</dt>
                        <dd>{{ $product->dimensions ?? '—' }}</dd>
                    </div>
                    <div class="product-detail-info-wide">
                        <dt>Warna</dt>
                        <dd>{{ implode(', ', $product->colors ?? []) ?: '—' }}</dd>
                    </div>
                </dl>

                <div class="product-detail-prices">
                    <div>
                        <span>Harga jual PB ke tamu</span>
                        <strong>{{ $product->price !== null ? 'Rp '.number_format((float) $product->price, 0, ',', '.') : 'Belum diisi' }}</strong>
                        <small>per unit</small>
                    </div>
                    @if($showFactorySalePrice)
                        <div>
                            <span>Harga jual PF ke PB</span>
                            <strong>{{ $product->factory_sale_price !== null ? 'Rp '.number_format((float) $product->factory_sale_price, 0, ',', '.') : '—' }}</strong>
                            <small>per unit</small>
                        </div>
                    @endif
                </div>
            </section>

            <section class="card product-detail-stock-card">
                <div class="product-detail-section-heading">
                    <div>
                        <p class="page-eyebrow">Ketersediaan</p>
                        <h2>Stok Produk</h2>
                    </div>
                    <a class="product-detail-stock-link" href="{{ route('product-stock.index') }}">Lihat stok</a>
                </div>
                <div class="product-detail-stock-grid">
                    <div><span>PB · Mentah</span><strong>{{ (int) ($product->stockBalances->firstWhere(fn ($stock) => $stock->business_unit === \App\Models\User::UNIT_BALI && $stock->stock_stage === \App\Models\ProductStock::STAGE_RAW)?->quantity ?? 0) }}</strong></div>
                    <div><span>PB · Finishing</span><strong>{{ (int) ($product->stockBalances->firstWhere(fn ($stock) => $stock->business_unit === \App\Models\User::UNIT_BALI && $stock->stock_stage === \App\Models\ProductStock::STAGE_FINISHED)?->quantity ?? 0) }}</strong></div>
                    <div><span>PF · Mentah</span><strong>{{ (int) ($product->stockBalances->firstWhere(fn ($stock) => $stock->business_unit === \App\Models\User::UNIT_FACTORY && $stock->stock_stage === \App\Models\ProductStock::STAGE_RAW)?->quantity ?? 0) }}</strong></div>
                    <div><span>PF · Finishing</span><strong>{{ (int) ($product->stockBalances->firstWhere(fn ($stock) => $stock->business_unit === \App\Models\User::UNIT_FACTORY && $stock->stock_stage === \App\Models\ProductStock::STAGE_FINISHED)?->quantity ?? 0) }}</strong></div>
                </div>
            </section>
        </div>
    </div>
@endsection
