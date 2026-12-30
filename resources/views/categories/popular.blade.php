@extends('layouts.admin')

@section('title', 'Kategori Terlaris')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Laporan</p>
            <h1>Kategori Produk Terlaris</h1>
            <p>Diurutkan berdasarkan jumlah unit produk pada order yang tidak dibatalkan.</p>
            <p>Periode: {{ $period_label }}</p>
        </div>
    </div>

    <form method="GET" action="{{ route('reports.popular-categories') }}" class="popular-categories-filter">
        <label for="popular-period">Tampilkan berdasarkan</label>
        <select id="popular-period" name="period">
            <option value="month" @selected($period === 'month')>Bulanan</option>
            <option value="year" @selected($period === 'year')>Tahunan</option>
        </select>
        @if($period === 'month')
            <input type="month" name="month" value="{{ $month }}" max="{{ now(auth()->user()->timezone())->format('Y-m') }}">
        @else
            <input type="number" name="year" value="{{ $year }}" min="2000" max="{{ now(auth()->user()->timezone())->year }}">
        @endif
        <button class="btn btn-primary" type="submit">Terapkan</button>
    </form>

    @if($errors->any())
        <div class="field-error" role="alert">
            <p>Periksa kembali filter periode.</p>
            <ul>
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="table-wrapper">
    <table>
        <thead>
            <tr>
                <th class="rank">Peringkat</th>
                <th>Kategori Produk</th>
                <th>Jumlah Terjual</th>
            </tr>
        </thead>
        <tbody>
            @forelse($categories as $category)
                <tr>
                    <td class="rank">{{ $loop->iteration }}</td>
                    <td>
                        <a href="{{ route('reports.popular-categories.show', ['category' => $category->id] + $period_query) }}">{{ $category->name }}</a>
                    </td>
                    <td>{{ number_format($category->units_sold, 0, ',', '.') }} unit</td>
                </tr>
            @empty
                <tr><td colspan="3">Belum ada produk berkategori yang dibeli pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>
    </div>
@endsection
