@extends('layouts.admin')

@section('title', $completedOrdersView ? 'Daftar Selesai' : 'Daftar Order')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">{{ $completedOrdersView ? 'Orderan / Arsip' : 'Penjualan' }}</p>
            <h1>{{ $completedOrdersView ? 'Daftar Selesai' : 'Orders' }}</h1>
            <p>{{ $completedOrdersView ? 'Order yang sudah selesai.' : 'Track and manage customer orders.' }}</p>
        </div>
        <div class="order-list-header-actions">
            @if($canManageSales && ! $completedOrdersView)
                <a href="{{ route('orders.export', array_filter(['search' => $search, 'order_type' => $orderType])) }}" class="btn">
                    <x-layout.icon name="reports" />
                    Export
                </a>
                <a href="{{ route('orders.create') }}" class="btn btn-primary">+ Buat Order</a>
            @endif
        </div>
    </div>

    @if(session('success'))
        <div class="message" role="status">{{ session('success') }}</div>
    @endif

    @if(session('error'))
        <div class="error" role="alert">{{ session('error') }}</div>
    @endif

    @unless($completedOrdersView)
    <section class="order-summary-grid" aria-label="Ringkasan order">
        @if($canManageSales)
            <article class="order-summary-card is-revenue">
                <span>Total Pendapatan</span>
                <strong>Rp {{ number_format($orderStats->total_revenue ?? 0, 0, '.', ',') }}</strong>
                <x-layout.icon name="reports" class="order-summary-icon" />
            </article>
        @elseif($factoryWorkflow)
            <article class="order-summary-card is-revenue">
                <span>Total Pendapatan PF ke PB</span>
                <strong>Rp {{ number_format($orderStats->factory_revenue ?? 0, 0, '.', ',') }}</strong>
                <small>Produk yang sudah diserahkan ke PB</small>
                <x-layout.icon name="reports" class="order-summary-icon" />
            </article>
        @endif
        <article class="order-summary-card is-orders">
            <span>Total Order Bulan Ini</span>
            <strong>{{ number_format($orderStats->total_orders ?? 0) }}</strong>
            <x-layout.icon name="orders" class="order-summary-icon" />
        </article>
        @if($canManageSales)
            <article class="order-summary-card is-pending">
                <span>Sisa Pembayaran Order Berjalan</span>
                <strong>Rp {{ number_format($orderStats->unpaid_amount ?? 0, 0, '.', ',') }}</strong>
                <x-layout.icon name="alert" class="order-summary-icon" />
            </article>
        @else
            <article class="order-summary-card is-pending">
                <span>Dalam Proses</span>
                <strong>{{ number_format($orderStats->active_orders ?? 0) }}</strong>
                <x-layout.icon name="calendar" class="order-summary-icon" />
            </article>
            <article class="order-summary-card is-completed">
                <span>Selesai</span>
                <strong>{{ number_format($orderStats->completed_orders ?? 0) }}</strong>
                <x-layout.icon name="dashboard" class="order-summary-icon" />
            </article>
        @endif
    </section>
    @endunless

    <section class="order-list-panel">
        <form action="{{ route($completedOrdersView ? 'completed-orders.index' : 'orders.index') }}" method="GET" class="search-form orders-filter-form">
            <div class="orders-search-control">
                <input type="search" name="search" value="{{ $search }}"
                    placeholder="{{ $canManageSales ? 'Search orders...' : 'Cari order atau produk...' }}"
                    aria-label="Cari order">
                <button type="submit" class="btn primary orders-search-button" aria-label="Cari order" title="Cari order">
                    <x-layout.icon name="search" />
                    <span>Cari</span>
                </button>
            </div>

            <select name="sort" aria-label="Urutkan order" data-filter-tabs>
                @foreach($sortOptions as $value => $label)
                    <option value="{{ $value }}" @selected($sort === $value)>{{ $label }}</option>
                @endforeach
            </select>

            @if($canManageSales)
                @if($completedOrdersView)
                    <select name="guest_source" aria-label="Filter sumber tamu">
                        <option value="">Semua Sumber Tamu</option>
                        @foreach($guestSources as $availableGuestSource)
                            <option value="{{ $availableGuestSource }}" @selected($guestSource === $availableGuestSource)>
                                {{ $availableGuestSource }}
                            </option>
                        @endforeach
                    </select>
                @endif

                <select name="order_type" aria-label="Filter tujuan tamu" data-filter-tabs>
                    <option value="">Semua Tujuan Tamu</option>
                    @foreach($orderTypes as $availableOrderType)
                        <option value="{{ $availableOrderType }}" @selected($orderType === $availableOrderType)>
                            {{ $availableOrderType }}
                        </option>
                    @endforeach
                </select>
            @endif

            @if($search !== '' || $orderType !== '' || $guestSource !== '' || $statusFilter !== '')
                <a href="{{ route($completedOrdersView ? 'completed-orders.index' : 'orders.index') }}" class="btn">Reset</a>
            @endif
        </form>

        @unless($completedOrdersView)
        <nav class="order-status-tabs employee-filter-tabs" aria-label="Filter status order">
            @foreach($statusTabs as $tab)
                @php($tabCount = $tab['value'] === '' ? $allOrdersCount : (int) $statusCounts->get($tab['value'], 0))
                @php($tabUrl = route('orders.index', array_filter([
                    'search' => $search,
                    'sort' => $sort,
                    'order_type' => $orderType,
                    'status' => $tab['value'],
                ], fn ($value) => $value !== '' && $value !== null)))
                <a
                    href="{{ $tabUrl }}"
                    class="order-status-tab employee-filter-tab is-{{ $tab['class'] }} {{ $statusFilter === $tab['value'] ? 'is-active' : '' }}"
                    @if($statusFilter === $tab['value']) aria-current="page" @endif
                >
                    <span class="order-status-dot"></span>
                    {{ $tab['label'] }}
                    <span class="order-status-count">{{ $tabCount }}</span>
                </a>
            @endforeach
        </nav>
        @endunless

        <div id="orders-filter-error" class="error" role="alert" hidden></div>

        @fragment('order-results')
        <div id="order-results">
        @if($canManageSales)
            <div class="table-wrapper orders-table">
                <table>
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Customer</th>
                            <th>Items</th>
                            <th>Ready</th>
                            <th>Total</th>
                            <th>Pembayaran</th>
                            <th>Status</th>
                            <th>Deadline</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($orders as $order)
                            @php($statusClass = match($order->status) {
                                'None' => 'pending',
                                'Proses Produksi', 'Produksi' => 'processing',
                                'Service' => 'service',
                                'Finishing' => 'finishing',
                                'Packing' => 'packing',
                                'Distribusi' => 'distribution',
                                'Selesai' => 'completed',
                                'Cancel' => 'cancelled',
                                default => 'pending',
                            })
                            @php($statusLabel = $order->status === 'None' ? 'New' : ($order->status === 'Selesai' ? 'Completed' : ($order->status === 'Cancel' ? 'Cancelled' : $order->status)))
                            <tr>
                                <td>
                                    <a class="order-number" href="{{ route('orders.show', $order) }}">SPK {{ $order->order_id }}</a>
                                    @if((int) $order->pending_cancellation_items_count > 0)
                                        <span class="cancellation-list-badge" title="Ada {{ $order->pending_cancellation_items_count }} produk menunggu keputusan cancel" aria-label="Ada {{ $order->pending_cancellation_items_count }} produk menunggu keputusan cancel">!</span>
                                    @endif
                                    <small class="order-date">{{ $order->created_at->format('M j, Y') }}</small>
                                </td>
                                <td>
                                    <div class="order-customer-cell">
                                        <span class="order-customer-avatar">{{ mb_strtoupper(mb_substr($order->guest_name ?: 'T', 0, 2)) }}</span>
                                        <span class="order-customer-copy">
                                            <strong>{{ $order->guest_name }}</strong>
                                            <small>{{ $order->phone ?: 'Pelanggan' }}</small>
                                        </span>
                                    </div>
                                </td>
                                <td>
                                    <strong>{{ $order->items_count }}</strong>
                                    @if($order->items->isNotEmpty())
                                        <small class="order-item-summary">
                                            {{ $order->items->take(2)->pluck('product')->join(', ') }}
                                            @if($order->items_count > 2)
                                                +{{ $order->items_count - 2 }} lainnya
                                            @endif
                                        </small>
                                    @endif
                                </td>
                                <td>
                                    <strong>{{ number_format($order->ready_percentage, 1, ',', '.') }}%</strong>
                                    <small class="order-item-summary">
                                        {{ (int) ($order->ready_units ?? 0) }}/{{ (int) ($order->items_sum_qty ?? 0) }} unit
                                    </small>
                                </td>
                                <td class="order-total">Rp {{ number_format($order->total_order, 0, '.', ',') }}</td>
                                <td>
                                    <strong>{{ number_format($order->paid_percentage, 1, ',', '.') }}%</strong>
                                    <small class="order-item-summary">Dibayar Rp {{ number_format($order->paid_amount, 0, '.', ',') }}</small>
                                    <small class="deadline-remaining">
                                        Sisa Rp {{ number_format($order->amount_remaining, 0, '.', ',') }}
                                        @if($order->is_debt)
                                            · Hutang
                                        @elseif($order->is_paid)
                                            · Lunas
                                        @endif
                                    </small>
                                </td>
                                <td>
                                    <span class="order-status-pill is-{{ $statusClass }}">{{ $statusLabel }}</span>
                                    @if($factoryWorkflow ? $order->is_factory_urgent : $order->is_urgent)
                                        <span class="urgent">URGENT</span>
                                    @endif
                                </td>
                                <td>
                                    @if($canManageSales && $order->is_debt)
                                        {{ $order->payment_due_date?->format('M j, Y') ?? 'Tanggal tenggat belum tersedia' }}
                                        @if($order->payment_due_days_remaining !== null)
                                            <small class="deadline-remaining">Batas pelunasan</small>
                                            <small class="deadline-remaining {{ $order->payment_due_days_remaining < 0 ? 'deadline-overdue' : '' }}">
                                                {{ $order->payment_due_days_remaining > 0
                                                    ? $order->payment_due_days_remaining.' hari tersisa'
                                                    : ($order->payment_due_days_remaining === 0
                                                        ? 'Deadline pelunasan hari ini'
                                                        : 'Terlambat '.abs($order->payment_due_days_remaining).' hari') }}
                                            </small>
                                        @endif
                                    @else
                                        {{ $order->deadline?->format('M j, Y') ?? '-' }}
                                        @if($order->deadline && $order->status !== 'Selesai')
                                            @php($daysRemaining = (int) now(auth()->user()->timezone())->startOfDay()->diffInDays($order->deadline->copy()->startOfDay(), false))
                                            <small class="deadline-remaining {{ $daysRemaining < 0 ? 'deadline-overdue' : '' }}">
                                                {{ $daysRemaining > 0 ? $daysRemaining.' hari'.($daysRemaining >= 7 ? ' / '.intdiv($daysRemaining, 7).' minggu' : '').' tersisa' : ($daysRemaining === 0 ? 'Deadline hari ini' : 'Terlambat '.abs($daysRemaining).' hari') }}
                                            </small>
                                        @endif
                                    @endif
                                </td>
                                <td>
                                    <div class="order-row-actions">
                                        <a href="{{ route('orders.show', $order) }}" class="icon-button" aria-label="Lihat order {{ $order->order_id }}" title="Lihat order">
                                            <x-layout.icon name="eye" />
                                        </a>
                                        <a href="{{ route('orders.edit', $order) }}" class="icon-button" aria-label="Edit order {{ $order->order_id }}" title="Edit order">
                                            <x-layout.icon name="pencil" />
                                        </a>
                                        @if($order->can_request_order_cancellation)
                                            <form
                                                action="{{ route('orders.cancellations.store', $order) }}"
                                                method="POST"
                                                onsubmit="return confirm('Ajukan pembatalan seluruh order ini ke PF? Nilai order akan dikurangi setelah disetujui.')"
                                            >
                                                @csrf
                                                <button type="submit" class="btn btn-danger" aria-label="Ajukan cancel order {{ $order->order_id }}">
                                                    Cancel
                                                </button>
                                            </form>
                                        @elseif($order->has_pending_order_cancellation)
                                            <small class="muted" role="status">Permintaan cancel order sedang menunggu keputusan PF.</small>
                                        @endif
                                        @if($order->canBeDeleted())
                                            <form action="{{ route('orders.destroy', $order) }}" method="POST" onsubmit="return confirm('Hapus order ini?')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="icon-button delete-button" aria-label="Hapus order {{ $order->order_id }}" title="Hapus order">
                                                    <x-layout.icon name="trash" />
                                                </button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="9">Belum ada order.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            <div class="table-wrapper orders-table">
                <table>
                    <thead>
                        <tr>
                            <th>Order</th>
                            <th>Produk</th>
                            <th>Ready</th>
                            @if($factoryWorkflow)
                                <th>Omzet PF ke PB</th>
                            @endif
                            <th>{{ $factoryWorkflow ? 'Target PF / Sisa' : 'Target Kirim' }}</th>
                            <th>Status Produksi</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($orders as $order)
                            @php($factoryWorkStarted = $order->items->isNotEmpty()
                                && $order->items->every(fn ($item) => filled($item->factory_status) && $item->factory_status !== 'None'))
                            @php($factoryStatusLabel = $order->status === 'None' || ! $factoryWorkStarted
                                ? 'New'
                                : $order->status)
                            @php($factoryStatusClass = match($factoryStatusLabel) {
                                'New' => 'pending',
                                'Proses Produksi', 'Produksi' => 'processing',
                                'Service' => 'service',
                                'Finishing' => 'finishing',
                                'Packing' => 'packing',
                                'Distribusi' => 'distribution',
                                'Selesai' => 'completed',
                                'Cancel' => 'cancelled',
                                default => 'pending',
                            })
                            <tr>
                                <td>
                                    <a class="order-number" href="{{ route('orders.show', $order) }}">SPK {{ $order->order_id }}</a>
                                    @if((int) $order->pending_cancellation_items_count > 0)
                                        <span class="cancellation-list-badge" title="Ada {{ $order->pending_cancellation_items_count }} produk menunggu keputusan cancel" aria-label="Ada {{ $order->pending_cancellation_items_count }} produk menunggu keputusan cancel">!</span>
                                    @endif
                                    <small class="order-date">{{ $order->created_at->format('M j, Y') }}</small>
                                </td>
                                <td>
                                    <strong>{{ $order->items_count }}</strong>
                                    @if($order->items->isNotEmpty())
                                        <small class="order-item-summary">
                                            {{ $order->items->take(2)->pluck('product')->join(', ') }}
                                            @if($order->items_count > 2)
                                                +{{ $order->items_count - 2 }} lainnya
                                            @endif
                                        </small>
                                    @endif
                                </td>
                                <td>
                                    <strong>{{ number_format($order->ready_percentage, 1, ',', '.') }}%</strong>
                                    <small class="order-item-summary">
                                        {{ (int) ($order->ready_units ?? 0) }}/{{ (int) ($order->items_sum_qty ?? 0) }} unit
                                    </small>
                                </td>
                                @if($factoryWorkflow)
                                    <td>Rp {{ number_format($order->factory_revenue, 0, ',', '.') }}</td>
                                @endif
                                <td>
                                    @if($factoryWorkflow)
                                        <small><strong>{{ $order->factory_deadline?->format('M d Y') ?? 'Belum dimulai' }}</strong></small>
                                        @if($order->factory_days_remaining !== null)
                                            <small>
                                                @if($order->factory_days_remaining >= 0)
                                                    {{ $order->factory_days_remaining }} hari
                                                    @if($order->factory_days_remaining >= 7)
                                                        / {{ intdiv($order->factory_days_remaining, 7) }} minggu
                                                    @endif
                                                @else
                                                    Terlambat {{ abs($order->factory_days_remaining) }} hari
                                                    @if(abs($order->factory_days_remaining) >= 7)
                                                        / {{ intdiv(abs($order->factory_days_remaining), 7) }} minggu
                                                    @endif
                                                @endif
                                            </small>
                                        @endif
                                    @else
                                        {{ $order->deadline?->format('M d Y') ?? '-' }}
                                    @endif
                                </td>
                                <td>
                                    <span class="order-status-pill is-{{ $factoryStatusClass }}">{{ $factoryStatusLabel }}</span>
                                    @if($factoryWorkflow ? $order->is_factory_urgent : $order->is_urgent)
                                        <span class="urgent">URGENT</span>
                                    @endif
                                </td>
                                <td>
                                    <div class="order-row-actions">
                                        <a href="{{ route('orders.show', $order) }}" class="icon-button" aria-label="Lihat order {{ $order->order_id }}" title="Lihat order">
                                            <x-layout.icon name="eye" />
                                        </a>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $factoryWorkflow ? 7 : 6 }}">Belum ada order.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
            <div class="orders-pagination">{{ $orders->links() }}</div>
        </div>
        @endfragment
    </section>
@endsection
