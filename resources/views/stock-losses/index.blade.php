@extends('layouts.admin')

@section('title', 'Kerugian Stok')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Finance</p>
            <h1>Kerugian Stok</h1>
            <p>Catatan SPK kerugian untuk stok hilang, rusak, cacat, atau kondisi lain.</p>
        </div>
    </div>

    @if(session('success'))
        <p class="message" role="status">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif

    <div class="card stock-loss-form-card">
        <h2>Buat SPK Kerugian</h2>
        <form action="{{ route('stock-losses.store') }}" method="POST" class="form-grid stock-loss-create-form">
            @csrf
            <div class="stock-loss-form-field">
                <label for="stock-loss-product">Produk</label>
                <select id="stock-loss-product" name="product_id" data-stock-loss-product required>
                <option value="">Pilih produk</option>
                @foreach($products as $product)
                    <option
                        value="{{ $product->id }}"
                        data-stock-stages="{{ $product->stockBalances->pluck('stock_stage')->sort()->implode(',') }}"
                        @selected((string) old('product_id') === (string) $product->id)
                    >
                        {{ $product->name }}{{ $product->sku ? ' · '.$product->sku : '' }}
                    </option>
                @endforeach
                </select>
            </div>

            <div class="stock-loss-form-field">
                <label for="stock-loss-stage">Kondisi stok</label>
                <select
                    id="stock-loss-stage"
                    data-stock-loss-stage
                    data-initial-stage="{{ old('stock_stage') }}"
                    disabled
                >
                    <option value="">Pilih produk terlebih dahulu</option>
                </select>
                <input type="hidden" name="stock_stage" data-stock-loss-stage-value value="{{ old('stock_stage') }}">
            </div>

            <div class="stock-loss-form-field">
                <label for="stock-loss-type">Jenis kerugian</label>
                <select id="stock-loss-type" name="loss_type" required>
                    @foreach($lossTypes as $lossType)
                        <option value="{{ $lossType }}" @selected(old('loss_type') === $lossType)>{{ $lossType }}</option>
                    @endforeach
                </select>
            </div>

            <div class="stock-loss-form-field">
                <label for="stock-loss-quantity">Jumlah unit</label>
                <input id="stock-loss-quantity" type="number" name="quantity" min="1" max="1000000" step="1" value="{{ old('quantity') }}" required>
            </div>

            <div class="stock-loss-form-field">
                <label for="stock-loss-date">Tanggal</label>
                <input id="stock-loss-date" type="date" name="occurred_at" value="{{ old('occurred_at', $today) }}" required>
            </div>

            <div class="stock-loss-form-field stock-loss-form-field-wide">
                <label for="stock-loss-note">Keterangan</label>
                <textarea id="stock-loss-note" name="note" rows="3" maxlength="2000">{{ old('note') }}</textarea>
            </div>

            <button type="submit" class="btn-primary">Simpan Kerugian</button>
        </form>
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>No. SPK</th>
                    <th>Tanggal</th>
                    <th>Produk</th>
                    <th>Kondisi</th>
                    <th>Jenis</th>
                    <th>Jumlah</th>
                    <th>Keterangan</th>
                    <th>Dibuat oleh</th>
                </tr>
            </thead>
            <tbody>
                @forelse($losses as $loss)
                    <tr>
                        <td><strong>{{ $loss->reference_number }}</strong></td>
                        <td>{{ $loss->occurred_at->format('M d Y') }}</td>
                        <td>{{ $loss->product?->name ?? '-' }}</td>
                        <td>{{ $loss->stock_stage === \App\Models\ProductStock::STAGE_RAW ? 'Mentah' : 'Selesai finishing' }}</td>
                        <td>{{ $loss->loss_type }}</td>
                        <td>{{ $loss->quantity }} unit</td>
                        <td>{{ $loss->note ?: '-' }}</td>
                        <td>{{ $loss->createdBy?->name ?? '-' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8">Belum ada pencatatan kerugian stok.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $losses->links() }}
@endsection
