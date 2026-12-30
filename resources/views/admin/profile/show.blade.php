@extends('layouts.admin')

@section('title', 'Profil Saya')

@section('content')
    <div class="page-heading">
        <div>
            <p class="page-eyebrow">Akun Admin</p>
            <h1>Profil Saya</h1>
            <p>{{ $user->name }} · {{ $user->email }} · {{ $user->isOwner() ? $user->activeBusinessUnitLabel() : $user->businessUnitLabel() }}</p>
        </div>
    </div>

    <nav class="actions">
        <a class="btn" href="#attendance-history">Absensi Kanban</a>
        <a class="btn" href="#activity-history">Activity Log Saya</a>
    </nav>

    @include('admin.profile.partials.attendance-history', [
        'profileUser' => $user,
        'attendances' => $attendances,
    ])

    @include('admin.profile.partials.activity-history', [
        'profileUser' => $user,
        'activityLogs' => $activityLogs,
    ])
@endsection
