@extends('layouts.admin')

@section('title', 'SPK Stock')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Operasional</p>
            <h1>SPK Stock</h1>
            <p>Catat sumber, jumlah, harga satuan, dan lokasi stok. Harga jual PF ke PB diisi saat order dibuat karena dapat berbeda untuk setiap pesanan.</p>
        </div>
        <a href="{{ route('product-stock.index') }}" class="btn">Lihat Stock Produk</a>
    </div>

    @if(session('success'))
        <p class="message" role="status">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif

    <div class="card stock-entry-form-card">
        <h2>Buat SPK Stock</h2>
        <form action="{{ route('stock-entries.store') }}" method="POST" class="form-grid stock-entry-create-form">
            @csrf

            <div class="stock-entry-form-field">
                <label for="stock-entry-product">Produk</label>
                <select id="stock-entry-product" name="product_id" required>
                <option value="">Pilih produk</option>
                @foreach($products as $product)
                    <option
                        value="{{ $product->id }}"
                        @selected((string) old('product_id', $selectedProductId) === (string) $product->id)
                    >
                        {{ $product->name }}{{ $product->sku ? ' · '.$product->sku : '' }}
                    </option>
                @endforeach
                </select>
            </div>

            <div class="stock-entry-form-field">
                <label for="stock-entry-source">Sumber stok</label>
                <select id="stock-entry-source" name="source_type" data-stock-entry-source required>
                    <option value="factory" @selected(old('source_type', 'factory') === 'factory')>PF</option>
                    <option value="subcontractor" @selected(old('source_type') === 'subcontractor')>Subcon</option>
                </select>
            </div>

            <div
                class="stock-entry-form-field"
                data-stock-entry-subcontractor-field
                @if(old('source_type', 'factory') !== 'subcontractor') hidden @endif
            >
                <label for="stock-entry-subcontractor">Nama subcon</label>
                <select
                    id="stock-entry-subcontractor"
                    name="subcontractor_id"
                    data-stock-entry-subcontractor
                    @if(old('source_type', 'factory') !== 'subcontractor') disabled @endif
                >
                    <option value="">Pilih subcon</option>
                    @foreach($subcontractors as $subcontractor)
                        <option
                            value="{{ $subcontractor->id }}"
                            @selected((string) old('subcontractor_id') === (string) $subcontractor->id)
                        >
                            {{ $subcontractor->name }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div class="stock-entry-form-field">
                <label for="stock-entry-destination">Lokasi stok masuk</label>
                <select id="stock-entry-destination" name="business_unit" required>
                    <option value="factory" @selected(old('business_unit', 'factory') === 'factory')>Pilar Factory (PF)</option>
                    <option value="bali" @selected(old('business_unit') === 'bali')>Pilar Bali (PB)</option>
                </select>
            </div>

            <div class="stock-entry-form-field">
                <label for="stock-entry-stage">Kondisi stok</label>
                <select id="stock-entry-stage" name="stock_stage" required>
                    <option value="finished" @selected(old('stock_stage', 'finished') === 'finished')>Selesai finishing</option>
                    <option value="raw" @selected(old('stock_stage') === 'raw')>Mentah / belum finishing</option>
                </select>
            </div>

            <div class="stock-entry-form-field stock-entry-quantity-field">
                <label for="stock-entry-quantity">Jumlah unit</label>
                <input
                id="stock-entry-quantity"
                type="number"
                name="quantity"
                min="1"
                max="1000000"
                step="1"
                value="{{ old('quantity') }}"
                required
                >
            </div>

            <div class="stock-entry-form-field stock-entry-hpp-field">
                <label for="stock-entry-hpp">Harga Satuan per unit (Rp)</label>
                <input
                    id="stock-entry-hpp"
                    type="number"
                    name="hpp_unit_cost"
                    min="0"
                    max="9999999999999.99"
                    step="0.01"
                    value="{{ old('hpp_unit_cost') }}"
                    required
                >
            </div>

            <div class="stock-entry-form-field stock-entry-date-field">
                <label for="stock-entry-date">Tanggal SPK</label>
                <input
                id="stock-entry-date"
                type="date"
                name="occurred_at"
                value="{{ old('occurred_at', $today) }}"
                required
                >
            </div>

            <div class="stock-entry-form-field stock-entry-note-field">
                <label for="stock-entry-note">Keterangan</label>
                <textarea id="stock-entry-note" name="note" rows="3" maxlength="2000">{{ old('note') }}</textarea>
            </div>

            <p class="stock-entry-price-note stock-entry-form-field-wide">
                Harga jual PF ke PB dicatat pada order, karena nilainya dapat berbeda untuk setiap pesanan.
            </p>

            <button type="submit" class="btn-primary">Simpan SPK dan Tambah Stok</button>
        </form>
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>No. SPK</th>
                    <th>Tanggal</th>
                    <th>Produk</th>
                    <th>Sumber</th>
                    <th>Jumlah</th>
                    <th>Lokasi / kondisi</th>
                    <th>Harga Satuan / unit</th>
                    <th>Harga jual PF ke PB / unit</th>
                    <th>Dibuat oleh</th>
                </tr>
            </thead>
            <tbody>
                @forelse($entries as $entry)
                    <tr>
                        <td><strong>{{ $entry->reference_number }}</strong></td>
                        <td>{{ $entry->occurred_at->format('M d Y') }}</td>
                        <td>{{ $entry->product?->name ?? '—' }}</td>
                        <td>{{ $entry->source_name }}</td>
                        <td>{{ $entry->quantity }} unit</td>
                        <td>
                            {{ $entry->business_unit === \App\Models\User::UNIT_FACTORY ? 'PF' : 'PB' }}
                            ·
                            {{ $entry->stock_stage === \App\Models\ProductStock::STAGE_RAW ? 'Mentah' : 'Selesai finishing' }}
                        </td>
                        <td>Rp {{ number_format((float) $entry->hpp_unit_cost, 0, ',', '.') }}</td>
                        <td>{{ $entry->sale_price_to_bali !== null ? 'Rp '.number_format((float) $entry->sale_price_to_bali, 0, ',', '.') : 'Diisi saat order' }}</td>
                        <td>{{ $entry->createdBy?->name ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="9">Belum ada SPK Stock.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $entries->links() }}
@endsection
