<?php

use App\Models\ActivityLog;
use App\Models\AdminAttendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('profil admin hanya menampilkan absensi dan activity log milik akun aktif', function () {
    $admin = User::factory()->admin()->create();
    $otherAdmin = User::factory()->factoryAdmin()->create();

    $attendance = AdminAttendance::create([
        'user_id' => $admin->id,
        'attendance_date' => '2026-11-15',
        'attendance_session' => 'morning',
        'checked_out_at' => '2026-11-15 17:00:00',
        'morning_photo_one_path' => 'admin-attendance/morning-one.jpg',
    ]);
    AdminAttendance::create([
        'user_id' => $otherAdmin->id,
        'attendance_date' => '2026-11-14',
        'attendance_session' => 'afternoon',
    ]);

    ActivityLog::create([
        'user_id' => $admin->id,
        'actor_name' => $admin->name,
        'business_unit' => 'bali',
        'action' => 'Absensi dicatat',
        'method' => 'POST',
        'description' => 'Aktivitas milik saya',
        'occurred_at' => '2026-11-15 08:00:00',
    ]);
    ActivityLog::create([
        'user_id' => $otherAdmin->id,
        'actor_name' => $otherAdmin->name,
        'business_unit' => 'factory',
        'action' => 'Data tamu diperbarui',
        'method' => 'PUT',
        'description' => 'AKTIVITAS_ADMIN_LAIN_PRIVATE',
        'occurred_at' => '2026-11-14 08:00:00',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.profile'))
        ->assertSeeText($admin->name)
        ->assertSeeText('15 Nov 2026')
        ->assertSeeText('Aktivitas milik saya')
        ->assertSee('data-theme-choice-group', false)
        ->assertSee('profile-theme-options-thumb', false)
        ->assertSeeText('Foto Pagi 1')
        ->assertSee(route('kanban.attendance.session-photos.show', [$attendance, 'morning', 1]), false)
        ->assertDontSeeText('AKTIVITAS_ADMIN_LAIN_PRIVATE')
        ->assertDontSeeText('14 Nov 2026');
});

test('profil admin menolak akun non-admin', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('admin.profile'))
        ->assertForbidden();
});
