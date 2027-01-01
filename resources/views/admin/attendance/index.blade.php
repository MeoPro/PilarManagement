@extends('layouts.admin')

@section('title', 'Absensi')

@section('content')
    @php($heading = $workType !== '' ? 'Absensi '.$workType : 'Absensi Harian & Borongan')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Operasional</p>
            <h1>{{ $heading }}</h1>
            @if($canRecordTukang)
                <p>Tukang menyelesaikan tugas produksi dengan pemeriksaan kualitas, Borongan mengerjakan finishing, lalu Harian menyelesaikan setel sebelum produk masuk Proses Kirim.</p>
            @else
                <p>Borongan mengerjakan finishing, lalu Harian menyelesaikan setel sebelum produk masuk Proses Kirim.</p>
            @endif
        </div>
        @if(auth()->user()->canAccessMenu('employees'))
            <a class="btn" href="{{ route('admin.employees.index') }}">Daftar Karyawan</a>
        @endif
    </div>

    <nav class="attendance-type-tabs employee-filter-tabs work-filter-tabs" aria-label="Jenis absensi">
        @if($canRecordTukang)
            <a class="employee-filter-tab {{ $workType === 'Tukang' ? 'is-active' : '' }}" href="{{ route('admin.attendance.index', ['work_type' => 'Tukang', 'business_unit' => $unitFilter]) }}" @if($workType === 'Tukang') aria-current="page" @endif>Tukang</a>
            <a class="employee-filter-tab {{ $workType === 'Borongan' ? 'is-active' : '' }}" href="{{ route('admin.attendance.index', ['work_type' => 'Borongan', 'business_unit' => $unitFilter]) }}" @if($workType === 'Borongan') aria-current="page" @endif>Borongan</a>
            <a class="employee-filter-tab {{ $workType === 'Harian' ? 'is-active' : '' }}" href="{{ route('admin.attendance.index', ['work_type' => 'Harian', 'business_unit' => $unitFilter]) }}" @if($workType === 'Harian') aria-current="page" @endif>Harian</a>
        @else
            <a class="employee-filter-tab {{ $workType === 'Harian' ? 'is-active' : '' }}" href="{{ route('admin.attendance.index', ['work_type' => 'Harian', 'business_unit' => $unitFilter]) }}" @if($workType === 'Harian') aria-current="page" @endif>Harian</a>
            <a class="employee-filter-tab {{ $workType === 'Borongan' ? 'is-active' : '' }}" href="{{ route('admin.attendance.index', ['work_type' => 'Borongan', 'business_unit' => $unitFilter]) }}" @if($workType === 'Borongan') aria-current="page" @endif>Borongan</a>
        @endif
    </nav>

    <p class="muted">Absensi hari ini: {{ $localNow->format('M d Y') }} {{ $timezoneLabel }}</p>

    @if(session('success'))
        <p class="message" role="status">{{ session('success') }}</p>
    @endif
    @if(session('error'))
        <p class="error" role="alert">{{ session('error') }}</p>
    @endif
    @if($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif
    <p class="message" data-attendance-feedback role="status" aria-live="polite" hidden></p>

    @if($canSelectUnit)
        <form action="{{ route('admin.attendance.index') }}" method="GET" class="search-form attendance-unit-filter">
            @if($workType !== '')
                <input type="hidden" name="work_type" value="{{ $workType }}">
            @endif
            <select name="business_unit" aria-label="Filter unit absensi">
                <option value="">Semua Unit</option>
                @foreach($businessUnits as $unit => $label)
                    <option value="{{ $unit }}" @selected($unitFilter === $unit)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn">Filter</button>
        </form>
    @endif

    @if($workType === '' && $openPieceworkAssignments->isNotEmpty())
        <section class="card piecework-active-assignment-actions" aria-label="Tugas produksi aktif">
            <h2>Tugas yang sedang dikerjakan</h2>
            @foreach($openPieceworkAssignments as $assignment)
                @php($alreadyProduced = (int) $assignment->produced_quantity)
                @php($completedQuantity = (int) $assignment->completed_quantity)
                @php($cancelledQuantity = (int) $assignment->cancelled_quantity)
                @php($remainingQuantity = max($assignment->target_quantity - $alreadyProduced - $completedQuantity - $cancelledQuantity, 0))
                @php($assignmentContext = $assignment->employee->employee_type === 'Tukang'
                    ? 'produksi'
                    : ($assignment->employee->business_unit === \App\Models\User::UNIT_FACTORY ? 'finishing' : 'borongan'))
                <details class="piecework-assignment-details">
                    <summary class="piecework-assignment-summary">
                        <strong>{{ $assignment->employee->full_name }}</strong>
                        · {{ $assignment->employee->employee_type }}
                        · {{ $assignment->product_name }}
                        · {{ $alreadyProduced + $completedQuantity }}/{{ $assignment->target_quantity }}
                    </summary>
                    <div class="piecework-assignment-detail">
                        <p>Nama: {{ $assignment->product_name }}</p>
                        @if($assignment->orderItem?->order)
                            <p>SPK #{{ $assignment->orderItem->order->order_id }}</p>
                        @endif
                        <p>Jumlah selesai: {{ $alreadyProduced + $completedQuantity }} / {{ $assignment->target_quantity }} target · {{ $remainingQuantity }} tersisa</p>
                        <p>Harga: Rp {{ number_format((float) ($assignment->unit_price ?? 0), 0, ',', '.') }} / barang</p>
                        <p>Deadline: {{ $assignment->target_deadline->format('M d Y') }}</p>
                        @if($remainingQuantity > 0)
                            <div class="piecework-assignment-buttons">
                                <button type="button" class="btn" data-piecework-action="cancel" data-piecework-context="{{ $assignmentContext }}" data-piecework-url="{{ route('admin.piecework-assignments.cancel-quantity', $assignment) }}" data-piecework-product="{{ $assignment->product_name }}" data-piecework-remaining="{{ $remainingQuantity }}">Batalkan tugas</button>
                                @if($assignment->employee->employee_type === 'Borongan'
                                    || ($assignment->employee->business_unit === \App\Models\User::UNIT_FACTORY && $assignment->employee->employee_type === 'Tukang'))
                                    <button type="button" class="btn" data-piecework-action="damage" data-piecework-context="produksi" data-piecework-url="{{ route('admin.piecework-assignments.damage', $assignment) }}" data-piecework-product="{{ $assignment->product_name }}" data-piecework-remaining="{{ $remainingQuantity }}">Rusak</button>
                                @endif
                                <button type="button" class="btn primary" data-piecework-action="complete" data-piecework-context="{{ $assignmentContext }}" data-piecework-url="{{ route('admin.piecework-assignments.complete', $assignment) }}" data-piecework-product="{{ $assignment->product_name }}" data-piecework-remaining="{{ $remainingQuantity }}">Selesaikan tugas</button>
                            </div>
                        @endif
                    </div>
                </details>
            @endforeach
        </section>
    @endif

    @if($workType === '')
        <section class="card attendance-type-prompt">
            <h2>Pilih Harian atau Borongan</h2>
            <p class="muted">Gunakan tombol jenis kerja di atas untuk menampilkan karyawan pada alur yang ingin dicatat.</p>
        </section>
    @else
    <div class="table-wrapper">
        <table class="attendance-table attendance-table--mobile-{{ $mobileAttendanceSession }}">
            <thead>
                <tr>
                    <th>Karyawan</th>
                    @if($canSelectUnit)
                        <th>Unit</th>
                    @endif
                    @if($workType === 'Harian')
                        <th class="attendance-session-morning">Absensi Sesi 1</th>
                        <th class="attendance-session-afternoon">Absensi Sesi 2</th>
                        <th>Lembur</th>
                    @else
                        <th class="attendance-session-morning">Absensi Sesi 1 (Pagi)</th>
                        <th class="attendance-session-afternoon">Absensi Sesi 2 (Siang)</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($employees as $employee)
                    @php($morningAttendance = $employee->attendances->firstWhere('session', 'morning'))
                    @php($afternoonAttendance = $employee->attendances->firstWhere('session', 'afternoon'))
                    @php($entryWorkType = $workType)
                    @php($canRecordBaliBoronganAttendance = $employee->canRecordBaliBoronganAttendance())
                    <tr id="employee-{{ $employee->id }}">
                        <td>
                                <a href="{{ route('admin.employees.attendance-history', $employee) }}">
                                    <strong>{{ $employee->full_name }}</strong>
                                </a>
                                @if($workType === 'Tukang'
                                    && $employee->business_unit === \App\Models\User::UNIT_FACTORY
                                    && auth()->user()->canAccessMenu('order_products'))
                                    <div class="attendance-employee-action-stack">
                                    @php($eligibleTukangItems = $pieceworkOrders
                                        ->flatMap(fn ($pieceworkOrder) => $pieceworkOrder->items)
                                        ->filter(fn ($orderItem) => $orderItem->factory_status !== 'Service'
                                            || $orderItem->source !== 'Stock')
                                        ->filter(fn ($orderItem) => (int) $orderItem->factory_production_qty_remaining > 0))
                                    @if($eligibleTukangItems->isNotEmpty())
                                        @php($firstTukangItem = $eligibleTukangItems->first())
                                        @php($firstTukangDeadline = $firstTukangItem->order->factory_deadline ?? $firstTukangItem->order->deadline)
                                        <details class="piecework-production-details">
                                            <summary class="btn btn-secondary">+ Tugaskan Tukang</summary>
                                            <form
                                                action="{{ route('order-items.piecework-assignments.store', $firstTukangItem) }}"
                                                method="POST"
                                                class="piecework-assignment-edit-form"
                                                data-factory-piecework-attendance-form
                                            >
                                                @csrf
                                                <input type="hidden" name="employee_id" value="{{ $employee->id }}">
                                                <input type="hidden" name="work_type" value="Tukang">
                                                <label>
                                                    <span>Produk SPK</span>
                                                    <select name="order_item_id" required data-factory-piecework-product-select>
                                                        @foreach($eligibleTukangItems as $orderItem)
                                                            @php($orderDeadline = $orderItem->order->factory_deadline ?? $orderItem->order->deadline)
                                                            @php($availableQuantity = (int) $orderItem->factory_production_qty_remaining)
                                                            <option
                                                                value="{{ $orderItem->id }}"
                                                                data-url="{{ route('order-items.piecework-assignments.store', $orderItem) }}"
                                                                data-available="{{ $availableQuantity }}"
                                                                data-deadline="{{ $orderDeadline?->toDateString() ?? '' }}"
                                                            >
                                                                #{{ $orderItem->order->order_id }} · {{ $orderItem->product }} (sisa {{ $availableQuantity }})
                                                            </option>
                                                        @endforeach
                                                    </select>
                                                </label>
                                                <label>
                                                    <span>Jumlah</span>
                                                    <input type="number" name="target_quantity" min="1" max="{{ (int) $firstTukangItem->factory_production_qty_remaining }}" value="{{ min(1, (int) $firstTukangItem->factory_production_qty_remaining) }}" required data-factory-piecework-quantity>
                                                </label>
                                                <label>
                                                    <span>Tarif per unit (Rp)</span>
                                                    <input type="text" name="unit_price" inputmode="decimal" data-money-input autocomplete="off" required>
                                                </label>
                                                <label>
                                                    <span>Deadline</span>
                                                    <input type="date" name="target_deadline" value="{{ $firstTukangDeadline !== null && $firstTukangDeadline->toDateString() >= $localNow->toDateString() ? $firstTukangDeadline->toDateString() : $localNow->toDateString() }}" min="{{ $localNow->toDateString() }}" required data-factory-piecework-deadline>
                                                </label>
                                                <p class="attendance-late" data-order-deadline-warning role="alert" hidden>
                                                    Deadline tugas melewati deadline order. Tugas tetap dapat diberikan, tetapi akan ditandai terlambat.
                                                </p>
                                                <button type="submit" class="btn primary">Tugaskan Tukang</button>
                                            </form>
                                        </details>
                                    @endif
                                    </div>
                                @endif
                            @if($workType === 'Tukang'
                                && $employee->business_unit === \App\Models\User::UNIT_FACTORY
                                && $employee->pieceworkAssignments->isNotEmpty())
                                <details class="piecework-assignment-list">
                                    <summary aria-label="Lihat detail tugas produksi">
                                        <x-layout.icon name="chevron-down" class="piecework-dropdown-icon" />
                                        <span>List Produksi ({{ $employee->pieceworkAssignments->count() }})</span>
                                    </summary>
                                    @foreach($employee->pieceworkAssignments as $assignment)
                                        @php($alreadyProduced = (int) $assignment->produced_quantity)
                                        @php($completedQuantity = (int) $assignment->completed_quantity)
                                        @php($cancelledQuantity = (int) $assignment->cancelled_quantity)
                                        @php($remainingQuantity = max($assignment->target_quantity - $alreadyProduced - $completedQuantity - $cancelledQuantity, 0))
                                        @php($remainingDays = (int) $localNow->copy()->startOfDay()->diff($assignment->target_deadline)->format('%r%a'))
                                        <details class="piecework-assignment-details">
                                            <summary class="piecework-assignment-summary">
                                                <strong>{{ $assignment->product_name }}</strong>
                                                · {{ $alreadyProduced + $completedQuantity }}/{{ $assignment->target_quantity }}
                                                · Deadline {{ $assignment->target_deadline->format('M d Y') }}
                                                @if($remainingDays >= 0)
                                                    · Sisa {{ $remainingDays }} hari
                                                @else
                                                    · Terlambat · perlu tindak lanjut ({{ abs($remainingDays) }} hari)
                                                @endif
                                            </summary>
                                            <div class="piecework-assignment-detail">
                                                <p>Nama: {{ $assignment->product_name }}</p>
                                                @if($assignment->orderItem?->order)
                                                    <p>SPK #{{ $assignment->orderItem->order->order_id }}</p>
                                                @endif
                                                <p>Jumlah selesai: {{ $alreadyProduced + $completedQuantity }} / {{ $assignment->target_quantity }} target · {{ $remainingQuantity }} tersisa</p>
                                                <p>Harga: Rp {{ number_format((float) ($assignment->unit_price ?? 0), 0, ',', '.') }} / barang</p>
                                                <p>Deadline: {{ $assignment->target_deadline->format('M d Y') }}</p>
                                                @if($remainingQuantity > 0)
                                                    <div class="piecework-assignment-buttons">
                                                        <button type="button" class="btn" data-piecework-action="cancel" data-piecework-context="produksi" data-piecework-url="{{ route('admin.piecework-assignments.cancel-quantity', $assignment) }}" data-piecework-product="{{ $assignment->product_name }}" data-piecework-remaining="{{ $remainingQuantity }}">Batalkan tugas</button>
                                                        <button type="button" class="btn" data-piecework-action="damage" data-piecework-context="produksi" data-piecework-url="{{ route('admin.piecework-assignments.damage', $assignment) }}" data-piecework-product="{{ $assignment->product_name }}" data-piecework-remaining="{{ $remainingQuantity }}">Rusak</button>
                                                        <button type="button" class="btn primary" data-piecework-action="complete" data-piecework-context="produksi" data-piecework-url="{{ route('admin.piecework-assignments.complete', $assignment) }}" data-piecework-product="{{ $assignment->product_name }}" data-piecework-remaining="{{ $remainingQuantity }}">Selesaikan tugas</button>
                                                    </div>
                                                @endif
                                            </div>
                                        </details>
                                    @endforeach
                                </details>
                            @endif
                            @if($workType === 'Harian' && $employee->business_unit === \App\Models\User::UNIT_FACTORY)
                                @php($todayFinishingAssignments = $employee->finishingAssignments)
                                @php($availableFinishingItems = $finishingOrderItems->filter(fn ($item) => $item->finishing_quantity_available > 0 || $item->rework_quantity_available > 0))
                                @if($availableFinishingItems->isNotEmpty())
                                    <details class="piecework-production-details">
                                        <summary class="btn btn-secondary">+ Tugaskan setel</summary>
                                        <small>Waktu mulai otomatis saat tugas diberikan. Tugas ini tidak menambah upah harian.</small>
                                        <form action="{{ route('admin.finishing-assignments.store') }}" method="POST" class="piecework-assignment-edit-form" data-finishing-assignment-form>
                                            @csrf
                                            <input type="hidden" name="employee_id" value="{{ $employee->id }}">
                                            <label>
                                                <span>Produk SPK</span>
                                                <select name="order_item_id" required data-finishing-product-select>
                                                    <option value="">Pilih produk</option>
                                                    @foreach($availableFinishingItems as $finishingItem)
                                                        @if($finishingItem->finishing_quantity_available > 0)
                                                            <option
                                                                value="{{ $finishingItem->id }}"
                                                                data-is-rework="0"
                                                                data-available="{{ $finishingItem->finishing_quantity_available }}"
                                                            >
                                                                #{{ $finishingItem->order->order_id }} · {{ $finishingItem->product }} · Finishing ({{ $finishingItem->finishing_quantity_available }} unit)
                                                            </option>
                                                        @endif
                                                        @if($finishingItem->rework_quantity_available > 0)
                                                            <option
                                                                value="{{ $finishingItem->id }}"
                                                                data-is-rework="1"
                                                                data-available="{{ $finishingItem->rework_quantity_available }}"
                                                            >
                                                                #{{ $finishingItem->order->order_id }} · {{ $finishingItem->product }} · Rusak / Service ({{ $finishingItem->rework_quantity_available }} unit)
                                                            </option>
                                                        @endif
                                                    @endforeach
                                                </select>
                                            </label>
                                            <input type="hidden" name="is_rework" value="0" data-finishing-type>
                                            <label>
                                                <span>Jumlah</span>
                                                <input type="number" name="target_quantity" min="1" required data-finishing-quantity>
                                            </label>
                                            <button type="submit" class="btn primary" data-finishing-submit>Mulai tugas</button>
                                        </form>
                                    </details>
                                @endif
                                @if($todayFinishingAssignments->isNotEmpty())
                                    <details class="piecework-assignment-list">
                                        <summary aria-label="Lihat detail tugas setel Harian">
                                            <x-layout.icon name="chevron-down" class="piecework-dropdown-icon" />
                                            <span>List Setel ({{ $todayFinishingAssignments->count() }})</span>
                                        </summary>
                                        @foreach($todayFinishingAssignments as $assignment)
                                            @php($finishingRemaining = $assignment->remaining_quantity)
                                            @php($isFinishingClosed = $assignment->completed_at !== null || $assignment->cancelled_at !== null)
                                            <details class="piecework-assignment-details">
                                                <summary class="piecework-assignment-summary">
                                                    <strong>{{ $assignment->orderItem->product }}</strong>
                                                    <span class="piecework-assignment-status {{ $assignment->cancelled_at !== null ? 'is-cancelled' : ($assignment->completed_at !== null ? 'is-completed' : 'is-open') }}">
                                                        {{ $assignment->cancelled_at !== null ? 'Dibatalkan' : ($assignment->completed_at !== null ? 'Selesai' : 'Berjalan') }}
                                                    </span>
                                                    · SPK #{{ $assignment->orderItem->order->order_id }}
                                                    · {{ $assignment->is_rework
                                                        ? ($assignment->orderItem?->factory_status === 'Service' ? 'Service PF' : 'Setel ulang')
                                                        : 'Setel' }}
                                                </summary>
                                                <div class="piecework-assignment-detail">
                                                    <p>
                                                        Mulai {{ $assignment->started_at->copy()->setTimezone($localNow->getTimezone())->format('M d Y H:i') }}
                                                        · Selesai {{ $assignment->completed_quantity }}/{{ $assignment->target_quantity }}
                                                        · Sisa {{ $finishingRemaining }}
                                                        · Kualitas Bagus {{ $assignment->quality_good_quantity }} / Kurang {{ $assignment->quality_less_quantity }}
                                                    </p>
                                                    @if($assignment->completion_note)
                                                        <p>Catatan selesai: {{ $assignment->completion_note }}</p>
                                                    @endif
                                                    @if($assignment->cancellation_note)
                                                        <p>Alasan batal: {{ $assignment->cancellation_note }}</p>
                                                    @endif
                                                    @if(! $isFinishingClosed && $finishingRemaining > 0)
                                                        <div class="piecework-assignment-buttons">
                                                            <button type="button" class="btn" data-piecework-action="damage" data-piecework-context="setel" data-piecework-url="{{ route('admin.finishing-assignments.damage', $assignment) }}" data-piecework-product="{{ $assignment->orderItem->product }}" data-piecework-remaining="{{ $finishingRemaining }}">Rusak</button>
                                                            <button type="button" class="btn" data-piecework-action="cancel" data-piecework-context="finishing" data-piecework-url="{{ route('admin.finishing-assignments.cancel', $assignment) }}" data-piecework-product="{{ $assignment->orderItem->product }}" data-piecework-remaining="{{ $finishingRemaining }}">Batalkan tugas</button>
                                                            <button type="button" class="btn primary" data-piecework-action="complete" data-piecework-context="finishing" data-piecework-url="{{ route('admin.finishing-assignments.complete', $assignment) }}" data-piecework-product="{{ $assignment->orderItem->product }}" data-piecework-remaining="{{ $finishingRemaining }}">Selesaikan tugas</button>
                                                        </div>
                                                    @endif
                                                </div>
                                            </details>
                                        @endforeach
                                    </details>
                                @endif
                            @endif
                            @if($workType === 'Borongan'
                                && $employee->business_unit === \App\Models\User::UNIT_FACTORY
                                && auth()->user()->canAccessMenu('order_products'))
                                @php($eligibleBoronganItems = $pieceworkOrders
                                    ->flatMap(fn ($pieceworkOrder) => $pieceworkOrder->items)
                                    ->filter(fn ($orderItem) => $orderItem->borongan_finishing_quantity_available > $orderItem->pieceworkAssignments->sum(fn ($assignment) => max(
                                        (int) $assignment->target_quantity
                                            - (int) ($assignment->produced_quantity ?? 0)
                                            - (int) $assignment->completed_quantity
                                            - (int) $assignment->cancelled_quantity,
                                        0,
                                    ))))
                                @if($eligibleBoronganItems->isNotEmpty())
                                    @php($firstBoronganItem = $eligibleBoronganItems->first())
                                    @php($firstBoronganDeadline = $firstBoronganItem->order->factory_deadline ?? $firstBoronganItem->order->deadline)
                                    @php($firstBoronganReservedQuantity = $firstBoronganItem->pieceworkAssignments->sum(fn ($assignment) => max(
                                        (int) $assignment->target_quantity
                                            - (int) ($assignment->produced_quantity ?? 0)
                                            - (int) $assignment->completed_quantity
                                            - (int) $assignment->cancelled_quantity,
                                        0,
                                    )))
                                    @php($firstBoronganAvailableQuantity = max(
                                        (int) $firstBoronganItem->borongan_finishing_quantity_available - $firstBoronganReservedQuantity,
                                        0,
                                    ))
                                    <details class="piecework-production-details">
                                        <summary class="btn btn-secondary">+ Tugaskan Borongan</summary>
                                        <small>Pilih produk finishing, jumlah, tarif, dan deadline sebelum mulai dikerjakan.</small>
                                        <form
                                            action="{{ route('order-items.piecework-assignments.store', $firstBoronganItem) }}"
                                            method="POST"
                                            class="piecework-assignment-edit-form"
                                            data-factory-piecework-attendance-form
                                        >
                                            @csrf
                                            <input type="hidden" name="employee_id" value="{{ $employee->id }}">
                                            <input type="hidden" name="work_type" value="Borongan">
                                            <label>
                                                <span>Produk SPK</span>
                                                <select name="order_item_id" required data-factory-piecework-product-select>
                                                    @foreach($eligibleBoronganItems as $orderItem)
                                                        @php($orderDeadline = $orderItem->order->factory_deadline ?? $orderItem->order->deadline)
                                                        @php($reservedQuantity = $orderItem->pieceworkAssignments->sum(fn ($assignment) => max(
                                                            (int) $assignment->target_quantity
                                                                - (int) ($assignment->produced_quantity ?? 0)
                                                                - (int) $assignment->completed_quantity
                                                                - (int) $assignment->cancelled_quantity,
                                                            0,
                                                        )))
                                                        @php($availableQuantity = max((int) $orderItem->borongan_finishing_quantity_available - $reservedQuantity, 0))
                                                        <option
                                                            value="{{ $orderItem->id }}"
                                                            data-url="{{ route('order-items.piecework-assignments.store', $orderItem) }}"
                                                            data-available="{{ $availableQuantity }}"
                                                            data-deadline="{{ $orderDeadline?->toDateString() ?? '' }}"
                                                        >
                                                            #{{ $orderItem->order->order_id }} · {{ $orderItem->product }} (sisa {{ $availableQuantity }})
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </label>
                                            <label>
                                                <span>Jumlah</span>
                                                <input type="number" name="target_quantity" min="1" max="{{ $firstBoronganAvailableQuantity }}" value="1" required data-factory-piecework-quantity>
                                            </label>
                                            <label>
                                                <span>Tarif per unit (Rp)</span>
                                                <input type="text" name="unit_price" inputmode="decimal" data-money-input autocomplete="off" required>
                                            </label>
                                            <label>
                                                <span>Deadline</span>
                                                <input
                                                    type="date"
                                                    name="target_deadline"
                                                    value="{{ $firstBoronganDeadline !== null && $firstBoronganDeadline->toDateString() >= $localNow->toDateString() ? $firstBoronganDeadline->toDateString() : $localNow->toDateString() }}"
                                                    min="{{ $localNow->toDateString() }}"
                                                    required
                                                    data-factory-piecework-deadline
                                                >
                                            </label>
                                            <p class="attendance-late" data-order-deadline-warning role="alert" hidden>
                                                Deadline tugas melewati deadline order. Tugas tetap dapat diberikan, tetapi akan ditandai terlambat.
                                            </p>
                                            <button type="submit" class="btn primary">Tugaskan Borongan</button>
                                        </form>
                                    </details>
                                @endif
                            @endif
                            @if($workType === 'Borongan' && $employee->business_unit === \App\Models\User::UNIT_BALI)
                                @php($isOldAssignmentForm = (string) old('assignment_form_employee') === (string) $employee->id)
                                <details class="piecework-production-details" @if($isOldAssignmentForm) open @endif>
                                    <summary class="btn btn-secondary">+ Tugaskan Borongan</summary>
                                    <small>Tetapkan barang, jumlah, harga, dan deadline sebelum mulai dikerjakan.</small>
                                    <form
                                        action="{{ route('admin.employees.piecework-assignments.store', $employee) }}"
                                        method="POST"
                                        class="piecework-assignment-edit-form"
                                    >
                                        @csrf
                                        <input type="hidden" name="assignment_form_employee" value="{{ $employee->id }}">
                                        <label>
                                            <span>Nama barang / tugas</span>
                                            <input
                                                type="text"
                                                name="product_name"
                                                value="{{ $isOldAssignmentForm ? old('product_name') : '' }}"
                                                maxlength="255"
                                                required
                                            >
                                        </label>
                                        <label>
                                            <span>Jumlah target</span>
                                            <input
                                                type="number"
                                                name="target_quantity"
                                                value="{{ $isOldAssignmentForm ? old('target_quantity', 1) : 1 }}"
                                                min="1"
                                                required
                                            >
                                        </label>
                                        <label>
                                            <span>Harga per barang</span>
                                            <input
                                                type="text"
                                                name="unit_price"
                                                value="{{ $isOldAssignmentForm ? old('unit_price') : '' }}"
                                                inputmode="decimal"
                                                data-money-input
                                                autocomplete="off"
                                                required
                                            >
                                        </label>
                                        <label>
                                            <span>Deadline</span>
                                            <input
                                                type="date"
                                                name="target_deadline"
                                                value="{{ $isOldAssignmentForm ? old('target_deadline', $localNow->toDateString()) : $localNow->toDateString() }}"
                                                min="{{ $localNow->toDateString() }}"
                                                required
                                            >
                                        </label>
                                        <button type="submit" class="btn primary">Simpan Borongan</button>
                                    </form>
                                </details>
                            @endif
                            @if($workType === 'Borongan')
                                @foreach($employee->pieceworkAssignments->filter(fn ($assignment) => $assignment->target_deadline->lt($localNow->toDateString())) as $overdueAssignment)
                                    <span class="attendance-late">
                                        Perlu tindak lanjut: {{ $overdueAssignment->product_name }} (deadline {{ $overdueAssignment->target_deadline->format('M d Y') }})
                                    </span>
                                @endforeach
                            @endif
                            @if($workType === 'Borongan' && $employee->pieceworkAssignments->isNotEmpty())
                                <section class="piecework-active-assignment-actions" aria-label="Tugas produksi aktif">
                                    <details class="piecework-assignment-list">
                                        <summary aria-label="Lihat detail tugas aktif">
                                            <x-layout.icon name="chevron-down" class="piecework-dropdown-icon" />
                                            <span>List {{ $employee->business_unit === \App\Models\User::UNIT_BALI ? 'Borongan' : 'Finishing' }} ({{ $employee->pieceworkAssignments->count() }})</span>
                                        </summary>
                                        @foreach($employee->pieceworkAssignments as $assignment)
                                            @php($alreadyProduced = (int) $assignment->produced_quantity)
                                            @php($completedQuantity = (int) $assignment->completed_quantity)
                                            @php($cancelledQuantity = (int) $assignment->cancelled_quantity)
                                            @php($remainingQuantity = max($assignment->target_quantity - $alreadyProduced - $completedQuantity - $cancelledQuantity, 0))
                                            @php($assignmentContext = $assignment->employee->employee_type === 'Tukang'
                                                ? 'produksi'
                                                : ($assignment->employee->business_unit === \App\Models\User::UNIT_FACTORY ? 'finishing' : 'borongan'))
                                            @php($remainingDays = (int) $localNow->copy()->startOfDay()->diff($assignment->target_deadline)->format('%r%a'))
                                            <details class="piecework-assignment-details">
                                                <summary class="piecework-assignment-summary">
                                                    <strong>{{ $assignment->product_name }}</strong>
                                                    <span class="piecework-assignment-status is-open">
                                                        {{ $alreadyProduced + $completedQuantity > 0 ? 'Berjalan' : 'Baru' }}
                                                    </span>
                                                    · {{ $alreadyProduced + $completedQuantity }}/{{ $assignment->target_quantity }}
                                                    · Deadline {{ $assignment->target_deadline->format('M d Y') }}
                                                    @if($remainingDays > 0)
                                                        · Sisa {{ $remainingDays }} hari
                                                    @elseif($remainingDays === 0)
                                                        · Sisa 0 hari
                                                    @else
                                                        · Terlambat · perlu tindak lanjut ({{ abs($remainingDays) }} hari)
                                                    @endif
                                                </summary>
                                                <div class="piecework-assignment-detail">
                                                    <p>Nama: {{ $assignment->product_name }}</p>
                                                    @if($assignment->orderItem?->order)
                                                        <p>SPK #{{ $assignment->orderItem->order->order_id }}</p>
                                                    @endif
                                                    <p>Jumlah selesai: {{ $alreadyProduced + $completedQuantity }} / {{ $assignment->target_quantity }} target · {{ $remainingQuantity }} tersisa</p>
                                                    <p>Harga: Rp {{ number_format((float) ($assignment->unit_price ?? 0), 0, ',', '.') }} / barang</p>
                                                    <p>Deadline: {{ $assignment->target_deadline->format('M d Y') }}</p>
                                                    @if($remainingQuantity > 0)
                                                        <div class="piecework-assignment-buttons">
                                                            <button type="button" class="btn" data-piecework-action="cancel" data-piecework-context="{{ $assignmentContext }}" data-piecework-url="{{ route('admin.piecework-assignments.cancel-quantity', $assignment) }}" data-piecework-product="{{ $assignment->product_name }}" data-piecework-remaining="{{ $remainingQuantity }}">Batalkan tugas</button>
                                                            <button type="button" class="btn primary" data-piecework-action="complete" data-piecework-context="{{ $assignmentContext }}" data-piecework-url="{{ route('admin.piecework-assignments.complete', $assignment) }}" data-piecework-product="{{ $assignment->product_name }}" data-piecework-remaining="{{ $remainingQuantity }}">Selesaikan tugas</button>
                                                        </div>
                                                    @endif
                                                </div>
                                            </details>
                                        @endforeach
                                    </details>
                                </section>
                            @endif
                        </td>
                        @if($canSelectUnit)
                            <td>{{ $businessUnits[$employee->business_unit] ?? $employee->business_unit }}</td>
                        @endif
                        @foreach(['morning' => ['1', $morningAttendance], 'afternoon' => ['2', $afternoonAttendance]] as $session => [$label, $attendance])
                            @if(
                                $workType === 'Borongan'
                                && $employee->business_unit === \App\Models\User::UNIT_BALI
                                && ! $canRecordBaliBoronganAttendance
                            )
                                @if($session === 'morning')
                                    <td colspan="2">
                                        <span class="muted">Produksi dicatat melalui tombol pada kolom karyawan.</span>
                                    </td>
                                @endif
                            @else
                        <td class="attendance-session-{{ $session }}" data-attendance-cell data-employee-id="{{ $employee->id }}" data-session="{{ $session }}">
                                @if($attendance)
                                    @include('admin.attendance.partials.session-status', ['attendance' => $attendance])
                                    @if($workType === 'Harian' && $attendance->attendance_status === 'Hadir' && $attendance->corrected_at === null)
                                        <form action="{{ route('admin.employees.attendance.cancel', [$employee, $attendance]) }}" method="POST">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-secondary">Batalkan hadir</button>
                                        </form>
                                    @endif
                                @else
                                    @php($attendanceWindow = $attendanceSchedule->employeeWindow($session))
                                    @php([$openHour, $openMinute] = array_map('intval', explode(':', $attendanceWindow['start'])))
                                    @php([$cutoffHour, $cutoffMinute] = array_map('intval', explode(':', $attendanceWindow['end'])))
                                    @php($cutoff = $localNow->copy()->setTime($cutoffHour, $cutoffMinute))
                                    @php($opensAt = $localNow->copy()->setTime($openHour, $openMinute))
                                    @if($localNow->lt($opensAt))
                                        <small class="muted">Sesi {{ $session === 'morning' ? 'pertama' : 'kedua' }} dibuka pukul {{ $attendanceWindow['start'] }} {{ $timezoneLabel }}</small>
                                    @elseif($localNow->greaterThanOrEqualTo($cutoff))
                                        <span class="muted">Waktu sesi sudah ditutup</span>
                                    @else
                                        <div class="attendance-actions">
                                            <form
                                                action="{{ route('admin.employees.attendance', [$employee, $session]) }}"
                                                method="POST"
                                                class="{{ $entryWorkType === 'Borongan' ? 'piecework-attendance-form' : '' }}"
                                                data-attendance-form
                                                data-employee-id="{{ $employee->id }}"
                                                data-attendance-session="{{ $session }}"
                                                data-attendance-opens="{{ $opensAt->format('Y-m-d\TH:i:sP') }}"
                                                data-attendance-cutoff="{{ $cutoff->format('Y-m-d\TH:i:sP') }}"
                                            >
                                                @csrf
                                                <input type="hidden" name="work_type" value="{{ $entryWorkType }}">
                                                <input type="hidden" name="attendance_status" value="Hadir">
                                                <button type="submit" data-attendance-submit aria-label="Hadir {{ $employee->full_name }} sesi {{ $label }}">Hadir</button>
                                            </form>
                                            @foreach(['Izin', 'Alpa'] as $absenceStatus)
                                                <form
                                                    action="{{ route('admin.employees.attendance', [$employee, $session]) }}"
                                                    method="POST"
                                                    data-attendance-form
                                                    data-employee-id="{{ $employee->id }}"
                                                    data-attendance-session="{{ $session }}"
                                                    data-attendance-opens="{{ $opensAt->format('Y-m-d\TH:i:sP') }}"
                                                    data-attendance-cutoff="{{ $cutoff->format('Y-m-d\TH:i:sP') }}"
                                                >
                                                    @csrf
                                                    <input type="hidden" name="work_type" value="{{ $entryWorkType }}">
                                                    <input type="hidden" name="attendance_status" value="{{ $absenceStatus }}">
                                                    <button type="submit" data-attendance-submit aria-label="{{ $absenceStatus }} {{ $employee->full_name }} sesi {{ $label }}">{{ $absenceStatus }}</button>
                                                </form>
                                            @endforeach
                                        </div>
                                    @endif
                                @endif
                            </td>
                            @endif
                        @endforeach
                        @if($workType === 'Harian')
                            <td>
                                @if($employee->supportsWorkType('Harian'))
                                    @php($isOldOvertimeForm = (string) old('overtime_form_employee') === (string) $employee->id)
                                    @php($todayOvertime = $employee->overtimeEntries->first())
                                    @php($overtimeDate = $isOldOvertimeForm ? old('overtime_date', $localNow->toDateString()) : ($todayOvertime?->overtime_date->toDateString() ?? $localNow->toDateString()))
                                    @php($overtimeHours = $isOldOvertimeForm ? old('overtime_hours') : $todayOvertime?->overtime_hours)
                                    @php($overtimeRate = $isOldOvertimeForm ? old('hourly_rate', $employee->overtime_hourly_rate) : ($todayOvertime?->hourly_rate ?? $employee->overtime_hourly_rate))
                                    <details class="employee-overtime-details" @if($isOldOvertimeForm) open @endif>
                                        <summary class="btn btn-secondary">+ Tambah lembur</summary>
                                        <form
                                            action="{{ route('admin.employees.overtime', $employee) }}"
                                            method="POST"
                                            class="employee-overtime-form"
                                        >
                                            @csrf
                                            <input type="hidden" name="overtime_form_employee" value="{{ $employee->id }}">
                                            <label>
                                                <span>Tanggal</span>
                                                <input type="date" name="overtime_date" value="{{ $overtimeDate }}" min="{{ $employee->started_at->toDateString() }}" max="{{ $localNow->toDateString() }}" required>
                                            </label>
                                            <label>
                                                <span>Jam</span>
                                                <input class="overtime-hours-input" type="number" name="overtime_hours" min="0" max="24" step="0.25" value="{{ $overtimeHours }}" required>
                                            </label>
                                            <label>
                                                <span>Tarif / jam (Rp)</span>
                                                <input type="number" name="hourly_rate" min="0" step="0.01" value="{{ $overtimeRate }}" required>
                                            </label>
                                            <button type="submit">Simpan</button>
                                        </form>
                                    </details>
                                @else
                                    <span class="muted">Jenis Harian diperlukan untuk lembur</span>
                                @endif
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $canSelectUnit ? ($workType === 'Harian' ? 5 : 4) : ($workType === 'Harian' ? 4 : 3) }}">
                            Belum ada karyawan aktif pada jenis kerja ini.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($workType === 'Harian')
        <p class="muted">Absensi sesi pertama dibuka pukul {{ str_replace(':', '.', $attendanceSchedule->employeeWindow('morning')['start']) }} dan ditutup pukul {{ str_replace(':', '.', $attendanceSchedule->employeeWindow('morning')['end']) }} {{ $timezoneLabel }}; sesi kedua dibuka pukul {{ str_replace(':', '.', $attendanceSchedule->employeeWindow('afternoon')['start']) }} dan ditutup pukul {{ str_replace(':', '.', $attendanceSchedule->employeeWindow('afternoon')['end']) }} {{ $timezoneLabel }}. Lembur dapat dicatat kapan saja, tanpa bergantung pada status kehadiran.</p>
    @elseif($workType === 'Borongan')
        @if($canRecordTukang)
            <p class="muted">PF Borongan menerima penugasan finishing untuk produk yang sudah diproduksi; hasilnya dicatat saat tugas diselesaikan.</p>
        @else
            <p class="muted">PB Borongan ditugaskan sebelum mulai dikerjakan; penyelesaian tugas mencatat jumlah hasil dan pembayaran.</p>
        @endif
    @else
        <p class="muted">Tukang mencatat absensi produksi. Jumlah produk yang selesai dibuat dicatat melalui tugas produksi SPK pada baris karyawan.</p>
    @endif
    {{ $employees->links() }}
    @endif

    <script>
        const nextLocalDay = new Date(@json($localNow->copy()->startOfDay()->addDay()->toIso8601String())).getTime();
        const midnightReload = window.setTimeout(() => window.location.reload(), Math.max(0, nextLocalDay - Date.now()));
        document.addEventListener('pilar:before-navigate', () => window.clearTimeout(midnightReload), { once: true });

        const attendanceTransitions = @json($attendanceTransitions)
            .map((timestamp) => Date.parse(timestamp))
            .filter((timestamp) => timestamp > Date.now());
        if (attendanceTransitions.length > 0) {
            const attendanceReload = window.setTimeout(
                () => window.location.reload(),
                Math.min(...attendanceTransitions) - Date.now(),
            );
            document.addEventListener('pilar:before-navigate', () => window.clearTimeout(attendanceReload), { once: true });
        }

        document.querySelectorAll('[data-attendance-cutoff]').forEach((form) => {
            const opensAt = Date.parse(form.dataset.attendanceOpens);
            const cutoff = Date.parse(form.dataset.attendanceCutoff);
            const updateAttendanceAvailability = () => {
                const isOpen = Date.now() >= opensAt && Date.now() < cutoff;
                form.querySelectorAll('[data-attendance-submit]').forEach((button) => {
                    button.disabled = !isOpen;
                });
            };

            updateAttendanceAvailability();
            if (Date.now() < opensAt) {
                window.setTimeout(updateAttendanceAvailability, opensAt - Date.now());
            }
            window.setTimeout(updateAttendanceAvailability, Math.max(0, cutoff - Date.now()));
        });

        document.querySelectorAll('[data-factory-piecework-attendance-form]').forEach((form) => {
            const product = form.querySelector('[data-factory-piecework-product-select]');
            const quantity = form.querySelector('[data-factory-piecework-quantity]');
            const deadline = form.querySelector('[data-factory-piecework-deadline]');
            const deadlineWarning = form.querySelector('[data-order-deadline-warning]');
            if (!(product instanceof HTMLSelectElement)
                || !(quantity instanceof HTMLInputElement)
                || !(deadline instanceof HTMLInputElement)
                || !(deadlineWarning instanceof HTMLElement)) {
                return;
            }

            const updateDeadlineWarning = () => {
                const orderDeadline = product.selectedOptions[0]?.dataset.deadline ?? '';
                deadlineWarning.hidden = orderDeadline === '' || deadline.value <= orderDeadline;
            };

            const updateTukangForm = () => {
                const selectedOption = product.selectedOptions[0];
                const available = Number.parseInt(selectedOption?.dataset.available ?? '0', 10) || 0;
                const deadlineValue = selectedOption?.dataset.deadline ?? '';
                form.action = selectedOption?.dataset.url ?? '';
                quantity.max = String(available);
                quantity.value = String(Math.min(Number.parseInt(quantity.value, 10) || 1, available));
                if (deadlineValue !== '') {
                    deadline.value = deadlineValue >= deadline.min ? deadlineValue : deadline.min;
                } else {
                    deadline.value = deadline.min;
                }
                updateDeadlineWarning();
            };

            const enforceQuantityLimit = () => {
                const available = Number.parseInt(quantity.max, 10) || 0;
                const entered = Number.parseInt(quantity.value, 10) || 0;
                if (available > 0 && entered > available) {
                    quantity.value = String(available);
                }
            };

            product.addEventListener('change', updateTukangForm);
            quantity.addEventListener('input', enforceQuantityLimit);
            deadline.addEventListener('input', updateDeadlineWarning);
            deadline.addEventListener('change', updateDeadlineWarning);
            updateTukangForm();
        });

        document.querySelectorAll('[data-finishing-assignment-form]').forEach((form) => {
            const product = form.querySelector('[data-finishing-product-select]');
            const type = form.querySelector('[data-finishing-type]');
            const quantity = form.querySelector('[data-finishing-quantity]');
            const submit = form.querySelector('[data-finishing-submit]');
            if (!(product instanceof HTMLSelectElement)
                || !(type instanceof HTMLInputElement)
                || !(quantity instanceof HTMLInputElement)
                || !(submit instanceof HTMLButtonElement)) {
                return;
            }

            const updateFinishingQuantityLimit = () => {
                const selectedOption = product.selectedOptions[0];
                const available = Number.parseInt(selectedOption?.dataset.available ?? '0', 10) || 0;
                type.value = selectedOption?.dataset.isRework ?? '0';
                quantity.max = String(available);
                quantity.disabled = available === 0;
                submit.disabled = available === 0;
                if (available > 0 && Number.parseInt(quantity.value, 10) > available) {
                    quantity.value = String(available);
                }
            };

            const enforceQuantityLimit = () => {
                const available = Number.parseInt(quantity.max, 10) || 0;
                const entered = Number.parseInt(quantity.value, 10) || 0;
                if (available > 0 && entered > available) {
                    quantity.value = String(available);
                }
            };

            product.addEventListener('change', updateFinishingQuantityLimit);
            quantity.addEventListener('input', enforceQuantityLimit);
            type.addEventListener('change', updateFinishingQuantityLimit);
            updateFinishingQuantityLimit();
        });

    </script>
    @include('admin.attendance.partials.piecework-action-dialog')
@endsection
