<?php

use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeDeparture;
use App\Models\EmployeeOvertime;
use App\Models\FinishingAssignment;
use App\Models\Order;
use App\Models\PayrollPayment;
use App\Models\PieceworkAssignment;
use App\Models\PieceworkItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

test('pengunjung harus login sebelum mengakses menu admin', function () {
    $response = $this->get(route('admin.employees.index'));
    $loginPage = $this->get(route('login'));

    $response->assertRedirect(route('login'));
    $loginPage->assertSee('Login Admin')
        ->assertSee('name="email"', false)
        ->assertSee('name="password"', false)
        ->assertSee('data-theme-toggle', false)
        ->assertSee('<input id="remember" type="checkbox" name="remember" value="1" checked>', false)
        ->assertDontSeeText('Hapus centang jika menggunakan perangkat bersama.');

    $employee = Employee::create([
        'full_name' => 'Private Photo',
        'photo_path' => 'employees/private.jpg',
        'address' => 'Private Address',
        'started_at' => today(),
        'status' => 'Aktif',
    ]);
    $this->get(route('admin.employees.photo', $employee))
        ->assertRedirect(route('login'));
});

test('admin dapat login dan logout', function () {
    $admin = User::factory()->admin()->create([
        'email' => 'admin@example.com',
        'password' => 'secret-password',
        'remember_token' => null,
    ]);

    $loginResponse = $this->post(route('login.store'), [
        'email' => $admin->email,
        'password' => 'secret-password',
        'remember' => '1',
    ]);

    $loginResponse->assertRedirect(route('admin.index'));
    $loginResponse->assertCookieNotExpired(auth()->guard()->getRecallerName());
    expect($admin->fresh()->remember_token)->not->toBeNull();
    $rememberToken = $admin->fresh()->remember_token;
    $this->assertAuthenticatedAs($admin);
    $this->get(route('admin.index'))
        ->assertSee('Karyawan', false)
        ->assertSee('data-theme-toggle', false);

    $logoutResponse = $this->post(route('logout'));

    $logoutResponse->assertRedirect(route('login'));
    $this->assertGuest();
    expect($admin->fresh()->remember_token)->not->toBe($rememberToken);
});

test('admin can opt out of staying signed in on a shared device', function () {
    $admin = User::factory()->admin()->create([
        'email' => 'admin@example.com',
        'password' => 'secret-password',
        'remember_token' => null,
    ]);

    $loginResponse = $this->post(route('login.store'), [
        'email' => $admin->email,
        'password' => 'secret-password',
    ]);

    $loginResponse->assertRedirect(route('admin.index'));
    $loginResponse->assertCookieMissing(auth()->guard()->getRecallerName());
    expect($admin->fresh()->remember_token)->toBeNull();
});

test('only owners can delete employee records', function () {
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['employees'],
    ]);
    $owner = User::factory()->owner()->create([
        'accessible_menus' => ['employees'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'status' => 'Nonaktif',
    ]);
    $departure = EmployeeDeparture::factory()->create([
        'employee_id' => $employee->id,
        'employee_name' => $employee->full_name,
        'business_unit' => User::UNIT_BALI,
        'employee_type' => $employee->employee_type,
    ]);

    $this->actingAs($admin)
        ->delete(route('admin.employees.destroy', $employee))
        ->assertForbidden();
    $this->assertModelExists($employee);

    $this->actingAs($owner)
        ->delete(route('admin.employees.destroy', $employee))
        ->assertRedirect(route('admin.employees.index'));
    $this->assertModelMissing($employee);
    $this->assertModelExists($departure);
    $this->assertDatabaseHas('employee_departures', [
        'id' => $departure->id,
        'employee_id' => null,
    ]);
    $this->assertAuthenticatedAs($owner);
});

test('employee status changes require a reason before deactivation', function () {
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['employees'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);

    $this->actingAs($admin)
        ->from(route('admin.employees.edit', $employee))
        ->put(route('admin.employees.update', $employee), [
            'full_name' => $employee->full_name,
            'address' => $employee->address,
            'employee_type' => $employee->employee_type,
            'daily_wage' => '100,000',
            'started_at' => $employee->started_at->toDateString(),
            'status' => 'Nonaktif',
        ])
        ->assertSessionHasErrors('inactive_reason');

    expect($employee->fresh()->status)->toBe('Aktif');
    expect(EmployeeDeparture::query()->count())->toBe(0);
});

test('employee departures count only resignations and dismissals', function (string $reason, int $expectedCount) {
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['employees'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);
    $employeeData = [
        'full_name' => $employee->full_name,
        'address' => $employee->address,
        'employee_type' => $employee->employee_type,
        'daily_wage' => '100,000',
        'cashbond' => '0',
        'started_at' => $employee->started_at->toDateString(),
        'status' => 'Nonaktif',
        'inactive_reason' => $reason,
    ];

    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), $employeeData)
        ->assertRedirect(route('admin.employees.index'));

    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'status' => 'Nonaktif',
        'inactive_reason' => $reason,
    ]);
    expect(EmployeeDeparture::query()->count())->toBe($expectedCount);

    $this->put(route('admin.employees.update', $employee), $employeeData)
        ->assertRedirect(route('admin.employees.index'));
    expect(EmployeeDeparture::query()->count())->toBe($expectedCount);

    $this->get(route('admin.employees.index'))
        ->assertSeeText('Total kumulatif Berhenti/Pecat')
        ->assertSee('<strong>'.$expectedCount.'</strong>', false);
})->with([
    'berhenti' => ['resigned', 1],
    'dipecat' => ['dismissed', 1],
    'perubahan data' => ['data_change', 0],
]);

test('inactive employees are omitted from attendance and work selection', function () {
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    $activeEmployee = Employee::factory()->create([
        'full_name' => 'Active Attendance Employee',
        'business_unit' => User::UNIT_BALI,
    ]);
    $inactiveEmployee = Employee::factory()->create([
        'full_name' => 'Inactive Attendance Employee',
        'business_unit' => User::UNIT_BALI,
        'status' => 'Nonaktif',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSeeText($activeEmployee->full_name)
        ->assertDontSeeText($inactiveEmployee->full_name);
});

test('password yang salah tidak memberikan akses admin', function () {
    User::factory()->admin()->create([
        'email' => 'admin@example.com',
        'password' => 'secret-password',
    ]);

    $response = $this->from(route('login'))->post(route('login.store'), [
        'email' => 'admin@example.com',
        'password' => 'wrong-password',
    ]);

    $response->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Email atau password tidak cocok.']);
    $this->assertGuest();
});

test('akun biasa tidak dapat login atau mengakses menu admin', function () {
    $user = User::factory()->create([
        'email' => 'user@example.com',
        'password' => 'secret-password',
    ]);

    $loginResponse = $this->from(route('login'))->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'secret-password',
    ]);

    $loginResponse->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Email atau password tidak cocok.']);
    $this->assertGuest();

    $this->actingAs($user)
        ->get(route('admin.employees.index'))
        ->assertForbidden();
});

test('karyawan tanpa foto menampilkan ikon profil pada daftar', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'photo_path' => null,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.index'))
        ->assertSee('employee-list-avatar-placeholder')
        ->assertDontSee(route('admin.employees.photo', $employee), false);
});

test('ringkasan karyawan menampilkan jumlah aktif dan karyawan baru bulan berjalan', function () {
    $this->travelTo('2026-11-16 12:00:00');
    $admin = User::factory()->admin()->create();

    Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'started_at' => '2026-11-01',
        'status' => 'Aktif',
    ]);
    Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'started_at' => '2026-11-15',
        'status' => 'Nonaktif',
    ]);
    Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'started_at' => '2026-10-31',
        'status' => 'Aktif',
    ]);
    Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'started_at' => '2026-11-30',
        'status' => 'Nonaktif',
    ]);
    Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'started_at' => '2026-11-15',
        'status' => 'Aktif',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.index'))
        ->assertSee('data-active-employee-count="2"', false)
        ->assertSee('data-new-employee-count="2"', false)
        ->assertSeeText('Karyawan aktif saat ini')
        ->assertSeeText('Karyawan baru masuk (bulan ini)');
});

test('admin dapat membuat karyawan dan mencatat dua sesi absensi harian satu kali', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->admin()->create());
    $this->travelTo('2026-11-16 08:15:00');

    $createResponse = $this->post(route('admin.employees.store'), [
        'full_name' => 'Siti Pekerja',
        'photo' => UploadedFile::fake()->create('siti.jpg', 100, 'image/jpeg'),
        'address' => 'Jalan Mawar 20',
        'phone' => '08123456789',
        'email' => 'siti@example.com',
        'daily_wage' => '125,000',
        'employee_type' => 'Harian',
        'started_at' => today()->subDays(2)->toDateString(),
        'status' => 'Aktif',
    ]);

    $createResponse->assertRedirect(route('admin.employees.index'));
    $employee = Employee::firstOrFail();
    expect($employee->employee_type)->toBe('Harian');
    Storage::disk('local')->assertExists($employee->photo_path);
    $this->get(route('admin.employees.photo', $employee))->assertOk();
    $this->assertDatabaseHas('employees', [
        'full_name' => 'Siti Pekerja',
        'address' => 'Jalan Mawar 20',
        'phone' => '08123456789',
        'email' => 'siti@example.com',
        'daily_wage' => 125000,
    ]);

    $this->get(route('admin.attendance.index'))
        ->assertSee('Pilih Harian atau Borongan')
        ->assertDontSee('Absensi Sesi 1');
    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('Absensi Sesi 1')
        ->assertSee('Absensi Sesi 2')
        ->assertDontSee('Pagi')
        ->assertDontSee('Siang');

    $morningResponse = $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Harian',
    ]);
    $duplicateResponse = $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Harian',
    ]);

    $morningResponse->assertRedirect();
    $duplicateResponse->assertRedirect()
        ->assertSessionHas('error', 'Absensi sesi tersebut sudah dicatat hari ini.');

    $this->travelTo(today()->setTime(13, 15));
    $afternoonResponse = $this->post(route('admin.employees.attendance', [$employee, 'afternoon']), [
        'work_type' => 'Harian',
    ]);
    $afternoonResponse->assertRedirect();

    $overtimeResponse = $this->post(route('admin.employees.overtime', $employee), [
        'overtime_date' => today()->toDateString(),
        'overtime_hours' => 2.5,
        'hourly_rate' => 20000,
    ]);
    $overtimeResponse->assertRedirect()
        ->assertSessionHas('success', 'Jam dan tarif lembur berhasil disimpan.');

    $indexResponse = $this->get(route('admin.attendance.index', ['work_type' => 'Harian']));

    $this->assertDatabaseCount('employee_attendances', 2);
    $indexResponse->assertSee('Siti Pekerja')
        ->assertSee('Terlambat 15 menit')
        ->assertSee('value="2.50"', false);
    $this->get(route('admin.employees.index'))
        ->assertSee('Siti Pekerja')
        ->assertSee('08123456789')
        ->assertSee('siti@example.com')
        ->assertSee('Rp 125,000')
        ->assertDontSee('Kehadiran Bulan Ini');
    $this->get(route('admin.employees.attendance-history', $employee))
        ->assertSee('Profil Karyawan: Siti Pekerja')
        ->assertSee('Riwayat Absensi')
        ->assertSee('Jam Absen (WITA)')
        ->assertDontSee('Persentase kehadiran tahun')
        ->assertSee('Harian')
        ->assertSee('Riwayat Lembur')
        ->assertSee('20.000');
    $this->assertDatabaseHas('employee_attendances', [
        'employee_id' => $employee->id,
        'session' => 'afternoon',
        'overtime_hours' => 0,
    ]);
    $this->assertDatabaseHas('employee_overtimes', [
        'employee_id' => $employee->id,
        'overtime_date' => today()->toDateString().' 00:00:00',
        'overtime_hours' => 2.5,
        'hourly_rate' => 20000,
    ]);
});

test('employee profile summarizes attendance pay and cashbond for the current month', function () {
    $this->travelTo('2026-12-29 12:00:00');
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'full_name' => 'Karyawan Dashboard',
        'cashbond' => 12000,
    ]);
    $attendanceDate = today()->toDateString();

    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => $attendanceDate,
        'session' => 'morning',
        'attended_at' => now()->setTime(8, 0),
        'work_type' => 'Harian',
        'attendance_status' => 'Hadir',
        'daily_pay_amount' => 25000,
        'piecework_amount' => 30000,
    ]);
    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => $attendanceDate,
        'session' => 'afternoon',
        'attended_at' => now()->setTime(13, 0),
        'work_type' => 'Harian',
        'attendance_status' => 'Hadir',
        'daily_pay_amount' => 25000,
        'piecework_amount' => 0,
    ]);
    EmployeeOvertime::create([
        'employee_id' => $employee->id,
        'overtime_date' => $attendanceDate,
        'overtime_hours' => 2,
        'hourly_rate' => 10000,
        'recorded_by_id' => $admin->id,
    ]);
    PieceworkItem::create([
        'employee_id' => $employee->id,
        'product_name' => 'Borongan selesai',
        'quantity' => 1,
        'unit_price' => 20000,
        'line_total' => 20000,
        'target_deadline' => $attendanceDate,
    ]);
    PayrollPayment::factory()->for($employee)->create([
        'period' => now()->format('Y-m'),
        'salary_paid' => 45000,
        'cashbond_paid' => 3000,
        'cashbond_balance_after' => 12000,
        'paid_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.attendance-history', $employee))
        ->assertSeeText('Profil Karyawan: Karyawan Dashboard')
        ->assertSeeText('Hari masuk bulan ini')
        ->assertSeeText('Gaji bulan ini')
        ->assertSeeText('Cashbond tersisa')
        ->assertViewHas('profileStats', function (array $stats): bool {
            expect($stats['attendance_days'])->toBe(1)
                ->and($stats['monthly_salary'])->toBe(120000.0)
                ->and($stats['salary_paid'])->toBe(45000.0)
                ->and($stats['salary_due'])->toBe(75000.0)
                ->and($stats['cashbond_balance'])->toBe(12000.0)
                ->and($stats['cashbond_paid'])->toBe(3000.0)
                ->and($stats['overtime_hours'])->toBe(2.0);

            return true;
        });
});

test('employee profile includes unpaid salary from last month when this month has not been paid', function () {
    $this->travelTo('2026-12-29 12:00:00');
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'full_name' => 'Karyawan Tunggakan',
        'started_at' => '2026-01-01',
    ]);

    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => '2026-11-15',
        'session' => 'morning',
        'attended_at' => now()->subMonth()->setTime(8, 0),
        'work_type' => 'Harian',
        'attendance_status' => 'Hadir',
        'daily_pay_amount' => 30000,
        'piecework_amount' => 0,
    ]);
    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => today()->toDateString(),
        'session' => 'morning',
        'attended_at' => now()->setTime(8, 0),
        'work_type' => 'Harian',
        'attendance_status' => 'Hadir',
        'daily_pay_amount' => 50000,
        'piecework_amount' => 0,
    ]);
    PayrollPayment::factory()->for($employee)->create([
        'period' => '2026-11',
        'salary_paid' => 10000,
        'paid_at' => '2026-11-30',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.attendance-history', $employee))
        ->assertSeeText('Total gaji belum dibayar')
        ->assertViewHas('profileStats', function (array $stats): bool {
            expect($stats['monthly_salary'])->toBe(50000.0)
                ->and($stats['salary_paid'])->toBe(0.0)
                ->and($stats['salary_due'])->toBe(70000.0);

            return true;
        });
});

test('admin tidak dapat membuat karyawan dengan lebih dari satu jenis kerja', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->admin()->create())
        ->post(route('admin.employees.store'), [
            'full_name' => 'Karyawan Multi Jenis',
            'photo' => UploadedFile::fake()->create('multi-jenis.jpg', 100, 'image/jpeg'),
            'address' => 'Jalan Mawar 20',
            'daily_wage' => '100,000',
            'employee_type' => 'Harian',
            'employee_types' => ['Harian', 'Borongan'],
            'started_at' => today()->subDays(2)->toDateString(),
            'status' => 'Aktif',
        ])
        ->assertSessionHasErrors('employee_types');

    $this->assertDatabaseMissing('employees', ['full_name' => 'Karyawan Multi Jenis']);
});

test('employee attendance history shows the timezone label and Borongan task dropdown', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);
    PieceworkAssignment::factory()
        ->for($employee)
        ->create([
            'product_name' => 'Pekerjaan Borongan',
            'target_quantity' => 8,
        ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.attendance-history', $employee))
        ->assertOk()
        ->assertSeeText('WITA')
        ->assertSeeText('1 tugas aktif')
        ->assertSeeText('Pekerjaan Borongan')
        ->assertSeeText('0 / 8')
        ->assertDontSeeText('Edit tugas')
        ->assertSeeText('Batalkan tugas')
        ->assertSeeText('Selesaikan tugas');
});

test('employee attendance history keeps products with open assignments out of the completed history', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);
    $runningAssignment = PieceworkAssignment::factory()
        ->for($employee)
        ->create([
            'product_name' => 'Produk berjalan aktif',
            'target_quantity' => 5,
        ]);
    PieceworkItem::create([
        'employee_id' => $employee->id,
        'piecework_assignment_id' => $runningAssignment->id,
        'product_name' => 'Produk berjalan aktif',
        'quantity' => 2,
        'unit_price' => 10000,
        'line_total' => 20000,
        'target_deadline' => $runningAssignment->target_deadline,
    ]);
    PieceworkItem::create([
        'employee_id' => $employee->id,
        'product_name' => 'Produk riwayat selesai',
        'quantity' => 1,
        'unit_price' => 15000,
        'line_total' => 15000,
        'target_deadline' => '2026-11-20',
    ]);

    $response = $this->actingAs($admin)
        ->get(route('admin.employees.attendance-history', $employee))
        ->assertOk()
        ->assertSee('data-piecework-action="cancel"', false)
        ->assertSee('data-piecework-action="complete"', false)
        ->assertDontSeeText('Edit tugas')
        ->assertSeeText('Produk riwayat selesai')
        ->assertSeeText('Edit produk');
    $historyStart = strpos($response->getContent(), '<h2>Riwayat Borongan</h2>');
    $historyEnd = strpos($response->getContent(), '<section class="page-section">', $historyStart + 1);
    $historyMarkup = substr($response->getContent(), $historyStart, $historyEnd - $historyStart);

    expect($historyMarkup)->not->toContain('Produk berjalan aktif')
        ->and($historyMarkup)->not->toContain('data-piecework-action="cancel"')
        ->and($historyMarkup)->not->toContain('data-piecework-action="complete"');
});

test('employee work histories show quality for Harian Tukang and Borongan results', function () {
    $admin = User::factory()->admin()->create();

    foreach (['Harian' => 'Bagus', 'Tukang' => 'Kurang'] as $workType => $qualityResult) {
        $employee = Employee::factory()->create([
            'business_unit' => User::UNIT_BALI,
            'employee_type' => $workType,
        ]);
        $attendance = EmployeeAttendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => today()->toDateString(),
            'session' => 'morning',
            'work_type' => $workType,
            'attendance_status' => 'Hadir',
            'attended_at' => now(),
        ]);
        $attendance->pieceworkItems()->create([
            'product_name' => "Hasil {$workType}",
            'quantity' => 1,
            'quality_result' => $qualityResult,
            'unit_price' => 10000,
            'line_total' => 10000,
            'target_deadline' => today()->toDateString(),
        ]);

        $this->actingAs($admin)
            ->get(route('admin.employees.attendance-history', $employee))
            ->assertSeeText("Kualitas: {$qualityResult}");
    }

    $boronganEmployee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
    ]);
    PieceworkItem::create([
        'employee_id' => $boronganEmployee->id,
        'product_name' => 'Hasil Borongan',
        'quantity' => 1,
        'quality_result' => 'Kurang',
        'unit_price' => 10000,
        'line_total' => 10000,
        'target_deadline' => today()->toDateString(),
    ]);

    $response = $this->get(route('admin.employees.attendance-history', $boronganEmployee));
    $historyStart = strpos($response->getContent(), '<h2>Riwayat Borongan</h2>');
    $historyEnd = strpos($response->getContent(), '<section class="page-section">', $historyStart + 1);
    $historyMarkup = substr($response->getContent(), $historyStart, $historyEnd - $historyStart);

    expect($historyMarkup)->toContain('<th>Kualitas</th>')
        ->and($historyMarkup)->toContain('Kurang');
});

test('completing a Borongan task returns to the employee profile page', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
    ]);
    $assignment = PieceworkAssignment::factory()
        ->for($employee)
        ->create([
            'target_quantity' => 1,
            'unit_price' => 10000,
        ]);
    $profileUrl = route('admin.employees.attendance-history', $employee);

    $this->actingAs($admin)
        ->from($profileUrl)
        ->patch(route('admin.piecework-assignments.complete', $assignment), [
            'quantity' => 1,
            'quality_result' => 'Bagus',
        ])
        ->assertRedirect($profileUrl)
        ->assertSessionHas('success', 'Jumlah tugas borongan berhasil ditandai selesai.');

    $this->assertDatabaseHas('piecework_items', [
        'piecework_assignment_id' => $assignment->id,
        'quantity' => 1,
        'quality_result' => 'Bagus',
    ]);
});

test('admin can edit standalone Borongan products from employee attendance history', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);
    $pieceworkItem = PieceworkItem::create([
        'employee_id' => $employee->id,
        'product_name' => 'Buat meja',
        'quantity' => 2,
        'unit_price' => 150000,
        'line_total' => 300000,
        'target_deadline' => '2026-11-17',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.attendance-history', $employee))
        ->assertSeeText('Edit produk')
        ->assertSee(route('admin.employees.piecework-items.update', [$employee, $pieceworkItem]), false);

    $this->patch(route('admin.employees.piecework-items.update', [$employee, $pieceworkItem]), [
        'product_name' => 'Meja makan',
        'quantity' => 3,
        'unit_price' => '175,000',
        'target_deadline' => '2026-11-20',
    ])->assertRedirect(route('admin.employees.attendance-history', $employee))
        ->assertSessionHas('success', 'Barang Borongan berhasil diperbarui.');

    $this->assertDatabaseHas('piecework_items', [
        'id' => $pieceworkItem->id,
        'employee_id' => $employee->id,
        'product_name' => 'Meja makan',
        'quantity' => 3,
        'unit_price' => 175000,
        'line_total' => 525000,
        'target_deadline' => '2026-11-20 00:00:00',
    ]);
});

test('admin cannot edit another employee or assigned Borongan production as a standalone product', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);
    $otherEmployee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);
    $otherEmployeeItem = PieceworkItem::create([
        'employee_id' => $otherEmployee->id,
        'product_name' => 'Milik karyawan lain',
        'quantity' => 1,
        'unit_price' => 100000,
        'line_total' => 100000,
        'target_deadline' => '2026-11-17',
    ]);
    $assignment = PieceworkAssignment::factory()
        ->for($employee)
        ->create();
    $assignedItem = PieceworkItem::create([
        'employee_id' => $employee->id,
        'piecework_assignment_id' => $assignment->id,
        'product_name' => $assignment->product_name,
        'quantity' => 1,
        'unit_price' => 100000,
        'line_total' => 100000,
        'target_deadline' => $assignment->target_deadline,
    ]);
    $update = [
        'product_name' => 'Perubahan tidak diizinkan',
        'quantity' => 2,
        'unit_price' => 200000,
        'target_deadline' => '2026-11-20',
    ];

    $this->actingAs($admin)
        ->patch(route('admin.employees.piecework-items.update', [$employee, $otherEmployeeItem]), $update)
        ->assertNotFound();

    $this->patch(route('admin.employees.piecework-items.update', [$employee, $assignedItem]), $update)
        ->assertNotFound();

    $this->assertDatabaseHas('piecework_items', [
        'id' => $otherEmployeeItem->id,
        'product_name' => 'Milik karyawan lain',
        'quantity' => 1,
    ]);
    $this->assertDatabaseHas('piecework_items', [
        'id' => $assignedItem->id,
        'product_name' => $assignment->product_name,
        'quantity' => 1,
    ]);
});

test('Borongan-only employees do not accept a daily wage and start date defaults to today', function () {
    $this->travelTo('2026-11-16 10:00:00');
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
        'daily_wage' => null,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.create'))
        ->assertSee('value="2026-11-16"', false);

    $this->get(route('admin.employees.edit', $employee))
        ->assertSee('id="daily_wage"', false)
        ->assertSee('disabled', false);

    $this->post(route('admin.employees.store'), [
        'full_name' => 'Borongan Saja',
        'address' => 'Jalan Mawar',
        'employee_type' => 'Borongan',
        'started_at' => '2026-11-16',
        'status' => 'Aktif',
    ])->assertRedirect(route('admin.employees.index'));

    $this->assertDatabaseHas('employees', [
        'full_name' => 'Borongan Saja',
        'daily_wage' => null,
    ]);

    $this->from(route('admin.employees.create'))
        ->post(route('admin.employees.store'), [
            'full_name' => 'Borongan Invalid',
            'address' => 'Jalan Mawar',
            'employee_type' => 'Borongan',
            'daily_wage' => '100,000',
            'started_at' => '2026-11-16',
            'status' => 'Aktif',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('daily_wage');
});

test('Tukang employees do not accept daily wages and can attend without daily pay', function () {
    $this->travelTo('2026-11-16 08:15:00');
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'employees'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
        'daily_wage' => 100000,
        'started_at' => '2026-11-14',
    ]);
    $this->actingAs($admin);

    $this->get(route('admin.employees.edit', $employee))
        ->assertSee('id="daily_wage"', false)
        ->assertSee('disabled', false)
        ->assertDontSee('value="100,000"', false);

    $this->put(route('admin.employees.update', $employee), [
        'full_name' => $employee->full_name,
        'address' => $employee->address,
        'employee_type' => 'Tukang',
        'started_at' => '2026-11-14',
        'status' => 'Aktif',
    ])->assertRedirect(route('admin.employees.index'));

    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'daily_wage' => null,
    ]);

    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Tukang',
    ])->assertRedirect();

    $this->assertDatabaseHas('employee_attendances', [
        'employee_id' => $employee->id,
        'attendance_date' => '2026-11-16',
        'session' => 'morning',
        'work_type' => 'Tukang',
        'daily_pay_amount' => 0,
    ]);

    $this->post(route('admin.employees.store'), [
        'full_name' => 'Tukang Tanpa Gaji Harian',
        'address' => 'Pilar Factory',
        'employee_type' => 'Tukang',
        'started_at' => '2026-11-14',
        'status' => 'Aktif',
    ])->assertRedirect(route('admin.employees.index'));

    $this->assertDatabaseHas('employees', [
        'full_name' => 'Tukang Tanpa Gaji Harian',
        'daily_wage' => null,
    ]);

    $this->from(route('admin.employees.create'))
        ->post(route('admin.employees.store'), [
            'full_name' => 'Tukang Dengan Gaji Harian',
            'address' => 'Pilar Factory',
            'employee_type' => 'Tukang',
            'daily_wage' => '100,000',
            'started_at' => '2026-11-14',
            'status' => 'Aktif',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('daily_wage');
});

test('foto karyawan opsional dan gaji wajib untuk karyawan harian', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->admin()->create());

    $employeeData = [
        'full_name' => 'Karyawan Harian',
        'address' => 'Jalan Melati 10',
        'employee_type' => 'Harian',
        'started_at' => today()->subDays(2)->toDateString(),
        'status' => 'Aktif',
    ];

    $this->from(route('admin.employees.create'))
        ->post(route('admin.employees.store'), $employeeData)
        ->assertSessionHasErrors('daily_wage');
    $this->assertDatabaseMissing('employees', ['full_name' => 'Karyawan Harian']);

    $this->post(route('admin.employees.store'), array_merge($employeeData, [
        'daily_wage' => '125,000',
    ]))->assertRedirect(route('admin.employees.index'));

    $employee = Employee::query()->where('full_name', 'Karyawan Harian')->firstOrFail();
    expect($employee->photo_path)->toBeNull()
        ->and((float) $employee->daily_wage)->toBe(125000.0);
    $this->get(route('admin.employees.photo', $employee))->assertNotFound();

    $this->put(route('admin.employees.update', $employee), array_merge($employeeData, [
        'daily_wage' => '125,000',
    ]))->assertRedirect(route('admin.employees.index'));
    expect($employee->fresh()->photo_path)->toBeNull();

    $this->put(route('admin.employees.update', $employee), array_merge($employeeData, [
        'daily_wage' => '125,000',
        'photo' => UploadedFile::fake()->create('harian.jpg', 100, 'image/jpeg'),
    ]))->assertRedirect(route('admin.employees.index'));
    Storage::disk('local')->assertExists($employee->fresh()->photo_path);
});

test('karyawan borongan tidak wajib memiliki gaji harian', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->post(route('admin.employees.store'), [
        'full_name' => 'Karyawan Borongan',
        'address' => 'Jalan Kenanga 5',
        'employee_type' => 'Borongan',
        'started_at' => today()->subDays(2)->toDateString(),
        'status' => 'Aktif',
    ])->assertRedirect(route('admin.employees.index'));

    $employee = Employee::query()->where('full_name', 'Karyawan Borongan')->firstOrFail();
    expect($employee->daily_wage)->toBeNull()
        ->and($employee->photo_path)->toBeNull();
});

test('karyawan dapat absen lagi pada hari berikutnya', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::create([
        'full_name' => 'Daily Attendance',
        'photo_path' => 'employees/daily-attendance.jpg',
        'address' => 'Bali',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
        'started_at' => today()->subDay(),
        'status' => 'Aktif',
        'daily_wage' => 100000,
    ]);
    $firstDay = today();
    $secondDay = $firstDay->copy()->addDay();

    $this->actingAs($admin);
    $this->travelTo($firstDay->copy()->setTime(8, 15));
    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Harian',
    ])->assertRedirect();

    $this->travelTo($secondDay->copy()->setTime(8, 15));
    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Harian',
    ])->assertRedirect()
        ->assertSessionHas('success', 'Status hadir sesi 1 berhasil dicatat.');

    $this->assertDatabaseHas('employee_attendances', [
        'employee_id' => $employee->id,
        'attendance_date' => $firstDay->toDateString(),
        'session' => 'morning',
    ]);
    $this->assertDatabaseHas('employee_attendances', [
        'employee_id' => $employee->id,
        'attendance_date' => $secondDay->toDateString(),
        'session' => 'morning',
    ]);

    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('Absensi Sesi 2')
        ->assertDontSee('Pagi')
        ->assertDontSee('Siang');
});

test('riwayat absensi tidak menampilkan persentase kehadiran', function () {
    $this->travelTo('2026-11-15 17:00:00');
    $admin = User::factory()->admin()->create();
    $employee = Employee::create([
        'full_name' => 'Annual Attendance',
        'photo_path' => 'employees/annual-attendance.jpg',
        'address' => 'Bali',
        'business_unit' => User::UNIT_BALI,
        'started_at' => '2026-01-01',
        'status' => 'Aktif',
    ]);

    foreach ([
        ['2026-11-14', 'morning', '2026-11-14 08:00:00'],
        ['2026-11-14', 'afternoon', '2026-11-14 13:00:00'],
    ] as [$date, $session, $attendedAt]) {
        EmployeeAttendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => $date,
            'session' => $session,
            'work_type' => 'Harian',
            'attended_at' => $attendedAt,
        ]);
    }

    $this->actingAs($admin)
        ->get(route('admin.employees.attendance-history', $employee))
        ->assertSeeText('Riwayat Absensi')
        ->assertSeeText('Pagi')
        ->assertSeeText('Siang')
        ->assertSeeText('08:00')
        ->assertSeeText('13:00')
        ->assertDontSee('Persentase kehadiran');
});

test('mobile attendance table follows the active attendance session', function () {
    $admin = User::factory()->admin()->create();
    Employee::factory()->create([
        'employee_type' => 'Harian',
        'daily_wage' => 125000,
        'business_unit' => User::UNIT_BALI,
    ]);

    $this->actingAs($admin);
    $this->travelTo('2026-11-16 08:00:00');
    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('attendance-table--mobile-morning', false)
        ->assertSee('attendance-session-afternoon', false);

    $this->travelTo('2026-11-16 13:00:00');
    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('attendance-table--mobile-afternoon', false)
        ->assertSee('attendance-session-morning', false);
});

test('admin dapat mengubah data karyawan dan mengganti foto', function () {
    Storage::fake('local');
    $this->actingAs(User::factory()->admin()->create());
    $oldPhoto = UploadedFile::fake()->create('old.jpg', 100, 'image/jpeg');
    $oldPhotoPath = $oldPhoto->store('employees', 'local');
    $employee = Employee::create([
        'full_name' => 'Nama Lama',
        'photo_path' => $oldPhotoPath,
        'address' => 'Alamat Lama',
        'employee_type' => 'Harian',
        'started_at' => today()->subDays(4),
    ]);

    $this->get(route('admin.employees.edit', $employee))
        ->assertSee('Gaji harian')
        ->assertSee('Status karyawan');

    $response = $this->put(route('admin.employees.update', $employee), [
        'full_name' => 'Nama Baru',
        'photo' => UploadedFile::fake()->create('new.png', 100, 'image/png'),
        'address' => 'Alamat Baru',
        'phone' => '08111111111',
        'email' => 'nama.baru@example.com',
        'employee_type' => 'Harian',
        'daily_wage' => '100,000',
        'cashbond' => '250,000',
        'started_at' => today()->subDays(3)->toDateString(),
        'status' => 'Aktif',
    ]);

    $response->assertRedirect(route('admin.employees.index'));
    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'full_name' => 'Nama Baru',
        'address' => 'Alamat Baru',
        'phone' => '08111111111',
        'email' => 'nama.baru@example.com',
        'daily_wage' => 100000,
        'cashbond' => 250000,
    ]);
    $this->get(route('admin.employees.attendance-history', $employee))
        ->assertSee('Cashbond')
        ->assertSee('Rp 250.000');
    Storage::disk('local')->assertMissing($oldPhotoPath);
    Storage::disk('local')->assertExists($employee->fresh()->photo_path);
});

test('gaji wajib dipertahankan untuk harian saat update dan tidak wajib untuk borongan saja', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
    ]);
    $employeeData = [
        'full_name' => $employee->full_name,
        'address' => $employee->address,
        'started_at' => $employee->started_at->toDateString(),
        'status' => 'Aktif',
        'employee_type' => 'Harian',
    ];

    $this->actingAs($admin)
        ->from(route('admin.employees.edit', $employee))
        ->put(route('admin.employees.update', $employee), $employeeData)
        ->assertSessionHasErrors('daily_wage');
    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'daily_wage' => 100000,
    ]);

    $this->put(route('admin.employees.update', $employee), array_merge($employeeData, [
        'employee_type' => 'Borongan',
    ]))->assertRedirect(route('admin.employees.index'));

    expect($employee->fresh()->daily_wage)->toBeNull();
});

test('admin tidak dapat menyimpan cashbond karyawan bernilai negatif', function () {
    Storage::fake('local');
    $admin = User::factory()->admin()->create();
    $employee = Employee::create([
        'full_name' => 'Cashbond Employee',
        'photo_path' => 'employees/cashbond.jpg',
        'address' => 'Bali',
        'business_unit' => User::UNIT_BALI,
        'started_at' => today(),
        'cashbond' => 50000,
    ]);

    $this->actingAs($admin)
        ->from(route('admin.employees.edit', $employee))
        ->put(route('admin.employees.update', $employee), [
            'full_name' => $employee->full_name,
            'address' => $employee->address,
            'started_at' => $employee->started_at->toDateString(),
            'status' => 'Aktif',
            'cashbond' => '-1',
        ])
        ->assertSessionHasErrors('cashbond');

    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'cashbond' => 50000,
    ]);
});

test('admin can record Izin or Alpa without adding attendance pay', function () {
    $this->travelTo('2026-11-16 08:15:00');
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.employees.attendance', [$employee, 'morning']), [
            'work_type' => 'Harian',
            'attendance_status' => 'Alpa',
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'Status alpa sesi 1 berhasil dicatat.');

    $this->assertDatabaseHas('employee_attendances', [
        'employee_id' => $employee->id,
        'attendance_date' => today()->toDateString(),
        'session' => 'morning',
        'attendance_status' => 'Alpa',
        'daily_pay_amount' => 0,
        'piecework_amount' => 0,
        'recorded_by_id' => $admin->id,
    ]);
});

test('admin can correct an attendance status and the corrected status updates daily payroll', function () {
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
    ]);
    $attendance = EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => '2026-11-16',
        'session' => 'morning',
        'work_type' => 'Harian',
        'attendance_status' => 'Alpa',
        'daily_pay_amount' => 0,
        'attended_at' => '2026-11-16 08:00:00',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.employees.attendance.correct', [$employee, $attendance]), [
            'attendance_status' => 'Hadir',
            'correction_reason' => 'Karyawan hadir, status awal keliru.',
        ])
        ->assertRedirect()
        ->assertSessionHas('success', 'Status absensi berhasil dikoreksi.');

    $this->assertDatabaseHas('employee_attendances', [
        'id' => $attendance->id,
        'attendance_status' => 'Hadir',
        'daily_pay_amount' => 50000,
        'corrected_by_id' => $admin->id,
        'correction_reason' => 'Karyawan hadir, status awal keliru.',
    ]);
    $this->assertDatabaseHas('activity_logs', [
        'user_id' => $admin->id,
        'action' => 'Absensi dikoreksi',
        'target_type' => 'EmployeeAttendance',
        'target_id' => (string) $attendance->id,
    ]);
});

test('attendance correction requires a reason and leaves the record unchanged when it is missing', function () {
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['attendance'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);
    $attendance = EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => '2026-11-16',
        'session' => 'morning',
        'work_type' => 'Harian',
        'attendance_status' => 'Alpa',
        'attended_at' => '2026-11-16 08:00:00',
    ]);

    $this->actingAs($admin)
        ->from(route('admin.employees.attendance-history', $employee))
        ->put(route('admin.employees.attendance.correct', [$employee, $attendance]), [
            'attendance_status' => 'Hadir',
        ])
        ->assertRedirect(route('admin.employees.attendance-history', $employee))
        ->assertSessionHasErrors('correction_reason');

    $this->assertDatabaseHas('employee_attendances', [
        'id' => $attendance->id,
        'attendance_status' => 'Alpa',
        'corrected_at' => null,
    ]);
});

test('admin without attendance access cannot correct an attendance record', function () {
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['employees'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
    ]);
    $attendance = EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => today()->toDateString(),
        'session' => 'morning',
        'work_type' => 'Harian',
        'attendance_status' => 'Alpa',
        'attended_at' => now(),
    ]);

    $this->actingAs($admin)
        ->put(route('admin.employees.attendance.correct', [$employee, $attendance]), [
            'attendance_status' => 'Hadir',
            'correction_reason' => 'Status awal salah.',
        ])
        ->assertForbidden();

    $this->assertDatabaseHas('employee_attendances', [
        'id' => $attendance->id,
        'attendance_status' => 'Alpa',
        'corrected_at' => null,
    ]);
});

test('admin can switch an employee between Harian and Borongan and filter the employee list', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'full_name' => 'Jenis Berubah',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), [
            'full_name' => $employee->full_name,
            'address' => $employee->address,
            'employee_type' => 'Borongan',
            'started_at' => $employee->started_at->toDateString(),
            'status' => 'Aktif',
        ])
        ->assertRedirect(route('admin.employees.index'));

    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'employee_type' => 'Borongan',
    ]);
    $this->get(route('admin.employees.index', ['employee_type' => 'Borongan']))
        ->assertSee('Jenis Berubah')
        ->assertSee('Borongan');
});

test('Harian attendance requires daily wage and does not appear in Borongan attendance', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'full_name' => 'Karyawan Harian',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
        'daily_wage' => null,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.create'))
        ->assertSee('name="employee_type"', false)
        ->assertDontSee('name="employee_types[]"', false);

    $this->travelTo(today()->setTime(8, 0));
    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Harian',
    ])->assertRedirect()
        ->assertSessionHas('error', 'Isi gaji harian pada data karyawan sebelum mencatat hadir sebagai Harian.');

    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSeeText($employee->full_name);
    $this->get(route('admin.attendance.index', ['work_type' => 'Borongan']))
        ->assertDontSeeText($employee->full_name);

    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Borongan',
    ])->assertRedirect()
        ->assertSessionHas('error', 'Absensi Borongan hanya tersedia untuk Pilar Factory atau karyawan Pilar Bali berjenis kerja Borongan.');
});

test('Borongan-only Bali employees can record morning and afternoon attendance', function () {
    $this->actingAs(User::factory()->admin()->create());
    $employee = Employee::create([
        'full_name' => 'PB Borongan Murni',
        'address' => 'Alamat PB',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
        'started_at' => today(),
        'status' => 'Aktif',
    ]);

    $this->travelTo(today()->setTime(8, 0));
    $this->get(route('admin.attendance.index', ['work_type' => 'Borongan']))
        ->assertSeeText('Absensi Sesi 1 (Pagi)')
        ->assertSeeText('Absensi Sesi 2 (Siang)')
        ->assertSee('aria-label="Hadir PB Borongan Murni sesi 1"', false)
        ->assertDontSee('aria-label="Hadir PB Borongan Murni sesi 2"', false);
    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Borongan',
    ])->assertRedirect()
        ->assertSessionHas('success', 'Status hadir sesi 1 berhasil dicatat.');

    $this->travelTo(today()->setTime(13, 15));
    $this->get(route('admin.attendance.index', ['work_type' => 'Borongan']))
        ->assertSee('aria-label="Hadir PB Borongan Murni sesi 2"', false);
    $this->post(route('admin.employees.attendance', [$employee, 'afternoon']), [
        'work_type' => 'Borongan',
    ])->assertRedirect()
        ->assertSessionHas('success', 'Status hadir sesi 2 berhasil dicatat.');

    $this->assertDatabaseCount('employee_attendances', 2);
    $this->assertDatabaseHas('employee_attendances', [
        'employee_id' => $employee->id,
        'session' => 'morning',
        'work_type' => 'Borongan',
        'attendance_status' => 'Hadir',
    ]);
    $this->assertDatabaseHas('employee_attendances', [
        'employee_id' => $employee->id,
        'session' => 'afternoon',
        'work_type' => 'Borongan',
        'attendance_status' => 'Hadir',
    ]);
});

test('PB hides and rejects Tukang attendance while PF keeps it', function () {
    $pbAdmin = User::factory()->admin()->create([
        'accessible_menus' => ['attendance', 'employees'],
    ]);

    $this->actingAs($pbAdmin)
        ->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSeeInOrder(['Absensi Harian', 'Absensi Borongan'])
        ->assertDontSeeText('Absensi Tukang')
        ->assertDontSee('>Tukang<', false);

    $this->get(route('admin.attendance.index', ['work_type' => 'Tukang']))
        ->assertNotFound();

    $this->get(route('admin.employees.create'))
        ->assertDontSee('<option value="Tukang"', false);

    $pfAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'employees'],
    ]);

    $this->actingAs($pfAdmin)
        ->get(route('admin.attendance.index', ['work_type' => 'Tukang']))
        ->assertSeeInOrder(['Absensi Tukang', 'Absensi Borongan', 'Absensi Harian'])
        ->assertSeeText('Absensi Tukang')
        ->assertSee('>Tukang<', false);
});

test('attendance tabs show only the selected work type and the override endpoint is removed', function () {
    $this->travelTo('2026-11-16 08:15:00');
    $admin = User::factory()->admin()->create();
    $dailyEmployee = Employee::factory()->create([
        'full_name' => 'Karyawan Harian Tunggal',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
    ]);
    $boronganEmployee = Employee::factory()->create([
        'full_name' => 'Karyawan Borongan Tunggal',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
    ]);
    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSeeText($dailyEmployee->full_name)
        ->assertDontSeeText($boronganEmployee->full_name)
        ->assertSee(route('admin.employees.attendance-history', $dailyEmployee), false)
        ->assertDontSee('aria-label="Lihat riwayat '.$dailyEmployee->full_name.'"', false);

    $this->get(route('admin.attendance.index', ['work_type' => 'Borongan']))
        ->assertSeeText($boronganEmployee->full_name)
        ->assertDontSeeText($dailyEmployee->full_name)
        ->assertSee(route('admin.employees.attendance-history', $boronganEmployee), false);

    $this->get(route('admin.employees.index'))
        ->assertSee(route('admin.employees.attendance-history', $dailyEmployee), false)
        ->assertSee(route('admin.employees.attendance-history', $boronganEmployee), false);

    $this->post('/admin/employees/'.$dailyEmployee->id.'/daily-attendance-overrides')
        ->assertNotFound();
});

test('damage reports for Harian are evaluation-only and profile points start at zero', function () {
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'employees', 'order_products', 'orders'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
    ]);
    $deadline = now()->addDay()->toDateString();
    $order = Order::create([
        'order_id' => 'EMPLOYEE-POINTS-ORDER',
        'guest_name' => 'Employee Points Guest',
        'total_order' => 100000,
        'deadline' => $deadline,
        'status' => 'Finishing',
    ]);
    $damagedItem = $order->items()->create([
        'product' => 'Damage Evaluation Chair',
        'qty' => 1,
        'qty_completed' => 1,
        'borongan_finished_quantity' => 1,
        'price' => 100000,
        'source' => 'Order',
        'status' => 'Finishing',
        'factory_status' => 'Finishing',
    ]);
    $damageAssignment = FinishingAssignment::create([
        'order_item_id' => $damagedItem->id,
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'target_quantity' => 1,
        'completed_quantity' => 0,
        'cancelled_quantity' => 0,
        'started_at' => now(),
    ]);

    $oldAttendance = EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => now()->subDay()->toDateString(),
        'session' => 'morning',
        'work_type' => 'Harian',
        'attendance_status' => 'Hadir',
        'attended_at' => now(),
    ]);
    $oldAttendance->forceFill([
        'created_at' => $employee->points_started_at->copy()->subDay(),
    ])->saveQuietly();

    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => today()->toDateString(),
        'session' => 'morning',
        'work_type' => 'Harian',
        'attendance_status' => 'Hadir',
        'attended_at' => now(),
    ]);
    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => today()->toDateString(),
        'session' => 'afternoon',
        'work_type' => 'Harian',
        'attendance_status' => 'Alpa',
        'attended_at' => now(),
    ]);
    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => today()->subDays(2)->toDateString(),
        'session' => 'morning',
        'work_type' => 'Harian',
        'attendance_status' => 'Izin',
        'attended_at' => now(),
    ]);

    $completedItem = $order->items()->create([
        'product' => 'Early Completed Chair',
        'qty' => 1,
        'qty_completed' => 1,
        'price' => 100000,
        'source' => 'Order',
        'status' => 'Finishing',
        'factory_status' => 'Finishing',
    ]);
    PieceworkAssignment::create([
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $completedItem->id,
        'product_name' => $completedItem->product,
        'target_quantity' => 1,
        'completed_quantity' => 1,
        'target_deadline' => $deadline,
        'completed_at' => now(),
    ]);
    FinishingAssignment::create([
        'order_item_id' => $completedItem->id,
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'target_quantity' => 1,
        'completed_quantity' => 1,
        'cancelled_quantity' => 0,
        'started_at' => now()->subHour(),
        'completed_at' => now(),
    ]);
    PieceworkAssignment::create([
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $completedItem->id,
        'product_name' => 'Completed on deadline',
        'target_quantity' => 1,
        'completed_quantity' => 1,
        'target_deadline' => today()->toDateString(),
        'completed_at' => now(),
    ]);
    PieceworkAssignment::create([
        'employee_id' => $employee->id,
        'assigned_by_id' => $admin->id,
        'order_item_id' => $completedItem->id,
        'product_name' => 'Completed late',
        'target_quantity' => 1,
        'completed_quantity' => 1,
        'target_deadline' => today()->subDay()->toDateString(),
        'completed_at' => now(),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('data-piecework-action="damage"', false);

    $this->post(route('admin.finishing-assignments.damage', $damageAssignment), [
        'quantity' => 1,
        'note' => 'Cacat permukaan',
    ])->assertRedirect();

    expect((int) $damageAssignment->fresh()->completed_quantity)->toBe(0)
        ->and((int) $damagedItem->fresh()->qty_completed)->toBe(1)
        ->and((int) $damagedItem->fresh()->packed_quantity)->toBe(0)
        ->and((int) $damagedItem->fresh()->quality_damaged_quantity)->toBe(0);
    $this->assertDatabaseHas('employee_damage_events', [
        'employee_id' => $employee->id,
        'finishing_assignment_id' => $damageAssignment->id,
        'product_name' => $damagedItem->product,
        'quantity' => 1,
        'note' => 'Cacat permukaan',
    ]);

    $this->get(route('admin.employees.attendance-history', $employee))
        ->assertViewHas('profileStats', function (array $stats): bool {
            expect($stats['point_present_count'])->toBe(1)
                ->and($stats['point_absent_count'])->toBe(1)
                ->and($stats['point_early_task_count'])->toBe(2)
                ->and($stats['point_damage_quantity'])->toBe(1)
                ->and($stats['points'])->toBe(2);

            return true;
        })
        ->assertSeeText('Total poin (sepanjang masa)');
});

test('Borongan damage reports support assignments without an SPK and do not change task quantity', function () {
    $admin = User::factory()->admin()->create([
        'accessible_menus' => ['attendance', 'employees'],
    ]);
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
    ]);
    $assignment = PieceworkAssignment::factory()
        ->for($employee)
        ->create([
            'product_name' => 'Tugas Borongan Tanpa SPK',
            'target_quantity' => 3,
        ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.attendance-history', $employee))
        ->assertSee('data-piecework-action="damage"', false);

    $this->post(route('admin.piecework-assignments.damage', $assignment), [
        'quantity' => 1,
    ])->assertRedirect();

    expect((int) $assignment->fresh()->completed_quantity)->toBe(0)
        ->and((int) $assignment->fresh()->cancelled_quantity)->toBe(0);
    $this->assertDatabaseHas('employee_damage_events', [
        'employee_id' => $employee->id,
        'piecework_assignment_id' => $assignment->id,
        'product_name' => 'Tugas Borongan Tanpa SPK',
        'order_id' => null,
        'quantity' => 1,
    ]);
});

test('factory attendance assignment quantities are capped by available product work', function () {
    $this->travelTo('2026-11-17 08:15:00');
    $admin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['attendance', 'employees', 'order_products'],
    ]);
    Employee::factory()->create([
        'full_name' => 'Factory Tukang Capacity',
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
    ]);
    Employee::factory()->create([
        'full_name' => 'Factory Borongan Capacity',
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Borongan',
    ]);
    Employee::factory()->create([
        'full_name' => 'Factory Harian Capacity',
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Harian',
    ]);
    $order = Order::create([
        'order_id' => 'ATTENDANCE-CAPACITY',
        'guest_name' => 'Attendance Capacity Guest',
        'total_order' => 1000,
        'status' => 'Proses Produksi',
    ]);
    $order->items()->create([
        'product' => 'Capacity Chair',
        'qty' => 10,
        'qty_completed' => 2,
        'price' => 100,
        'source' => 'Order',
        'status' => 'Produksi',
        'factory_status' => 'Produksi',
        'factory_drawing_image' => 'orders/factory-drawings/capacity-chair.png',
        'factory_sale_price' => 200,
    ]);
    $order->items()->create([
        'product' => 'Capacity Finishing Chair',
        'qty' => 10,
        'qty_completed' => 2,
        'borongan_finished_quantity' => 2,
        'price' => 100,
        'source' => 'Order',
        'status' => 'Finishing',
        'factory_status' => 'Finishing',
        'factory_drawing_image' => 'orders/factory-drawings/capacity-finishing-chair.png',
        'factory_sale_price' => 200,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['work_type' => 'Tukang']))
        ->assertSee('data-available="8"', false)
        ->assertSee('name="target_quantity" min="1" max="8"', false);

    $this->get(route('admin.attendance.index', ['work_type' => 'Borongan']))
        ->assertSee('data-available="2"', false)
        ->assertSee('name="target_quantity" min="1" max="2"', false);

    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('data-available="2"', false)
        ->assertSee('data-finishing-quantity', false);
});

test('employee update rejects the legacy multi-type field', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'full_name' => 'Karyawan Tunggal',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
    ]);
    $this->actingAs($admin)
        ->put(route('admin.employees.update', $employee), [
            'full_name' => $employee->full_name,
            'address' => $employee->address,
            'started_at' => $employee->started_at->toDateString(),
            'status' => 'Aktif',
            'employee_type' => 'Harian',
            'employee_types' => ['Harian', 'Borongan'],
            'daily_wage' => '100,000',
        ])
        ->assertSessionHasErrors('employee_types');

    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
    ]);
});

test('attendance cancellation cannot delete Borongan records', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
    ]);
    $attendance = EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => today()->toDateString(),
        'session' => 'morning',
        'work_type' => 'Borongan',
        'attendance_status' => 'Hadir',
        'attended_at' => now(),
    ]);

    $this->actingAs($admin)
        ->from(route('admin.attendance.index', ['work_type' => 'Borongan']))
        ->delete(route('admin.employees.attendance.cancel', [$employee, $attendance]))
        ->assertRedirect(route('admin.attendance.index', ['work_type' => 'Borongan']))
        ->assertSessionHas('error', 'Hanya absensi Harian berstatus Hadir yang dapat dibatalkan.');

    $this->assertDatabaseHas('employee_attendances', ['id' => $attendance->id]);
});

test('karyawan Borongan tidak dapat dimasukkan melalui endpoint jenis kerja tambahan', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'employee_type' => 'Borongan',
        'daily_wage' => null,
    ]);

    $this->actingAs($admin)
        ->post('/admin/employees/'.$employee->id.'/daily-attendance-overrides')
        ->assertNotFound();
});

test('absensi tepat pada jam mulai tidak dianggap terlambat', function () {
    $this->actingAs(User::factory()->admin()->create());
    $employee = Employee::create([
        'full_name' => 'Tepat Waktu',
        'photo_path' => 'employees/on-time.jpg',
        'address' => 'Alamat',
        'employee_type' => 'Harian',
        'started_at' => today(),
        'status' => 'Aktif',
        'daily_wage' => 100000,
    ]);

    $this->travelTo(today()->setTime(8, 0));
    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Harian',
    ])
        ->assertRedirect();

    $this->travelTo(today()->setTime(12, 0));
    $this->post(route('admin.employees.attendance', [$employee, 'afternoon']), [
        'work_type' => 'Harian',
    ])
        ->assertRedirect();

    $morningAttendance = $employee->attendances()->where('session', 'morning')->firstOrFail();
    $afternoonAttendance = $employee->attendances()->where('session', 'afternoon')->firstOrFail();

    expect($morningAttendance->is_late)->toBeFalse()
        ->and($morningAttendance->late_minutes)->toBe(0)
        ->and($afternoonAttendance->is_late)->toBeFalse()
        ->and($afternoonAttendance->late_minutes)->toBe(0);
});

test('absensi ditolak tepat pada batas penutupan WITA', function () {
    $this->actingAs(User::factory()->admin()->create());
    $employee = Employee::create([
        'full_name' => 'Batas Absensi',
        'photo_path' => 'employees/cutoff.jpg',
        'address' => 'Alamat',
        'employee_type' => 'Harian',
        'started_at' => today(),
        'status' => 'Aktif',
        'daily_wage' => 100000,
    ]);

    $this->travelTo(today()->setTime(8, 59));
    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSeeText('Absensi sesi pertama dibuka pukul 00.00 dan ditutup pukul 09.00 WITA')
        ->assertSee('data-attendance-cutoff="'.today()->format('Y-m-d').'T09:00:00+08:00"', false);

    $this->travelTo(today()->setTime(9, 0));
    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Harian',
    ])
        ->assertRedirect()
        ->assertSessionHas('error', 'Waktu absensi sesi tersebut sudah ditutup pada pukul 09:00 WITA.');

    $this->travelTo(today()->setTime(13, 30));
    $this->post(route('admin.employees.attendance', [$employee, 'afternoon']), [
        'work_type' => 'Harian',
    ])
        ->assertRedirect()
        ->assertSessionHas('error', 'Waktu absensi sesi tersebut sudah ditutup pada pukul 13:30 WITA.');

    $this->assertDatabaseCount('employee_attendances', 0);
});

test('absensi yang dilakukan setelah jam mulai ditandai terlambat dalam zona WITA', function () {
    $this->actingAs(User::factory()->admin()->create());
    $employee = Employee::create([
        'full_name' => 'Terlambat',
        'photo_path' => 'employees/late.jpg',
        'address' => 'Alamat',
        'employee_type' => 'Harian',
        'started_at' => today(),
        'status' => 'Aktif',
        'daily_wage' => 100000,
    ]);

    $this->travelTo(today()->setTime(8, 1));
    $this->post(route('admin.employees.attendance', [$employee, 'morning']), [
        'work_type' => 'Harian',
    ])->assertRedirect();

    $attendance = $employee->attendances()->firstOrFail();

    expect(config('app.timezone'))->toBe('Asia/Makassar')
        ->and($attendance->attended_at->format('H:i'))->toBe('08:01')
        ->and($attendance->is_late)->toBeTrue()
        ->and($attendance->late_minutes)->toBe(1);
});

test('overtime can be recorded without attendance or a time restriction and its hourly rate is reused', function () {
    $admin = User::factory()->factoryAdmin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_FACTORY,
        'started_at' => '2026-11-02',
    ]);
    $this->actingAs($admin);

    $this->travelTo('2026-11-16 09:00:00');
    $this->post(route('admin.employees.overtime', $employee), [
        'overtime_date' => '2026-11-16',
        'overtime_hours' => 1.5,
        'hourly_rate' => 30000,
    ])->assertRedirect()
        ->assertSessionHas('success', 'Jam dan tarif lembur berhasil disimpan.');

    $this->assertDatabaseHas('employees', [
        'id' => $employee->id,
        'overtime_hourly_rate' => 30000,
    ]);

    $this->travelTo('2026-11-17 09:00:00');
    $this->get(route('admin.attendance.index', ['work_type' => 'Harian']))
        ->assertSee('value="30000.00"', false)
        ->assertSeeText('Tambah lembur')
        ->assertDontSee('<details class="employee-overtime-details" open', false);

    $this->post(route('admin.employees.overtime', $employee), [
        'overtime_date' => '2026-11-17',
        'overtime_hours' => 2,
        'hourly_rate' => 30000,
    ])->assertRedirect()
        ->assertSessionHas('success', 'Jam dan tarif lembur berhasil disimpan.');

    $this->assertDatabaseCount('employee_attendances', 0);
    $this->assertDatabaseCount('employee_overtimes', 2);
});

test('employees who only support Borongan cannot record overtime', function () {
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
        'daily_wage' => null,
        'started_at' => '2026-11-02',
    ]);

    $this->actingAs($admin)
        ->post(route('admin.employees.overtime', $employee), [
            'overtime_date' => '2026-11-16',
            'overtime_hours' => 1,
            'hourly_rate' => 20000,
        ])
        ->assertRedirect()
        ->assertSessionHas('error');

    $this->assertDatabaseCount('employee_overtimes', 0);
});
