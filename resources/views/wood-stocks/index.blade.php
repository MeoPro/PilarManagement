@extends('layouts.admin')

@section('title', 'Stock Kayu')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Operasional</p>
            <h1>Stock Kayu</h1>
            <p>Catat jenis, diameter, jumlah, dan harga satuan kayu. Stok baru otomatis berada di PF.</p>
        </div>
    </div>

    @if(session('success'))
        <p class="message" role="status">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif

    <div class="card">
        <h2>Tambah Stock Kayu</h2>
        <form action="{{ route('wood-stocks.store') }}" method="POST" class="form-grid wood-stock-create-form">
            @csrf

            <div class="wood-stock-form-field">
                <label for="wood-stock-type">Jenis kayu</label>
                <input id="wood-stock-type" type="text" name="wood_type" value="{{ old('wood_type') }}" maxlength="255" required>
            </div>

            <div class="wood-stock-form-field">
                <label for="wood-stock-diameter">Diameter</label>
                <input
                    id="wood-stock-diameter"
                    type="number"
                    name="diameter"
                    value="{{ old('diameter') }}"
                    min="0.01"
                    max="99999999.99"
                    step="0.01"
                    required
                >
            </div>

            <div class="wood-stock-form-field">
                <label for="wood-stock-quantity">Jumlah batang</label>
                <input
                    id="wood-stock-quantity"
                    type="number"
                    name="quantity"
                    value="{{ old('quantity') }}"
                    min="1"
                    max="1000000"
                    step="1"
                    required
                >
            </div>

            <div class="wood-stock-form-field">
                <label for="wood-stock-unit-price">Harga satuan (Rp, opsional)</label>
                <input
                    id="wood-stock-unit-price"
                    type="text"
                    name="unit_price"
                    value="{{ old('unit_price') }}"
                    inputmode="numeric"
                    data-money-input
                    data-money-integer
                    autocomplete="off"
                >
            </div>

            <button type="submit" class="btn-primary">Simpan Stock Kayu</button>
        </form>
    </div>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th>Jenis kayu</th>
                    <th>Diameter</th>
                    <th>Jumlah</th>
                    <th>Lokasi</th>
                    <th>Harga satuan</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse($woodStocks as $woodStock)
                    <tr>
                        <td>{{ $woodStock->wood_type }}</td>
                        <td>{{ number_format((float) $woodStock->diameter, 2, ',', '.') }}</td>
                        <td>{{ number_format($woodStock->quantity) }} batang</td>
                        <td>{{ $woodStock->location }}</td>
                        <td>
                            {{ $woodStock->unit_price !== null
                                ? 'Rp '.rtrim(rtrim(number_format((float) $woodStock->unit_price, 2, '.', ','), '0'), '.')
                                : 'Belum diisi' }}
                        </td>
                        <td>
                            @if($woodStock->location === \App\Models\WoodStock::LOCATION_FACTORY)
                                <form action="{{ route('wood-stocks.transfer', $woodStock) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="btn">Pindahkan ke Jangkar</button>
                                </form>
                            @else
                                <span class="muted">Untuk dipotong</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6">Belum ada stock kayu.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $woodStocks->links() }}
@endsection
