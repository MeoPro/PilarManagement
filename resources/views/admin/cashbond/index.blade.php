@extends('layouts.admin')

@section('title', 'Cashbond')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Finance</p>
            <h1>Cashbond Karyawan</h1>
            <p>Catat pinjaman karyawan. Batas total pinjaman adalah dua kali gaji yang sudah terkumpul sampai tanggal Cashbond.</p>
        </div>
    </div>

    <nav class="employee-filter-tabs" aria-label="Filter Cashbond">
        <a
            class="employee-filter-tab {{ $cashbondView === 'debt' ? 'is-active' : '' }}"
            href="{{ route('admin.cashbond.index', ['view' => 'debt', 'business_unit' => $unitFilter]) }}"
            @if($cashbondView === 'debt') aria-current="page" @endif
        >Piutang</a>
        <a
            class="employee-filter-tab {{ $cashbondView === 'history' ? 'is-active' : '' }}"
            href="{{ route('admin.cashbond.index', ['view' => 'history', 'business_unit' => $unitFilter]) }}"
            @if($cashbondView === 'history') aria-current="page" @endif
        >Riwayat</a>
    </nav>

    @if(session('success'))
        <p class="message" role="status">{{ session('success') }}</p>
    @endif
    @if($errors->any())
        <ul class="error" role="alert">
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    @if($cashbondView === 'debt')
        <div class="card employee-form-card">
            <h2>Catat Cashbond</h2>
            <form action="{{ route('admin.cashbond.store') }}" method="POST" class="cashbond-create-form">
                @csrf
                @if($canSelectUnit)
                    <div class="cashbond-form-field cashbond-form-unit-field">
                        <label for="cashbond-unit">Unit</label>
                        <select id="cashbond-unit" name="business_unit">
                            <option value="">Semua Unit</option>
                            @foreach($businessUnits as $unit => $label)
                                <option value="{{ $unit }}" @selected(old('business_unit', $unitFilter) === $unit)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif

                <div class="cashbond-form-field">
                    <label for="cashbond-employee">Karyawan</label>
                    <select id="cashbond-employee" name="employee_id" required>
                        <option value="">Pilih karyawan</option>
                        @foreach($employees as $employee)
                            <option value="{{ $employee->id }}" @selected((string) old('employee_id') === (string) $employee->id)>
                            {{ $employee->full_name }} — hutang saat ini Rp {{ number_format((float) $employee->cashbond, 0, ',', '.') }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="cashbond-form-field">
                    <label for="cashbond-amount">Jumlah pinjaman</label>
                    <input id="cashbond-amount" type="text" name="amount" inputmode="decimal" data-money-input value="{{ old('amount') }}" placeholder="Contoh: 500.000" autocomplete="off" required>
                </div>

                <div class="cashbond-form-field">
                    <label for="cashbond-date">Tanggal</label>
                    <input id="cashbond-date" type="date" name="advance_date" value="{{ old('advance_date', $localToday->toDateString()) }}" max="{{ $localToday->toDateString() }}" required>
                </div>

                <button class="btn primary" type="submit">Simpan Cashbond</button>
            </form>
        </div>

        <section class="page-section">
            <div class="section-heading">
                <div>
                    <h2>Karyawan dengan Piutang</h2>
                    <p class="muted">Daftar karyawan yang masih memiliki saldo Cashbond.</p>
                </div>
            </div>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Karyawan</th>
                            @if($canSelectUnit)
                                <th>Unit</th>
                            @endif
                            <th>Piutang tersisa</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($debtors as $debtor)
                            <tr>
                                <td>{{ $debtor->full_name }}</td>
                                @if($canSelectUnit)
                                    <td>{{ $businessUnits[$debtor->business_unit] ?? $debtor->business_unit }}</td>
                                @endif
                                <td><strong>Rp {{ number_format((float) $debtor->cashbond, 0, ',', '.') }}</strong></td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="{{ $canSelectUnit ? 3 : 2 }}">Tidak ada karyawan yang memiliki piutang.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $debtors->links() }}
        </section>
    @else
        <section class="page-section">
            <div class="section-heading">
                <div>
                    <h2>Riwayat Cashbond</h2>
                    <p class="muted">Saldo hutang berkurang otomatis dari pembayaran gaji.</p>
                </div>
            </div>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Karyawan</th>
                            <th>Gaji terkumpul saat pinjaman</th>
                            <th>Jumlah pinjaman</th>
                            <th>Sisa hutang setelah transaksi</th>
                            <th>Dicatat oleh</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($advances as $advance)
                            <tr>
                                <td>{{ $advance->advance_date->format('M d Y') }}</td>
                                <td>{{ $advance->employee->full_name }}</td>
                                <td>Rp {{ number_format((float) $advance->salary_earned, 0, ',', '.') }}</td>
                                <td>Rp {{ number_format((float) $advance->amount, 0, ',', '.') }}</td>
                                <td>Rp {{ number_format((float) $advance->balance_after, 0, ',', '.') }}</td>
                                <td>{{ $advance->recordedBy?->name ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6">Belum ada transaksi Cashbond.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $advances->links() }}
        </section>
    @endif
@endsection
