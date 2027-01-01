@extends('layouts.admin')

@section('title', 'Performa')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Operasional</p>
            <h1>Performa</h1>
            <p>Laporan performa unit usaha terpisah dari performa karyawan. Pilih unit aktif untuk melihat laporan PB atau PF.</p>
        </div>
        <div class="order-list-header-actions">
            @if(auth()->user()->canAccessMenu('attendance'))
                <a class="btn" href="{{ route('admin.attendance.index') }}">Catat Absensi</a>
            @endif
        </div>
    </div>

    @if($errors->any())
        <p class="error" role="alert">{{ $errors->first() }}</p>
    @endif

    <form action="{{ route('admin.performance.index') }}" method="GET" class="search-form performance-filter-form">
        <label>
            <span>Bulan</span>
            <input type="month" name="month" value="{{ $month }}" max="{{ now(auth()->user()->timezone())->format('Y-m') }}" onchange="this.form.submit()">
        </label>
        @if($canSelectUnit)
            <label>
                <span>Unit</span>
                <select name="business_unit" onchange="this.form.submit()">
                    <option value="">Semua Unit</option>
                    @foreach($businessUnits as $unit => $label)
                        <option value="{{ $unit }}" @selected($unitFilter === $unit)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        @endif
        <label>
            <span>Jenis Karyawan</span>
            <select name="employee_type" data-filter-tabs onchange="this.form.submit()">
                <option value="">Semua Jenis</option>
                @foreach($employeeTypes as $type)
                    <option value="{{ $type }}" @selected($employeeTypeFilter === $type)>{{ $type }}</option>
                @endforeach
            </select>
        </label>
        <button type="submit" class="btn">Tampilkan</button>
    </form>

    @if(session('success'))
        <p class="message" role="status">{{ session('success') }}</p>
    @endif

    @if($unitFilter !== \App\Models\User::UNIT_BALI)
    @if($unitFilter === '' || $unitFilter === \App\Models\User::UNIT_FACTORY)
        <section class="card performance-capacity-setting">
        <h2>Kapasitas Produksi Subcon</h2>
        <p class="muted">Batas bulanan Subcon dihitung dari jumlah karyawan × kapasitas per karyawan. Contoh: 10 karyawan × Rp7,000,000 = Rp70,000,000.</p>
        <form action="{{ route('admin.performance.capacity.update') }}" method="POST" class="search-form performance-capacity-form">
            @csrf
            @method('PUT')
            <label for="monthly-capacity-per-employee">
                <span>Kapasitas per karyawan per bulan (Rp)</span>
                <input
                    id="monthly-capacity-per-employee"
                    type="text"
                    name="monthly_capacity_per_employee"
                    inputmode="numeric"
                    data-money-input
                    data-money-integer
                    autocomplete="off"
                    value="{{ old('monthly_capacity_per_employee', number_format((int) $factoryPerformanceSetting->monthly_capacity_per_employee, 0, '.', ',')) }}"
                    required
                >
            </label>
            <button type="submit" class="btn primary">Simpan kapasitas</button>
        </form>
        </section>
    @endif
    @endif

    <section class="performance-unit-reports" aria-label="Performa Unit Usaha">
        <div class="section-heading">
            <div>
                <h2>Performa Unit Usaha</h2>
                <p class="muted">Laporan jumlah barang dikirim PF dan unit yang benar-benar dikirim ke tamu oleh PB.</p>
            </div>
        </div>
    @if($unitFilter === '' || $unitFilter === \App\Models\User::UNIT_FACTORY)
        <section class="card" aria-label="Performa pengiriman Pilar Factory">
            <div class="section-heading">
                <div>
                    <h3>Pengiriman PF ke PB</h3>
                    <p class="muted">Jumlah unit yang benar-benar dikirim pada {{ $monthStart->translatedFormat('F Y') }} dan tahun {{ $monthStart->format('Y') }}.</p>
                </div>
            </div>
            <div class="performance-summary-grid">
                <article class="performance-summary-card">
                    <span>Total unit terkirim PF bulan ini</span>
                    <strong>{{ number_format($factoryShipmentTotal, 0, ',', '.') }} unit</strong>
                    <small>{{ $monthStart->translatedFormat('F Y') }}</small>
                </article>
                @forelse($factoryShipmentMonth as $shipment)
                    <article class="performance-summary-card">
                        <span>{{ $shipment->category_name }}</span>
                        <strong>{{ number_format((int) $shipment->total_quantity, 0, ',', '.') }} unit</strong>
                        <small>Bulan {{ $monthStart->translatedFormat('F') }}</small>
                    </article>
                @empty
                    <p class="muted">Belum ada pengiriman PF pada periode ini.</p>
                @endforelse
            </div>
            <div class="table-wrapper">
                <table>
                    <thead><tr><th>Tanggal</th><th>Kategori</th><th>Jumlah dikirim</th></tr></thead>
                    <tbody>
                        @forelse($factoryShipmentDaily as $shipment)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($shipment->shipment_date)->translatedFormat('d M Y') }}</td>
                                <td>{{ $shipment->category_name }}</td>
                                <td>{{ number_format((int) $shipment->total_quantity, 0, ',', '.') }} unit</td>
                            </tr>
                        @empty
                            <tr><td colspan="3">Belum ada rincian pengiriman harian.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <h3>Akumulasi tahunan</h3>
            <ul>
                @forelse($factoryShipmentYear as $shipment)
                    <li><strong>{{ $shipment->category_name }}:</strong> {{ number_format((int) $shipment->total_quantity, 0, ',', '.') }} unit</li>
                @empty
                    <li class="muted">Belum ada pengiriman pada tahun ini.</li>
                @endforelse
            </ul>
        </section>
    @endif

    @if($unitFilter === '' || $unitFilter === \App\Models\User::UNIT_BALI)
        <section class="card" aria-label="Performa penjualan Pilar Bali">
            <div class="section-heading">
                <div>
                    <h3>Penjualan PB ke Tamu</h3>
                    <p class="muted">Jumlah unit yang benar-benar dikirim ke tamu pada {{ $monthStart->translatedFormat('F Y') }} dan tahun {{ $monthStart->format('Y') }}.</p>
                </div>
            </div>
            <div class="performance-summary-grid">
                <article class="performance-summary-card">
                    <span>Total unit terjual PB bulan ini</span>
                    <strong>{{ number_format($baliSalesTotal, 0, ',', '.') }} unit</strong>
                    <small>{{ $monthStart->translatedFormat('F Y') }}</small>
                </article>
                @forelse($baliSalesMonth as $sale)
                    <article class="performance-summary-card">
                        <span>{{ $sale->category_name }}</span>
                        <strong>{{ number_format((int) $sale->total_quantity, 0, ',', '.') }} unit</strong>
                        <small>Bulan {{ $monthStart->translatedFormat('F') }}</small>
                    </article>
                @empty
                    <p class="muted">Belum ada penjualan PB pada periode ini.</p>
                @endforelse
            </div>
            <div class="table-wrapper">
                <table>
                    <thead><tr><th>Tanggal</th><th>Kategori</th><th>Jumlah terjual</th></tr></thead>
                    <tbody>
                        @forelse($baliSalesDaily as $sale)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($sale->sales_date)->translatedFormat('d M Y') }}</td>
                                <td>{{ $sale->category_name }}</td>
                                <td>{{ number_format((int) $sale->total_quantity, 0, ',', '.') }} unit</td>
                            </tr>
                        @empty
                            <tr><td colspan="3">Belum ada rincian penjualan harian.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <h3>Akumulasi tahunan</h3>
            <ul>
                @forelse($baliSalesYear as $sale)
                    <li><strong>{{ $sale->category_name }}:</strong> {{ number_format((int) $sale->total_quantity, 0, ',', '.') }} unit</li>
                @empty
                    <li class="muted">Belum ada penjualan pada tahun ini.</li>
                @endforelse
            </ul>
        </section>
    @endif
    </section>

    @if(auth()->user()->isOwner())
        <section class="performance-summary-grid performance-owner-summary" aria-label="Ringkasan omset Pilar Bali dan Pilar Factory">
            <article class="performance-summary-card">
                <span>Omset pelanggan PB</span>
                <strong>Rp {{ number_format($ownerRevenueSummary['bali_customer_revenue'], 0, ',', '.') }}</strong>
                <small>{{ $monthStart->format('M Y') }}</small>
            </article>
            <article class="performance-summary-card">
                <span>Omset PF ke PB</span>
                <strong>Rp {{ number_format($ownerRevenueSummary['factory_revenue_to_bali'], 0, ',', '.') }}</strong>
                <small>Produk yang diterima PB</small>
            </article>
            <article class="performance-summary-card">
                <span>Selisih omset PB − PF</span>
                <strong>Rp {{ number_format($ownerRevenueSummary['difference'], 0, ',', '.') }}</strong>
                <small>Belum dikurangi biaya operasional</small>
            </article>
        </section>

        <section class="performance-admin-section">
            <div class="section-heading">
                <div>
                    <h2>Ringkasan Aktivitas Admin · {{ $monthStart->format('M Y') }}</h2>
                    <p class="muted">Pilih profil admin untuk melihat bukti foto dan kehadiran per hari.</p>
                </div>
            </div>
            <div class="performance-admin-grid">
                @forelse($adminActivity['admins'] as $admin)
                    <a
                        class="performance-admin-card {{ (string) $selectedAdminId === (string) $admin->id ? 'is-selected' : '' }}"
                        href="{{ route('admin.performance.index', ['month' => $month, 'admin_id' => $admin->id]) }}"
                        @if((string) $selectedAdminId === (string) $admin->id) aria-current="page" @endif
                    >
                        <div class="performance-admin-card-heading">
                            <strong>{{ $admin->name }}</strong>
                            <span>{{ $admin->business_unit === 'factory' ? 'Pilar Factory' : 'Pilar Bali' }}</span>
                        </div>
                        <div class="performance-admin-card-metrics">
                            <span>{{ number_format($admin->monthly_attendance_percentage, 1, ',', '.') }}% hadir</span>
                            <span>Foto {{ $admin->monthly_photo_count }}/{{ $admin->monthly_photo_target }}</span>
                        </div>
                    </a>
                @empty
                    <p class="muted">Belum ada admin aktif pada periode ini.</p>
                @endforelse
            </div>
        </section>

        @if($selectedAdminId !== null)
            @php($selectedAdmin = $adminActivity['admins']->firstWhere('id', $selectedAdminId))
            <section class="card performance-admin-detail">
                <h3>Aktivitas harian admin: {{ $selectedAdmin?->name }}</h3>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Tanggal</th>
                                <th>Sesi pagi</th>
                                <th>Sesi siang</th>
                                <th>Kehadiran</th>
                                <th>Foto terkirim</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($adminActivity['dailyActivities'] as $activity)
                                @php($dayCredit = $activity['attendance_credit'])
                                <tr>
                                    <td>{{ \Illuminate\Support\Carbon::parse($activity['attendance_date'])->format('M d Y') }}</td>
                                    @foreach(['morning' => ['Pagi', 'morning_photo_one_path', 'morning_photo_two_path'], 'afternoon' => ['Siang', 'afternoon_photo_one_path', 'afternoon_photo_two_path']] as $session => [$label, $photoOneKey, $photoTwoKey])
                                        @php($sessionComplete = $activity[$session === 'morning' ? 'morning_complete' : 'afternoon_complete'])
                                        <td>
                                            <span class="kanban-session-status {{ $sessionComplete ? 'is-complete' : 'is-incomplete' }}">
                                                {{ $sessionComplete ? 'Lengkap · 2/2' : 'Belum lengkap' }}
                                            </span>
                                            @foreach([$activity[$photoOneKey], $activity[$photoTwoKey]] as $photoIndex => $photoPath)
                                                @if($photoPath && $activity['attendance_id'])
                                                    <a href="{{ route('kanban.attendance.session-photos.show', [$activity['attendance_id'], $session, $photoIndex + 1]) }}" target="_blank" rel="noopener">Foto {{ $photoIndex + 1 }}</a>
                                                @endif
                                            @endforeach
                                        </td>
                                    @endforeach
                                    <td>
                                        <span class="kanban-day-credit {{ $dayCredit >= 1 ? 'is-full' : ($dayCredit > 0 ? 'is-half' : 'is-empty') }}">
                                            {{ number_format($dayCredit, 1, ',', '.') }} hari
                                        </span>
                                    </td>
                                    <td>{{ $activity['uploaded_photo_count'] }}/4</td>
                                </tr>
                            @empty
                                <tr><td colspan="5">Tidak ada aktivitas pada hari kerja di periode ini.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    @endif

    <section class="performance-dashboard" aria-label="Performa Karyawan">
        <div class="section-heading">
            <div>
                <h2>Performa Karyawan</h2>
                <p class="muted">
                    Rata-rata untuk {{ $employeeTypeFilter !== '' ? $employeeTypeFilter : 'semua jenis karyawan' }}
                    · {{ $businessUnits[$unitFilter] ?? 'Semua unit' }}
                </p>
            </div>
        </div>
        <div class="performance-summary-grid">
            @if($unitFilter === \App\Models\User::UNIT_BALI && $employeeTypeFilter === 'Borongan')
                <article class="performance-summary-card">
                    <span>Rata-rata produk selesai</span>
                    <div>
                        <strong>{{ number_format($dashboardSummary['month']['piecework_completion_percentage'], 1, ',', '.') }}%</strong>
                        <small>{{ \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $month.'-01')->translatedFormat('F') }}</small>
                    </div>
                </article>
                <article class="performance-summary-card">
                    <span>Rata-rata ketepatan waktu</span>
                    <div>
                        <strong>{{ $dashboardSummary['month']['piecework_on_time_percentage'] !== null ? number_format($dashboardSummary['month']['piecework_on_time_percentage'], 1, ',', '.') : '—' }}{{ $dashboardSummary['month']['piecework_on_time_percentage'] !== null ? '%' : '' }}</strong>
                        <small>{{ \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $month.'-01')->translatedFormat('F') }}</small>
                    </div>
                </article>
            @else
                <article class="performance-summary-card">
                    <span>Rata-rata kehadiran</span>
                    <div>
                        <strong>{{ number_format($dashboardSummary['month']['attendance_percentage'], 1, ',', '.') }}%</strong>
                        <small>{{ \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $month.'-01')->translatedFormat('F') }}</small>
                    </div>
                </article>
            @endif
        </div>
    <div class="table-wrapper">
        <table class="performance-table">
            <thead>
                <tr>
                    <th>Karyawan</th>
                    <th>Performa Bulan Ini</th>
                    <th>Izin</th>
                    <th>Alpa</th>
                    <th>Detail Performa</th>
                    @if(auth()->user()->canAccessMenu('attendance'))
                        <th>Koreksi</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($employees as $employee)
                    @php($monthSummary = $summaries[$employee->id]['month'])
                    @php($yearSummary = $summaries[$employee->id]['year'])
                    @php($pieceworkSummary = $summaries[$employee->id]['piecework'])
                    @php($monthPieceworkPerformance = $summaries[$employee->id]['piecework_performance']['month'])
                    @php($yearPieceworkPerformance = $summaries[$employee->id]['piecework_performance']['year'])
                    @php($isFactoryPiecework = $employee->business_unit === \App\Models\User::UNIT_FACTORY && in_array($employee->employee_type, ['Tukang', 'Borongan'], true))
                    @php($isBaliPiecework = $employee->business_unit === \App\Models\User::UNIT_BALI && $employeeTypeFilter === 'Borongan')
                    @php($canRecordBaliBoronganAttendance = $employee->canRecordBaliBoronganAttendance())
                    @php($pieceworkPercentage = $pieceworkSummary['target_quantity'] > 0 ? min($pieceworkSummary['produced_quantity'], $pieceworkSummary['target_quantity']) / $pieceworkSummary['target_quantity'] * 100 : 0)
                    <tr>
                        <td>
                            <strong>{{ $employee->full_name }}</strong>
                            <small>{{ $businessUnits[$employee->business_unit] ?? $employee->business_unit }} · {{ $employee->employee_type }}</small>
                        </td>
                        <td>
                            @if($isFactoryPiecework)
                                <strong>Hasil borongan: Rp {{ number_format($monthSummary['piecework_wage'], 0, '.', ',') }}</strong>
                                <small>{{ number_format($monthSummary['attendance_percentage'], 1, ',', '.') }}% hadir · {{ $monthSummary['present'] }} sesi</small>
                                <small>{{ number_format($pieceworkPercentage, 1, ',', '.') }}% target jumlah · {{ $pieceworkSummary['produced_quantity'] }} / {{ $pieceworkSummary['target_quantity'] }} unit</small>
                            @elseif($isBaliPiecework)
                                <strong>{{ number_format($monthPieceworkPerformance['completion_percentage'], 1, ',', '.') }}% produk selesai</strong>
                                <small>{{ $monthPieceworkPerformance['produced_quantity'] }} / {{ $monthPieceworkPerformance['target_quantity'] }} produk</small>
                                <strong>
                                    @if($monthPieceworkPerformance['on_time_percentage'] !== null)
                                        {{ number_format($monthPieceworkPerformance['on_time_percentage'], 1, ',', '.') }}% tepat waktu
                                    @else
                                        Belum ada tugas jatuh tempo
                                    @endif
                                </strong>
                                <small>{{ $monthPieceworkPerformance['on_time_assignments'] }} / {{ $monthPieceworkPerformance['due_assignments'] }} tugas tepat waktu</small>
                            @else
                                <strong>{{ number_format($monthSummary['attendance_percentage'], 1, ',', '.') }}% hadir</strong>
                                <small>{{ $monthSummary['present'] }} sesi hadir · {{ number_format($monthSummary['absence_percentage'], 1, ',', '.') }}% tidak hadir</small>
                            @endif
                        </td>
                        <td>
                            @if($isBaliPiecework && ! $canRecordBaliBoronganAttendance)
                                —
                            @else
                                <strong>{{ $monthSummary['izin'] }}</strong>
                            @endif
                        </td>
                        <td>
                            @if($isBaliPiecework && ! $canRecordBaliBoronganAttendance)
                                —
                            @else
                                <strong>{{ $monthSummary['alpa'] }}</strong>
                            @endif
                        </td>
                        <td>
                            <details class="performance-employee-detail">
                                <summary class="btn btn-secondary">Detail performa</summary>
                                <div class="performance-employee-detail-content">
                                    <section class="performance-employee-detail-section">
                                        <h4>Performa Tahun {{ \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $month.'-01')->year }}</h4>
                                        @if($isFactoryPiecework)
                                            <strong>Hasil borongan: Rp {{ number_format($yearSummary['piecework_wage'], 0, '.', ',') }}</strong>
                                            <small>{{ number_format($yearSummary['attendance_percentage'], 1, ',', '.') }}% hadir · {{ $yearSummary['present'] }} sesi</small>
                                        @elseif($isBaliPiecework)
                                            <strong>{{ number_format($yearPieceworkPerformance['completion_percentage'], 1, ',', '.') }}% produk selesai</strong>
                                            <small>{{ $yearPieceworkPerformance['produced_quantity'] }} / {{ $yearPieceworkPerformance['target_quantity'] }} produk</small>
                                            <strong>
                                                @if($yearPieceworkPerformance['on_time_percentage'] !== null)
                                                    {{ number_format($yearPieceworkPerformance['on_time_percentage'], 1, ',', '.') }}% tepat waktu
                                                @else
                                                    Belum ada tugas jatuh tempo
                                                @endif
                                            </strong>
                                            <small>{{ $yearPieceworkPerformance['on_time_assignments'] }} / {{ $yearPieceworkPerformance['due_assignments'] }} tugas tepat waktu</small>
                                        @else
                                            <strong>{{ number_format($yearSummary['attendance_percentage'], 1, ',', '.') }}% hadir</strong>
                                            <small>{{ $yearSummary['present'] }} sesi hadir</small>
                                        @endif
                                    </section>
                                    @if(! $isBaliPiecework || $canRecordBaliBoronganAttendance)
                                        <section class="performance-employee-detail-section">
                                            <h4>Rincian Alpa dan Izin</h4>
                                            <p>{{ $monthStart->translatedFormat('F Y') }}: Izin {{ $monthSummary['izin'] }} · Alpa {{ $monthSummary['alpa'] }}</p>
                                            <p>
                                                Porsi {{ $monthStart->translatedFormat('F') }}:
                                                Alpa {{ number_format($monthSummary['alpa_share'], 1, ',', '.') }}%
                                                · Izin {{ number_format($monthSummary['izin_share'], 1, ',', '.') }}%
                                            </p>
                                            <p>Tahun {{ \Illuminate\Support\Carbon::createFromFormat('Y-m-d', $month.'-01')->year }}: Izin {{ $yearSummary['izin'] }} · Alpa {{ $yearSummary['alpa'] }}</p>
                                            <p>
                                                Porsi tahun ini:
                                                Alpa {{ number_format($yearSummary['alpa_share'], 1, ',', '.') }}%
                                                · Izin {{ number_format($yearSummary['izin_share'], 1, ',', '.') }}%
                                            </p>
                                        </section>
                                    @endif
                                </div>
                            </details>
                        </td>
                        @if(auth()->user()->canAccessMenu('attendance'))
                            <td>
                                <a class="btn" href="{{ route('admin.employees.attendance-history', $employee) }}">Riwayat &amp; koreksi</a>
                            </td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ auth()->user()->canAccessMenu('attendance') ? 6 : 5 }}">Tidak ada karyawan pada periode dan filter ini.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <p class="muted performance-legend">
        Sesi tanpa status absensi dihitung sebagai Alpa. Hari Minggu tidak dihitung.
        Performa tahunan dan porsi Alpa/Izin tersedia di detail tiap karyawan; Borongan Pilar Bali menampilkan progres produk dan ketepatan waktu.
    </p>

    {{ $employees->links() }}
    </section>
@endsection
