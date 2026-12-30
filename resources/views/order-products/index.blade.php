@extends('layouts.admin')

@section('title', request()->routeIs('process-shipping.index', 'customer-shipping.index')
    ? 'Proses Kirim'
    : (auth()->user()->isFactoryWorkflow() ? 'Produk Orderan' : 'Produk Sampai'))

@section('content')
    @php($isShippingQueue = $isProcessShipping || $isCustomerShipping)
    @php($showQuantityColumn = $factoryUser || $isCustomerShipping)
    @php($columnCount = $factoryUser ? ($isProcessShipping ? 8 : 9) : ($isCustomerShipping ? 8 : 7))
    @php($hasSubcontractorAssignments = $factoryUser
        && $items->getCollection()->contains(fn ($item) => $item->activeSubcontractorAssignments->isNotEmpty()))

    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Operasional</p>
            <h1>{{ $isShippingQueue
                ? 'Proses Kirim'
                : ($factoryUser ? 'Produk Orderan' : 'Produk Sampai') }}</h1>
            <p>{{ $isProcessShipping
                ? 'Produk yang sudah selesai disetel dan siap dikirim dari Pilar Factory.'
                : ($isCustomerShipping
                    ? 'Produk yang sudah diterima PB dan siap dikirim ke tamu.'
                    : 'Produk muncul sesuai tahap kerja unit yang sedang Anda akses.') }}</p>
        </div>
    </div>

    @if($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif

    <section class="order-list-panel">
        <form action="{{ $isProcessShipping
            ? route('process-shipping.index')
            : ($isCustomerShipping ? route('customer-shipping.index') : route('order-products.index')) }}" method="GET" class="search-form orders-filter-form">
            <div class="orders-search-control">
                <input
                    type="search"
                    name="search"
                    value="{{ $search }}"
                    placeholder="Cari produk atau SPK"
                    aria-label="Cari produk atau SPK"
                >
                <button type="submit" class="btn primary orders-search-button" aria-label="Cari produk atau SPK" title="Cari produk atau SPK">
                    <x-layout.icon name="search" />
                    <span>Cari</span>
                </button>
            </div>
            @if(! $isShippingQueue && count($statuses) > 1)
                <select name="status" aria-label="Filter status produk">
                    <option value="">Semua Status</option>
                    @foreach($statusOptions as $status)
                        <option value="{{ $status }}" @selected($statusFilter === $status)>
                            {{ $factoryUser && $status === 'None' ? 'New' : ($status === 'Produksi' && ! $factoryUser ? 'Produksi (QC Stock)' : $status) }}
                        </option>
                    @endforeach
                </select>
            @endif
        </form>

        <div class="table-wrapper orders-table">
            <table>
                <thead>
                    <tr>
                        <th>SPK</th>
                        <th>Produk</th>
                        <th>Kategori</th>
                        @if($factoryUser && ! $isShippingQueue)
                            <th>{{ $hasSubcontractorAssignments ? 'Subcon / Karyawan' : 'Karyawan' }}</th>
                        @endif
                        @if($showQuantityColumn)
                            <th>{{ $isCustomerShipping || $isProcessShipping ? 'Siap Dikirim' : 'Jumlah Order' }}</th>
                        @endif
                        <th>Warna</th>
                        <th>Status Produk</th>
                        <th>Target Kirim</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($items as $item)
                        @php($targetDeadline = $factoryUser ? ($item->order->factory_deadline ?? $item->order->deadline) : $item->order->deadline)
                        @php($remainingDays = $targetDeadline === null
                            ? null
                            : (int) now(auth()->user()->timezone())->startOfDay()->diff($targetDeadline, false)->format('%r%a'))
                        @php($factoryDisplayStatus = $item->factory_status)
                        @if($factoryUser && $isProcessShipping && (int) $item->packed_quantity > 0)
                            @php($factoryDisplayStatus = 'Siap Dikirim')
                        @elseif($factoryUser && ! $isProcessShipping && $factoryDisplayStatus === 'Packing')
                            @php($factoryDisplayStatus = $item->source !== 'Stock' && $item->pending_finishing_quantity > 0
                                ? 'Finishing'
                                : ((int) $item->packed_quantity > 0 ? 'Siap Dikirim' : 'Dalam Perjalanan'))
                        @endif
                        @php($factoryCompleted = $factoryUser && in_array($factoryDisplayStatus, ['Packing', 'Distribusi'], true))
                        @php($stockFactoryReady = $item->source !== 'Stock'
                            || ((int) $item->quality_unchecked_quantity === 0
                                && (int) $item->service_quantity === 0
                                && (int) $item->packed_quantity === 0))
                        @php($pendingStockReview = $factoryUser && $item->stock_review_status === \App\Models\OrderItem::STOCK_REVIEW_PENDING_FACTORY)
                        @php($factoryDrawing = $item->factory_drawing_image ?? $item->catalogProduct?->factory_mockup)
                        @php($factorySalePrice = $item->factory_sale_price ?? $item->catalogProduct?->factory_sale_price)
                        @php($hasRequiredFactoryData = $item->source === 'Stock' || (filled($factoryDrawing) && $factorySalePrice !== null))
                        @php($productionProgress = min((int) $item->overall_qty_completed, (int) $item->qty))
                        @php($hasFactoryWorkStarted = $productionProgress > 0
                            || (int) $item->packed_quantity > 0
                            || (int) $item->factory_shipped_quantity > 0
                            || $item->factory_handover_at !== null
                            || $item->activeSubcontractorAssignments->isNotEmpty())
                        @php($activeTukangAssignments = $item->pieceworkAssignments->filter(fn ($assignment) => $assignment->employee?->employee_type === 'Tukang'
                            && $assignment->completed_at === null
                            && $assignment->cancelled_at === null))
                        @php($reservedTukangQuantity = $activeTukangAssignments->sum(fn ($assignment) => max(
                            (int) $assignment->target_quantity
                                - (int) ($assignment->produced_quantity ?? 0)
                                - (int) $assignment->completed_quantity
                                - (int) $assignment->cancelled_quantity,
                            0,
                        )))
                        @php($tukangQuantityAvailable = max($item->factory_production_qty_remaining - $reservedTukangQuantity, 0))
                        @php($activeBoronganAssignments = $item->pieceworkAssignments->filter(fn ($assignment) => $assignment->employee?->employee_type === 'Borongan'
                            && $assignment->completed_at === null
                            && $assignment->cancelled_at === null))
                        @php($reservedBoronganQuantity = $activeBoronganAssignments->sum(fn ($assignment) => max(
                            (int) $assignment->target_quantity
                                - (int) ($assignment->produced_quantity ?? 0)
                                - (int) $assignment->completed_quantity
                                - (int) $assignment->cancelled_quantity,
                            0,
                        )))
                        @php($boronganQuantityAvailable = max($item->borongan_finishing_quantity_available - $reservedBoronganQuantity, 0))
                        @php($finishingProgress = min((int) $item->borongan_finished_quantity, $productionProgress))
                        @php($boronganOrderDeadline = $item->order->factory_deadline ?? $item->order->deadline)
                        @php($boronganToday = now(auth()->user()->timezone())->toDateString())
                        @php($boronganDefaultDeadline = $boronganOrderDeadline !== null && $boronganOrderDeadline->toDateString() >= $boronganToday
                            ? $boronganOrderDeadline->toDateString()
                            : $boronganToday)
                        @php($isNewFactoryItem = ! $hasFactoryWorkStarted
                            && ($item->factory_status === 'None'
                                || ($item->source !== 'Stock'
                                    && ! $hasRequiredFactoryData
                                    && in_array($item->factory_status, ['Produksi', 'Siap Produksi'], true))))
                        @php($factoryStatusLabel = $pendingStockReview
                            ? 'Pemeriksaan Stok'
                            : ($item->source !== 'Stock'
                                && $hasRequiredFactoryData
                                && ! $hasFactoryWorkStarted
                                && in_array($item->factory_status, ['None', 'Siap Produksi'], true)
                                    ? 'Siap Produksi'
                                    : ($isNewFactoryItem
                                        ? 'New'
                                        : ($factoryDisplayStatus === 'Ready'
                                            ? 'Selesai'
                                            : ($factoryDisplayStatus === 'None'
                                                ? ($productionProgress >= (int) $item->qty ? 'Finishing' : 'Produksi')
                                                : $factoryDisplayStatus)))))
                        @php($subconEligible = in_array($item->factory_status, ['Siap Produksi', 'Produksi'], true)
                            && (filled($item->factory_drawing_image) || filled($item->catalogProduct?->factory_mockup))
                            && ($item->source === 'Stock' || $item->factory_sale_price !== null)
                            && $stockFactoryReady
                            && ! $item->pieceworkAssignments->contains(fn ($assignment) => $assignment->cancelled_at === null)
                            && $item->factory_qty_remaining > 0)
                        @php($tukangOrderDeadline = $item->order->factory_deadline ?? $item->order->deadline)
                        @php($tukangAssignmentDeadlineAllowed = $tukangOrderDeadline === null
                            || $tukangOrderDeadline->toDateString() >= now(auth()->user()->timezone())->toDateString())
                        @php($canAssignTukang = $factoryUser
                            && ! $isProcessShipping
                            && in_array($item->factory_status, ['Siap Produksi', 'Produksi'], true)
                            && $stockFactoryReady
                            && filled($factoryDrawing)
                            && $factorySalePrice !== null
                            && $item->activeSubcontractorAssignments->isEmpty()
                            && $activeTukangAssignments->isEmpty()
                            && $tukangQuantityAvailable > 0
                            && $tukangAssignmentDeadlineAllowed)
                        @php($canAssignBorongan = $factoryUser
                            && $canAssignFactoryAttendance
                            && $factoryEmployees->isNotEmpty()
                            && ! in_array($item->factory_status, ['None', 'New', 'Service'], true)
                            && filled($factoryDrawing)
                            && $factorySalePrice !== null
                            && $item->activeSubcontractorAssignments->isEmpty()
                            && $boronganQuantityAvailable > 0)
                        @php($canAssignHarian = $factoryUser
                            && $canAssignFactoryAttendance
                            && $dailyEmployees->isNotEmpty()
                            && $item->finishingAssignments->isEmpty()
                            && $item->finishing_quantity_available > 0)
                        @php($hasStatusSelect = ! $isProcessShipping && ($factoryUser
                            ? ! $pendingStockReview && ! in_array($item->factory_status, ['Service', 'Finishing', 'Packing', 'Proses Kirim', 'Distribusi'], true)
                            : ($item->source !== 'Stock' && $item->status !== 'Dalam Perjalanan')))
                        <tr @class(['factory-complete-row' => $factoryCompleted])>
                            @php($itemProductStatuses = $factoryUser
                                ? ($item->order->is_stock_order
                                    ? ['Produksi', 'Finishing']
                                    : ($factoryStatusLabel === 'New'
                                        ? ['None', 'Siap Produksi', 'Produksi']
                                        : ($item->factory_status === 'Distribusi'
                                        ? ['Distribusi', 'Produksi']
                                        : ($item->factory_status === 'Siap Produksi'
                                            ? ['Siap Produksi', 'Produksi']
                                            : ($item->factory_status === 'Proses Kirim'
                                                ? ['Produksi', 'Distribusi']
                                                : ($item->factory_status === 'None'
                                                    ? ['None', 'Siap Produksi', 'Produksi']
                                                    : ['Produksi']))))))
                                : $productStatuses)
                            <td>
                                @if(auth()->user()->canAccessMenu('orders'))
                                    <a href="{{ route('orders.show', $item->order) }}">{{ $item->order->order_id }}</a>
                                @else
                                    {{ $item->order->order_id }}
                                @endif
                            </td>
                            <td>{{ $item->product }}</td>
                            <td>{{ $item->category?->name ?? '-' }}</td>
                            @if($factoryUser && ! $isShippingQueue && ! $canAssignSubcontractors)
                                <td>
                                    @foreach($item->activeSubcontractorAssignments as $assignment)
                                        <div>
                                            <strong>Subcon: {{ $assignment->subcontractor->name }}</strong>
                                            <small>{{ $assignment->assigned_quantity }} unit · {{ $assignment->status }}</small>
                                        </div>
                                    @endforeach
                                    @foreach([
                                        'Tukang' => $activeTukangAssignments,
                                        'Borongan' => $activeBoronganAssignments,
                                    ] as $workerType => $workerAssignments)
                                        @foreach($workerAssignments as $assignment)
                                            <div>
                                                <strong>{{ $workerType }}: {{ $assignment->employee?->full_name ?? 'Karyawan tidak tersedia' }}</strong>
                                                <small class="employee-assignment-quantity">{{ $assignment->target_quantity }} unit</small>
                                            </div>
                                        @endforeach
                                    @endforeach
                                    @foreach($item->finishingAssignments as $assignment)
                                        <div>
                                            <strong>Finishing: {{ $assignment->employee?->full_name ?? 'Karyawan tidak tersedia' }}</strong>
                                            <small>{{ $assignment->remaining_quantity }} unit tersisa · {{ $assignment->completed_quantity }}/{{ $assignment->target_quantity }}</small>
                                        </div>
                                    @endforeach
                                    @if($item->activeSubcontractorAssignments->isEmpty()
                                        && $activeTukangAssignments->isEmpty()
                                        && $activeBoronganAssignments->isEmpty()
                                        && $item->finishingAssignments->isEmpty())
                                        <span class="muted">Belum ada karyawan ditugaskan</span>
                                    @endif
                                </td>
                            @endif
                            @if(! $isShippingQueue && $canAssignSubcontractors)
                                <td>
                                    @php($hasEmployeePieceworkAssignment = $item->pieceworkAssignments->contains(fn ($assignment) => $assignment->cancelled_at === null))
                                    @forelse($item->activeSubcontractorAssignments as $assignment)
                                        <div>
                                            {{ $assignment->subcontractor->name }}
                                            <small>
                                                {{ $assignment->assigned_quantity }} unit
                                                @if($assignment->unit_price !== null)
                                                    · Rp {{ number_format((float) $assignment->unit_price, 0, ',', '.') }}/unit
                                                @endif
                                                · {{ $assignment->status }}
                                            </small>
                                        </div>
                                    @empty
                                        @if($hasSubcontractorAssignments)
                                            <span class="muted">Belum dialokasikan</span>
                                        @endif
                                    @endforelse
                                    @php($activePieceworkAssignments = $item->pieceworkAssignments->filter(fn ($assignment) => $assignment->completed_at === null && $assignment->cancelled_at === null))
                                    @forelse($activePieceworkAssignments as $assignment)
                                        <div>
                                            <strong>{{ $assignment->employee?->employee_type ?? 'Karyawan' }}: {{ $assignment->employee?->full_name ?? 'Karyawan tidak tersedia' }}</strong>
                                            <small class="employee-assignment-quantity">{{ $assignment->target_quantity }} unit</small>
                                        </div>
                                    @empty
                                    @endforelse

                                    @foreach($item->finishingAssignments as $assignment)
                                        <div>
                                            <strong>Finishing: {{ $assignment->employee?->full_name ?? 'Karyawan tidak tersedia' }}</strong>
                                            <small>{{ $assignment->remaining_quantity }} unit tersisa · {{ $assignment->completed_quantity }}/{{ $assignment->target_quantity }}</small>
                                        </div>
                                    @endforeach

                                    @if($activePieceworkAssignments->isEmpty()
                                        && $item->finishingAssignments->isEmpty()
                                        && $item->activeSubcontractorAssignments->isEmpty())
                                        <span class="muted">Belum ada karyawan ditugaskan</span>
                                    @endif

                                    @if(in_array($item->factory_status, ['Siap Produksi', 'Produksi'], true)
                                        && (filled($item->factory_drawing_image)
                                            || filled($item->catalogProduct?->factory_mockup))
                                        && ($item->source === 'Stock' || $item->factory_sale_price !== null)
                                        && $stockFactoryReady
                                        && ! $hasEmployeePieceworkAssignment
                                        && $item->factory_qty_remaining > 0)
                                    @endif
                                    @error('subcontractor_id')
                                        <span class="form-error">{{ $message }}</span>
                                    @enderror
                                    @error('quantity')
                                        <span class="form-error">{{ $message }}</span>
                                    @enderror
                                </td>
                            @endif
                            @if($showQuantityColumn)
                                <td>{{ $isCustomerShipping
                                    ? $item->customer_shipping_available_quantity
                                    : ($isProcessShipping ? (int) $item->packed_quantity : $item->factory_quantity) }}</td>
                            @endif
                            <td>{{ $item->color ?? '-' }}</td>
                            <td>
                                @if($isCustomerShipping)
                                    <strong>Diterima PB</strong>
                                @elseif($factoryUser)
                                    @if($pendingStockReview)
                                        <strong>Menunggu konfirmasi stok fisik</strong>
                                        <p>PB meminta {{ $item->qty }} unit {{ $item->stock_stage === 'raw' ? 'mentah' : 'finishing' }}. Masukkan jumlah yang benar-benar tersedia.</p>
                                    @endif
                                    <strong>{{ $item->factory_status === 'Distribusi'
                                        ? 'Selesai di Factory'
                                        : $factoryStatusLabel }}</strong>
                                    @if(in_array($factoryDisplayStatus, ['Produksi', 'Finishing'], true) && filled($factoryDrawing))
                                        <p>Produksi: {{ $productionProgress }}/{{ $item->qty }}</p>
                                        @if($productionProgress > 0)
                                            <p>Finishing: {{ $finishingProgress }}/{{ $productionProgress }}</p>
                                        @endif
                                        @if($finishingProgress > 0)
                                            <p>Setel: {{ min((int) $item->packed_quantity, $finishingProgress) }}/{{ $finishingProgress }}</p>
                                        @endif
                                    @endif
                                    @if($factorySalePrice !== null)
                                    @endif
                                    @if($item->source !== 'Stock' && $factoryStatusLabel === 'New')
                                        <p class="muted">Status tetap New sampai foto kerja PF dan harga jual ke PB tersimpan.</p>
                                    @endif
                                    @if((int) $item->packed_quantity > 0)
                                        <p>Siap dikirim dari PF: {{ $item->packed_quantity }} unit</p>
                                    @endif
                                    @if((int) $item->factory_shipped_quantity > 0)
                                        <p>Dalam perjalanan / menunggu pemeriksaan PB: {{ $item->factory_shipped_quantity }} unit</p>
                                    @endif
                                @elseif($item->source === 'Stock'
                                    && (in_array($item->status, ['Distribusi', 'Dalam Perjalanan'], true)
                                        || ($item->status === 'Produksi' && $item->quality_unchecked_quantity > 0)
                                        || $item->service_quantity > 0))
                                    @php($stockInspectionQuantity = $item->status === 'Dalam Perjalanan'
                                        ? (int) $item->packed_quantity
                                        : $item->quality_unchecked_quantity)
                                    @if($stockInspectionQuantity > 0)
                                        <div class="stock-quality-actions">
                                            @foreach(['Bagus', 'Rusak', 'Kurang'] as $qualityResult)
                                                <button
                                                    type="button"
                                                    class="{{ $qualityResult === 'Bagus' ? 'btn primary' : 'btn' }}"
                                                    data-stock-quality-result="{{ $qualityResult }}"
                                                    data-stock-quality-url="{{ route('order-products.quality.store', $item) }}"
                                                    data-stock-quality-max="{{ $stockInspectionQuantity }}"
                                                    data-stock-quality-product="{{ $item->product }}"
                                                >
                                                    {{ $qualityResult }}
                                                </button>
                                            @endforeach
                                        </div>
                                    @endif
                                @elseif(in_array($item->status, ['Dalam Perjalanan', 'Proses Kirim'], true))
                                    <p>Hasil pemeriksaan PB: {{ $item->quality_inspected_quantity }}/{{ $item->finishing_completed_quantity }} unit</p>
                                    @if((int) $item->packed_quantity > 0)
                                        <p class="muted">{{ $item->packed_quantity }} unit masih tercatat siap dikirim dari PF.</p>
                                    @endif
                                    @if($item->quality_inspection_available_quantity > 0)
                                        <form action="{{ route('order-products.quality.store', $item) }}" method="POST" enctype="multipart/form-data" class="compact-form" data-quality-evidence-form>
                                            @csrf
                                            <label for="quality-result-{{ $item->id }}">Hasil pemeriksaan</label>
                                            <select id="quality-result-{{ $item->id }}" name="result" required data-quality-evidence-result>
                                                <option value="Bagus">Bagus</option>
                                                <option value="Rusak">Rusak</option>
                                                <option value="Kurang">Kurang (service Bali)</option>
                                            </select>
                                            <label for="quality-quantity-{{ $item->id }}">Jumlah</label>
                                            <input id="quality-quantity-{{ $item->id }}" type="number" name="quantity" min="1" max="{{ $item->quality_inspection_available_quantity }}" required>
                                            <label for="quality-note-{{ $item->id }}">Catatan</label>
                                            <textarea id="quality-note-{{ $item->id }}" name="note" rows="2" maxlength="1000"></textarea>
                                            <div data-quality-evidence-field hidden>
                                                <label for="quality-evidence-{{ $item->id }}">Bukti foto (wajib untuk Rusak/Kurang)</label>
                                                <input id="quality-evidence-{{ $item->id }}" type="file" name="evidence" accept="image/jpeg,image/png,image/webp" data-quality-evidence disabled>
                                            </div>
                                            @error('evidence')
                                                <span class="form-error">{{ $message }}</span>
                                            @enderror
                                            <button type="submit" class="btn primary">Simpan hasil QC</button>
                                        </form>
                                    @endif
                                @elseif(! $isCustomerShipping)
                                    <select
                                        class="product-status-select"
                                        name="items[{{ $item->id }}][status]"
                                        form="update-order-product-{{ $item->id }}"
                                        aria-label="Status produk {{ $item->product }}"
                                        data-original-status="{{ $factoryUser ? $item->factory_status : $item->status }}"
                                        data-status-photo-select
                                        required
                                    >
                                        @foreach($itemProductStatuses as $productStatus)
                                            <option
                                                value="{{ $productStatus }}"
                                                @selected(old("items.{$item->id}.status", $factoryUser ? $item->factory_status : $item->status) === $productStatus)
                                            >
                                                {{ $productStatus }}
                                            </option>
                                        @endforeach
                                    </select>
                                    @error("items.{$item->id}.status")
                                        <span class="form-error">{{ $message }}</span>
                                    @enderror
                                @endif
                            </td>
                            <td>
                                <span>{{ $targetDeadline?->format('M d Y') ?? '-' }}</span>
                                @if($remainingDays !== null)
                                    <small class="deadline-remaining">
                                        @if($remainingDays < 0)
                                            Terlambat {{ abs($remainingDays) }} hari
                                        @elseif($remainingDays === 0)
                                            Hari ini
                                        @else
                                            {{ $remainingDays }} hari lagi
                                        @endif
                                    </small>
                                @endif
                                @if($factoryUser ? $item->order->is_factory_urgent : $item->order->is_urgent)
                                    <span class="urgent">URGENT</span>
                                @endif
                            </td>
                            <td>
                                @if($isCustomerShipping)
                                    <p>Sudah dikirim: {{ (int) $item->customer_shipped_quantity }} unit</p>
                                    <form
                                        action="{{ route('order-products.customer-shipping.store', $item) }}"
                                        method="POST"
                                        class="compact-form"
                                    >
                                        @csrf
                                        <strong>Siap dikirim ke tamu · {{ $item->customer_shipping_available_quantity }} unit</strong>
                                        <label for="customer-shipping-quantity-{{ $item->id }}">Jumlah dikirim</label>
                                        <input
                                            id="customer-shipping-quantity-{{ $item->id }}"
                                            type="number"
                                            name="quantity"
                                            min="1"
                                            max="{{ $item->customer_shipping_available_quantity }}"
                                            value="{{ $item->customer_shipping_available_quantity }}"
                                            required
                                        >
                                        <button type="submit" class="btn primary">Catat sudah dikirim</button>
                                    </form>
                                @endif
                                @if($isProcessShipping
                                    && $factoryUser
                                    && (int) $item->packed_quantity > 0)
                                    <form
                                        action="{{ route('order-products.factory-shipping-check.store', $item) }}"
                                        method="POST"
                                        enctype="multipart/form-data"
                                        class="compact-form"
                                    >
                                        @csrf
                                        <strong>Daftar kirim PF · {{ $item->packed_quantity }} unit</strong>
                                        <label for="factory-shipping-result-{{ $item->id }}">Hasil pemeriksaan</label>
                                        <select id="factory-shipping-result-{{ $item->id }}" name="result" required data-shipping-evidence-result>
                                            <option value="Bagus">Bagus · kirim ke PB</option>
                                            <option value="Rusak Kirim">Rusak · tetap kirim ke PB</option>
                                            <option value="Rusak">Rusak · balik finishing</option>
                                            <option value="Hancur">Hancur · kembali produksi</option>
                                        </select>
                                        <label for="factory-shipping-quantity-{{ $item->id }}">Jumlah</label>
                                        <input
                                            id="factory-shipping-quantity-{{ $item->id }}"
                                            type="number"
                                            name="quantity"
                                            min="1"
                                            max="{{ $item->packed_quantity }}"
                                            value="{{ $item->packed_quantity }}"
                                            required
                                        >
                                        <div data-shipping-evidence-field hidden>
                                            <label for="factory-shipping-evidence-{{ $item->id }}">Bukti foto kerusakan</label>
                                            <input
                                                id="factory-shipping-evidence-{{ $item->id }}"
                                                type="file"
                                                name="evidence"
                                                accept="image/jpeg,image/png,image/webp"
                                                data-shipping-evidence
                                                disabled
                                            >
                                        </div>
                                        <button type="submit" class="btn primary">Simpan hasil kirim</button>
                                    </form>
                                @endif
                                @if($pendingStockReview)
                                    <form
                                        action="{{ route('order-items.stock-review.factory', $item) }}"
                                        method="POST"
                                        class="compact-form"
                                    >
                                        @csrf
                                        @method('PATCH')
                                        <label for="stock-review-quantity-{{ $item->id }}">Jumlah tersedia secara fisik</label>
                                        <input
                                            id="stock-review-quantity-{{ $item->id }}"
                                            type="number"
                                            name="available_quantity"
                                            min="0"
                                            max="{{ $item->qty }}"
                                            value="{{ $item->qty }}"
                                            required
                                        >
                                        <button type="submit" class="btn primary" name="action" value="confirm">Konfirmasi stok</button>
                                        <button type="submit" class="btn" name="action" value="decline" formnovalidate>Tidak ada · jadi Order</button>
                                    </form>
                                @endif
                                @if($canAssignSubcontractors && $subconEligible)
                                    <details class="subcon-allocation-details">
                                        <summary class="btn btn-secondary">Tugaskan Subcon</summary>
                                        <form action="{{ route('order-products.subcontractor-assignments.store', $item) }}" method="POST" class="compact-form" data-subcon-allocation-form>
                                            @csrf
                                            <label for="subcontractor-action-{{ $item->id }}">Subcon</label>
                                            <select id="subcontractor-{{ $item->id }}" name="subcontractor_id" required>
                                                <option value="">Pilih subcon</option>
                                                @foreach($subcontractors as $subcontractor)
                                                    @if($subcontractor->is_active)
                                                        @php($subcontractorCapacity = max(
                                                            0,
                                                            ((int) $subcontractor->employee_count * (int) $monthlyCapacityPerEmployee)
                                                                - (int) round((float) $subcontractor->active_capacity),
                                                        ))
                                                        <option value="{{ $subcontractor->id }}" @disabled($subcontractorCapacity === 0)>
                                                            {{ $subcontractor->name }} · {{ number_format($subcontractor->employee_count) }} karyawan · kapasitas tersedia Rp {{ number_format($subcontractorCapacity, 0, ',', '.') }}
                                                        </option>
                                                    @endif
                                                @endforeach
                                            </select>
                                            <div class="subcon-allocation-list" data-subcon-allocation-list>
                                                <div class="subcon-allocation-row" data-subcon-allocation-row>
                                                    <label>
                                                        <span>Jumlah</span>
                                                        <input type="number" name="allocations[0][quantity]" min="1" max="{{ $item->factory_qty_remaining }}" value="{{ $item->factory_qty_remaining }}" required>
                                                    </label>
                                                    <label>
                                                        <span>Harga per barang (Rp)</span>
                                                        <input type="text" name="allocations[0][unit_price]" inputmode="decimal" data-money-input required>
                                                    </label>
                                                    <button type="button" class="btn" data-remove-subcon-allocation hidden>Hapus baris</button>
                                                </div>
                                            </div>
                                            <button type="button" class="btn" data-add-subcon-allocation>+ Tambah harga berbeda</button>
                                            <label for="subcontractor-action-deadline-{{ $item->id }}">Deadline pekerjaan subcon</label>
                                            <input
                                                id="subcontractor-action-deadline-{{ $item->id }}"
                                                type="date"
                                                name="target_deadline"
                                                value="{{ $item->order->deadline?->format('Y-m-d') }}"
                                            >
                                            <button type="submit" class="btn primary">Tugaskan Subcon</button>
                                        </form>
                                    </details>
                                @endif
                                @if($canAssignTukang && $tukangEmployees->isNotEmpty())
                                    @php($tukangToday = now(auth()->user()->timezone())->toDateString())
                                    @php($tukangDefaultDeadline = $tukangOrderDeadline !== null
                                        ? $tukangOrderDeadline->toDateString()
                                        : $tukangToday)
                                    <details class="subcon-allocation-details">
                                        <summary class="btn btn-secondary">Tugaskan Tukang</summary>
                                        <form
                                            action="{{ route('order-items.piecework-assignments.store', $item) }}"
                                            method="POST"
                                            class="compact-form"
                                            data-factory-borongan-assignment-form
                                            data-order-deadline="{{ $boronganOrderDeadline?->toDateString() ?? '' }}"
                                        >
                                            @csrf
                                            <label for="tukang-employee-{{ $item->id }}">Tukang</label>
                                            <select id="tukang-employee-{{ $item->id }}" name="employee_id" required>
                                                <option value="">Pilih Tukang</option>
                                                @foreach($tukangEmployees as $tukangEmployee)
                                                    <option value="{{ $tukangEmployee->id }}">{{ $tukangEmployee->full_name }}</option>
                                                @endforeach
                                            </select>
                                            <label for="tukang-quantity-{{ $item->id }}">Jumlah target</label>
                                            <input
                                                id="tukang-quantity-{{ $item->id }}"
                                                type="number"
                                                name="target_quantity"
                                                min="1"
                                                max="{{ $tukangQuantityAvailable }}"
                                                value="{{ $tukangQuantityAvailable }}"
                                                required
                                            >
                                            <label for="tukang-unit-price-{{ $item->id }}">Tarif Tukang per unit (Rp)</label>
                                            <input
                                                id="tukang-unit-price-{{ $item->id }}"
                                                type="text"
                                                name="unit_price"
                                                inputmode="decimal"
                                                data-money-input
                                                autocomplete="off"
                                                required
                                            >
                                            <label for="tukang-deadline-{{ $item->id }}">Deadline</label>
                                            <input
                                                id="tukang-deadline-{{ $item->id }}"
                                                type="date"
                                                name="target_deadline"
                                                value="{{ $tukangDefaultDeadline }}"
                                                min="{{ $tukangToday }}"
                                                @if($tukangOrderDeadline) max="{{ $tukangOrderDeadline->toDateString() }}" @endif
                                                required
                                            >
                                            <button type="submit" class="btn primary">Simpan tugas Tukang</button>
                                        </form>
                                    </details>
                                @endif
                                @if($canAssignBorongan)
                                    <details class="subcon-allocation-details">
                                        <summary class="btn btn-secondary">Tugaskan Borongan</summary>
                                        <form
                                            action="{{ route('order-items.piecework-assignments.store', $item) }}"
                                            method="POST"
                                            class="compact-form"
                                        >
                                            @csrf
                                            <input type="hidden" name="work_type" value="Borongan">
                                            <label for="borongan-employee-{{ $item->id }}">Karyawan Borongan</label>
                                            <select id="borongan-employee-{{ $item->id }}" name="employee_id" required>
                                                <option value="">Pilih karyawan</option>
                                                @foreach($factoryEmployees as $factoryEmployee)
                                                    <option value="{{ $factoryEmployee->id }}">{{ $factoryEmployee->full_name }}</option>
                                                @endforeach
                                            </select>
                                            <label for="borongan-quantity-{{ $item->id }}">Jumlah target finishing</label>
                                            <input
                                                id="borongan-quantity-{{ $item->id }}"
                                                type="number"
                                                name="target_quantity"
                                                min="1"
                                                max="{{ $boronganQuantityAvailable }}"
                                                value="{{ $boronganQuantityAvailable }}"
                                                required
                                            >
                                            <label for="borongan-unit-price-{{ $item->id }}">Tarif Borongan per unit (Rp)</label>
                                            <input
                                                id="borongan-unit-price-{{ $item->id }}"
                                                type="text"
                                                name="unit_price"
                                                inputmode="decimal"
                                                data-money-input
                                                autocomplete="off"
                                                required
                                            >
                                            <label for="borongan-deadline-{{ $item->id }}">Deadline</label>
                                            <input
                                                id="borongan-deadline-{{ $item->id }}"
                                                type="date"
                                                name="target_deadline"
                                                value="{{ $boronganDefaultDeadline }}"
                                                min="{{ $boronganToday }}"
                                                data-factory-borongan-deadline
                                                required
                                            >
                                            <p class="attendance-late" data-order-deadline-warning role="alert" hidden>
                                                Deadline tugas melewati deadline Factory order. Tugas tetap dapat diberikan, tetapi akan ditandai terlambat.
                                            </p>
                                            <button type="submit" class="btn primary">Simpan tugas Borongan</button>
                                        </form>
                                    </details>
                                @endif
                                @if($canAssignHarian)
                                    <details class="subcon-allocation-details">
                                        <summary class="btn btn-secondary">Tugaskan Harian</summary>
                                        <form
                                            action="{{ route('admin.finishing-assignments.store') }}"
                                            method="POST"
                                            class="compact-form"
                                        >
                                            @csrf
                                            <input type="hidden" name="order_item_id" value="{{ $item->id }}">
                                            <input type="hidden" name="is_rework" value="0">
                                            <label for="harian-employee-{{ $item->id }}">Karyawan Harian</label>
                                            <select id="harian-employee-{{ $item->id }}" name="employee_id" required>
                                                <option value="">Pilih karyawan</option>
                                                @foreach($dailyEmployees as $dailyEmployee)
                                                    <option value="{{ $dailyEmployee->id }}">{{ $dailyEmployee->full_name }}</option>
                                                @endforeach
                                            </select>
                                            <label for="harian-quantity-{{ $item->id }}">Jumlah setel</label>
                                            <input
                                                id="harian-quantity-{{ $item->id }}"
                                                type="number"
                                                name="target_quantity"
                                                min="1"
                                                max="{{ $item->finishing_quantity_available }}"
                                                value="{{ $item->finishing_quantity_available }}"
                                                required
                                            >
                                            <button type="submit" class="btn primary">Simpan tugas Harian</button>
                                        </form>
                                    </details>
                                @endif
                                @if(! $factoryUser && $item->source === 'Stock')
                                    @foreach($item->services as $service)
                                        <form
                                            action="{{ route('order-item-services.result.store', $service) }}"
                                            method="POST"
                                            enctype="multipart/form-data"
                                            class="compact-form"
                                            data-quality-evidence-form
                                        >
                                            @csrf
                                            <strong>Service {{ $service->severity }} · {{ $service->quantity }} unit</strong>
                                            <label for="service-quantity-{{ $service->id }}">Jumlah diproses</label>
                                            <div class="stock-quality-quantity-control">
                                                <input
                                                    id="service-quantity-{{ $service->id }}"
                                                    type="number"
                                                    name="quantity"
                                                    min="1"
                                                    max="{{ $service->quantity }}"
                                                    value="{{ $service->quantity }}"
                                                    required
                                                >
                                                <button type="button" class="btn" data-service-fill-all>Semua</button>
                                            </div>
                                            <label for="service-evidence-{{ $service->id }}">Bukti foto (wajib jika dikirim ke PF)</label>
                                            <input id="service-evidence-{{ $service->id }}" type="file" name="evidence" accept="image/jpeg,image/png,image/webp" data-quality-evidence>
                                            @error('evidence')
                                                <span class="form-error">{{ $message }}</span>
                                            @enderror
                                            <div class="stock-quality-actions">
                                                <button class="btn primary" type="submit" name="result" value="Bagus">Bagus</button>
                                                <button class="btn" type="submit" name="result" value="Rusak">Rusak · kirim PF</button>
                                            </div>
                                        </form>
                                    @endforeach
                                @endif
                                @if($hasStatusSelect && ! $isCustomerShipping)
                                    <form
                                        id="update-order-product-{{ $item->id }}"
                                        action="{{ route('order-products.update', $item) }}"
                                        method="POST"
                                        enctype="multipart/form-data"
                                    >
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit" class="btn primary product-save-button">Save</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                        @if($stagnantItemId === $item->id)
                            <tr>
                                <td colspan="{{ $columnCount }}">
                                    <span class="stagnant-product-warning" role="alert" data-stagnant-product-warning>
                                        Peringatan: progres produk ini tidak berubah selama 7 hari.
                                    </span>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr>
                            <td colspan="{{ $columnCount }}">Tidak ada produk pada tahap ini.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @unless($factoryUser)
            <dialog
                class="stock-quality-dialog"
                data-stock-quality-dialog
                aria-labelledby="stock-quality-dialog-title"
                aria-describedby="stock-quality-dialog-description"
            >
                <form method="POST" enctype="multipart/form-data" class="stock-quality-form" data-stock-quality-form>
                    @csrf
                    <h2 id="stock-quality-dialog-title" data-stock-quality-title>Pemeriksaan Stock</h2>
                    <p id="stock-quality-dialog-description" data-stock-quality-description></p>
                    <input type="hidden" name="result" data-stock-quality-result-value>
                    <div data-stock-quality-severity-field hidden>
                        <label for="stock-quality-dialog-severity">Tingkat kerusakan</label>
                        <select
                            id="stock-quality-dialog-severity"
                            name="severity"
                            data-stock-quality-severity
                        >
                            <option value="">Pilih tingkat kerusakan</option>
                            <option value="Ringan">Ringan · Service di PB</option>
                            <option value="Parah">Parah · Kirim ke PF/Produksi</option>
                        </select>
                    </div>
                    <label for="stock-quality-dialog-quantity">Jumlah yang diperiksa</label>
                    <div class="stock-quality-quantity-control">
                        <input
                            id="stock-quality-dialog-quantity"
                            type="number"
                            name="quantity"
                            min="1"
                            required
                            data-stock-quality-quantity
                        >
                        <button type="button" class="btn" data-stock-quality-fill-all>Semua</button>
                    </div>
                    <label for="stock-quality-dialog-evidence">Bukti foto (wajib untuk Rusak/Kurang)</label>
                    <input
                        id="stock-quality-dialog-evidence"
                        type="file"
                        name="evidence"
                        accept="image/jpeg,image/png,image/webp"
                        data-stock-quality-evidence
                    >
                    @error('evidence')
                        <span class="form-error">{{ $message }}</span>
                    @enderror
                    <div class="stock-quality-dialog-actions">
                        <button type="button" class="btn" data-stock-quality-close>Batal</button>
                        <button type="submit" class="btn primary" data-stock-quality-submit>Simpan hasil QC</button>
                    </div>
                </form>
            </dialog>
        @endunless

        {{ $items->links() }}
    </section>
    <script>
        document.querySelectorAll('[data-subcon-allocation-form]').forEach((form) => {
            const list = form.querySelector('[data-subcon-allocation-list]');
            const addButton = form.querySelector('[data-add-subcon-allocation]');

            addButton?.addEventListener('click', () => {
                const firstRow = list.querySelector('[data-subcon-allocation-row]');
                const row = firstRow.cloneNode(true);
                const index = list.querySelectorAll('[data-subcon-allocation-row]').length;

                row.querySelectorAll('[name]').forEach((field) => {
                    field.name = field.name.replace(/\[\d+\]/, `[${index}]`);
                    if (field.type === 'number' || field.type === 'text') {
                        field.value = '';
                    }
                });
                row.querySelector('[data-remove-subcon-allocation]')?.removeAttribute('hidden');
                list.appendChild(row);
            });

            list.addEventListener('click', (event) => {
                const removeButton = event.target.closest('[data-remove-subcon-allocation]');
                if (! removeButton) {
                    return;
                }

                if (list.querySelectorAll('[data-subcon-allocation-row]').length > 1) {
                    removeButton.closest('[data-subcon-allocation-row]').remove();
                    list.querySelectorAll('[data-subcon-allocation-row]').forEach((row, index) => {
                        row.querySelectorAll('[name]').forEach((field) => {
                            field.name = field.name.replace(/\[\d+\]/, `[${index}]`);
                        });
                    });
                }
            });
        });
    </script>
@endsection
