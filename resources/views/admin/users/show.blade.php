@extends('layouts.admin')

@section('title', 'Profil Admin')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Pengaturan / Akun Admin</p>
            <h1>{{ $admin->name }}</h1>
            <p>Profil akun admin, riwayat absensi Kanban, dan activity log.</p>
        </div>
        <div class="order-list-header-actions">
            <a class="btn" href="{{ route('admin.users.index') }}">Kembali</a>
            <a class="btn btn-primary" href="{{ route('admin.users.edit', $admin) }}">Edit Admin</a>
        </div>
    </div>

    <section class="card admin-user-detail">
        <p><strong>Nama:</strong> {{ $admin->name }}</p>
        <p><strong>Email:</strong> {{ $admin->email }}</p>
        <p><strong>Unit:</strong> {{ $admin->workspaceName() }}</p>
        <p><strong>Menu:</strong> {{ $accessibleMenus->implode(', ') ?: 'Tidak ada menu' }}</p>
        <p><strong>Status:</strong> {{ $admin->is_active ? 'Aktif' : 'Nonaktif' }}</p>
        <p><strong>Dibuat:</strong> {{ $admin->created_at->copy()->setTimezone(auth()->user()->timezone())->format('M d Y H:i') }} {{ auth()->user()->timezoneLabel() }}</p>
    </section>

    <nav class="actions">
        <a class="btn" href="#attendance-history">Absensi Kanban</a>
        <a class="btn" href="#activity-history">Activity Log</a>
    </nav>

    @include('admin.profile.partials.attendance-history', [
        'profileUser' => $profileUser,
        'attendances' => $attendances,
    ])

    @include('admin.profile.partials.activity-history', [
        'profileUser' => $profileUser,
        'activityLogs' => $activityLogs,
    ])
@endsection
