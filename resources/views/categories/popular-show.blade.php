@extends('layouts.admin')

@section('title', 'Rincian Kategori Terlaris')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Laporan · {{ $period_label }}</p>
            <h1>{{ $category->name }}</h1>
            <p>Produk dalam kategori ini berdasarkan jumlah unit pada order yang tidak dibatalkan.</p>
        </div>
    </div>

    <nav class="actions">
        <a
            class="btn"
            href="{{ route('reports.popular-categories', $period_query) }}"
        >Kembali ke Kategori Terlaris</a>
    </nav>

    <div class="table-wrapper">
        <table>
            <thead>
                <tr>
                    <th class="rank">Peringkat</th>
                    <th>Nama Produk</th>
                    <th>Jumlah Terjual</th>
                </tr>
            </thead>
            <tbody>
                @forelse($products as $product)
                    <tr>
                        <td class="rank">{{ $products->firstItem() + $loop->index }}</td>
                        <td>{{ $product->product }}</td>
                        <td>{{ number_format($product->units_sold, 0, ',', '.') }} unit</td>
                    </tr>
                @empty
                    <tr><td colspan="3">Belum ada produk terjual pada periode ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($products->hasPages())
        {{ $products->links() }}
    @endif
@endsection
