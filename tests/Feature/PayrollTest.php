<?php

use App\Models\Employee;
use App\Models\EmployeeAttendance;
use App\Models\EmployeeOvertime;
use App\Models\PayrollPayment;
use App\Models\PieceworkItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('deducts cashbond automatically from a salary payment', function () {
    $this->travelTo('2026-11-16 10:00:00');
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'full_name' => 'Karyawan Payroll',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
        'cashbond' => 200000,
        'started_at' => '2026-11-02',
    ]);

    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => '2026-11-02',
        'session' => 'morning',
        'work_type' => 'Harian',
        'daily_pay_amount' => 50000,
        'attended_at' => '2026-11-02 08:00:00',
    ]);
    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => '2026-11-02',
        'session' => 'afternoon',
        'work_type' => 'Borongan',
        'piecework_amount' => 50000,
        'attended_at' => '2026-11-02 13:00:00',
    ]);
    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => '2026-11-03',
        'session' => 'morning',
        'work_type' => 'Harian',
        'daily_pay_amount' => 50000,
        'attended_at' => '2026-11-03 08:00:00',
    ]);

    $payrollPage = $this->actingAs($admin)
        ->get(route('admin.payroll.index', ['period' => '2026-11']))
        ->assertSeeText('Rp 150.000')
        ->assertSeeText('Rp 200.000')
        ->assertDontSee('<th>Sudah Dibayar</th>', false);
    expect(substr_count($payrollPage->getContent(), '<td>Karyawan Payroll</td>'))->toBe(1);

    $this->post(route('admin.payroll.pay', $employee), [
        'period' => '2026-11',
        'salary_payment' => '150,000',
    ])->assertRedirect()
        ->assertSessionHas('success', 'Gaji sebesar Rp 150.000 berhasil dicatat. Cashbond dipotong otomatis Rp 150.000; gaji bersih yang diterima Rp 0.');

    expect((float) $employee->fresh()->cashbond)->toBe(50000.0);
    $this->assertDatabaseHas('payroll_payments', [
        'employee_id' => $employee->id,
        'period' => '2026-11',
        'daily_pay_total' => 100000,
        'piecework_pay_total' => 50000,
        'salary_paid' => 150000,
        'cashbond_paid' => 150000,
        'cashbond_balance_after' => 50000,
        'paid_by_id' => $admin->id,
    ]);

    $this->get(route('admin.payroll.index', ['period' => '2026-11']))
        ->assertSeeText('Rp 150.000')
        ->assertSeeText('Rp 50.000');

    expect((float) PayrollPayment::where('employee_id', $employee->id)->sum('salary_paid'))->toBe(150000.0);
});

it('rejects cashbond payments above the current balance without recording a salary payment', function () {
    $this->travelTo('2026-11-16 10:00:00');
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'cashbond' => 100000,
        'started_at' => '2026-11-02',
    ]);

    EmployeeAttendance::create([
        'employee_id' => $employee->id,
        'attendance_date' => '2026-11-02',
        'session' => 'morning',
        'work_type' => 'Harian',
        'attended_at' => '2026-11-02 08:00:00',
    ]);

    $this->actingAs($admin)
        ->from(route('admin.payroll.index', ['period' => '2026-11']))
        ->post(route('admin.payroll.pay', $employee), [
            'period' => '2026-11',
            'cashbond_payment' => '150,000',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('cashbond_payment');

    expect((float) $employee->fresh()->cashbond)->toBe(100000.0);
    $this->assertDatabaseCount('payroll_payments', 0);
});

it('shows and pays Harian and Borongan salary balances independently', function () {
    $this->travelTo('2026-11-16 10:00:00');
    $admin = User::factory()->admin()->create();
    $harian = Employee::factory()->create([
        'full_name' => 'Karyawan Harian Payroll',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Harian',
        'daily_wage' => 100000,
        'started_at' => '2026-11-02',
    ]);
    $borongan = Employee::factory()->create([
        'full_name' => 'Karyawan Borongan Payroll',
        'business_unit' => User::UNIT_BALI,
        'employee_type' => 'Borongan',
        'daily_wage' => null,
        'started_at' => '2026-11-02',
    ]);

    EmployeeAttendance::create([
        'employee_id' => $harian->id,
        'attendance_date' => '2026-11-02',
        'session' => 'morning',
        'work_type' => 'Harian',
        'daily_pay_amount' => 50000,
        'attended_at' => '2026-11-02 08:00:00',
    ]);
    EmployeeAttendance::create([
        'employee_id' => $borongan->id,
        'attendance_date' => '2026-11-02',
        'session' => 'afternoon',
        'work_type' => 'Borongan',
        'piecework_amount' => 200000,
        'attended_at' => '2026-11-02 12:00:00',
    ]);
    EmployeeOvertime::create([
        'employee_id' => $harian->id,
        'overtime_date' => '2026-11-02',
        'overtime_hours' => 2.5,
        'hourly_rate' => 20000,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.payroll.index', ['period' => '2026-11']))
        ->assertSeeText('Semua')
        ->assertDontSee('<span>Gaji Harian</span>', false)
        ->assertDontSee('<span>Gaji Borongan</span>', false)
        ->assertSeeText('Karyawan Harian Payroll')
        ->assertSeeText('Karyawan Borongan Payroll')
        ->assertSee('<th>Gaji Harian</th>', false)
        ->assertSee('<th>Gaji Borongan</th>', false)
        ->assertViewHas('activeEmployeeCount', 2)
        ->assertViewHas('unpaidSalaryTotal', 300000.0);

    $this->actingAs($admin)
        ->get(route('admin.payroll.index', ['period' => '2026-11', 'salary_type' => 'Harian']))
        ->assertSee('<th>Gaji Harian</th>', false)
        ->assertSee('<th>Lembur</th>', false)
        ->assertDontSee('<th>Gaji Borongan</th>', false)
        ->assertSeeText('Karyawan Harian Payroll')
        ->assertDontSeeText('Karyawan Borongan Payroll')
        ->assertSee('Rp 50.000')
        ->assertViewHas('activeEmployeeCount', 1)
        ->assertViewHas('unpaidSalaryTotal', 100000.0);

    $this->post(route('admin.payroll.pay', $harian), [
        'period' => '2026-11',
        'salary_type' => 'Harian',
        'salary_payment' => 40000,
    ])->assertRedirect();

    $this->assertDatabaseHas('payroll_payments', [
        'employee_id' => $harian->id,
        'daily_salary_paid' => 40000,
        'overtime_pay_total' => 50000,
        'piecework_salary_paid' => 0,
    ]);
    $this->get(route('admin.payroll.index', ['period' => '2026-11', 'salary_type' => 'Harian']))
        ->assertSeeText('Rp 60.000');

    $this->post(route('admin.payroll.pay', $harian), [
        'period' => '2026-11',
        'salary_type' => 'Harian',
        'salary_payment' => 70000,
    ])->assertSessionHasErrors('salary_payment');

    $this->post(route('admin.payroll.pay', $harian), [
        'period' => '2026-11',
        'salary_type' => 'Harian',
        'salary_payment' => '',
        'pay_all' => 1,
    ])->assertRedirect();

    $this->assertDatabaseHas('payroll_payments', [
        'employee_id' => $harian->id,
        'daily_salary_paid' => 60000,
        'piecework_salary_paid' => 0,
    ]);

    $this->get(route('admin.payroll.index', ['period' => '2026-11', 'salary_type' => 'Borongan']))
        ->assertSee('<th>Gaji Borongan</th>', false)
        ->assertDontSee('<th>Gaji Harian</th>', false)
        ->assertSeeText('Karyawan Borongan Payroll')
        ->assertDontSeeText('Karyawan Harian Payroll')
        ->assertSee('Rp 200.000')
        ->assertViewHas('activeEmployeeCount', 1)
        ->assertViewHas('unpaidSalaryTotal', 200000.0);

    $this->post(route('admin.payroll.pay', $borongan), [
        'period' => '2026-11',
        'salary_type' => 'Harian',
        'salary_payment' => 1,
    ])->assertNotFound();

    $this->assertDatabaseMissing('payroll_payments', [
        'employee_id' => $borongan->id,
    ]);

    $this->post(route('admin.payroll.pay', $borongan), [
        'period' => '2026-11',
        'salary_type' => 'Borongan',
    ])->assertRedirect();

    $this->assertDatabaseHas('payroll_payments', [
        'employee_id' => $borongan->id,
        'daily_salary_paid' => 0,
        'piecework_salary_paid' => 200000,
    ]);
});

it('excludes Izin and Alpa sessions from payroll even if stale pay values remain', function () {
    $this->travelTo('2026-11-16 10:00:00');
    $admin = User::factory()->admin()->create();
    $employee = Employee::factory()->create([
        'business_unit' => User::UNIT_BALI,
        'daily_wage' => 100000,
        'started_at' => '2026-11-02',
    ]);

    foreach ([
        ['2026-11-02', 'Hadir', 50000],
        ['2026-11-03', 'Izin', 70000],
        ['2026-11-04', 'Alpa', 60000],
    ] as [$date, $status, $payAmount]) {
        EmployeeAttendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => $date,
            'session' => 'morning',
            'work_type' => 'Harian',
            'attendance_status' => $status,
            'daily_pay_amount' => $payAmount,
            'attended_at' => "{$date} 08:00:00",
        ]);
    }

    $this->actingAs($admin)
        ->get(route('admin.payroll.index', ['period' => '2026-11', 'salary_type' => 'Harian']))
        ->assertSeeText('Rp 50.000')
        ->assertDontSeeText('Rp 180.000');

    $this->post(route('admin.payroll.pay', $employee), [
        'period' => '2026-11',
        'salary_type' => 'Harian',
    ])->assertRedirect();

    $this->assertDatabaseHas('payroll_payments', [
        'employee_id' => $employee->id,
        'daily_pay_total' => 50000,
        'salary_paid' => 50000,
    ]);
});

it('shows and pays Tukang production wages on their own payroll page', function () {
    $this->travelTo('2026-11-16 10:00:00');
    $factoryAdmin = User::factory()->factoryAdmin()->create([
        'accessible_menus' => ['employees'],
    ]);
    $tukang = Employee::factory()->create([
        'full_name' => 'Factory Tukang Payroll',
        'business_unit' => User::UNIT_FACTORY,
        'employee_type' => 'Tukang',
        'daily_wage' => null,
        'started_at' => '2026-11-02',
    ]);
    $harian = Employee::factory()->create([
        'full_name' => 'Factory Harian Payroll',
        'business_unit' => User::UNIT_FACTORY,
        'started_at' => '2026-11-02',
    ]);
    PieceworkItem::create([
        'employee_id' => $tukang->id,
        'work_stage' => 'production',
        'product_name' => 'Tukang production item',
        'quantity' => 2,
        'unit_price' => 15000,
        'line_total' => 30000,
        'target_deadline' => '2026-11-30',
    ]);
    PieceworkItem::create([
        'employee_id' => $harian->id,
        'product_name' => 'Harian standalone item',
        'quantity' => 1,
        'unit_price' => 8000,
        'line_total' => 8000,
        'target_deadline' => '2026-11-30',
    ]);

    $this->actingAs($factoryAdmin)
        ->get(route('admin.payroll.index', ['period' => '2026-11']))
        ->assertSeeText('Factory Tukang Payroll')
        ->assertSeeText('Factory Harian Payroll')
        ->assertViewHas('activeEmployeeCount', 2)
        ->assertViewHas('unpaidSalaryTotal', 38000.0);

    $this->actingAs($factoryAdmin)
        ->get(route('admin.payroll.index', [
            'period' => '2026-11',
            'salary_type' => 'Tukang',
        ]))
        ->assertSeeText('Penggajian Tukang')
        ->assertSeeText('Factory Tukang Payroll')
        ->assertDontSeeText('Factory Harian Payroll')
        ->assertSee('<th>Gaji Tukang</th>', false)
        ->assertViewHas('unpaidSalaryTotal', 30000.0)
        ->assertViewHas('summaries', fn (array $summaries): bool => $summaries[$tukang->id]['salary_due'] === 30000.0);

    $this->post(route('admin.payroll.pay', $tukang), [
        'period' => '2026-11',
        'salary_type' => 'Tukang',
        'salary_payment' => 10000,
    ])->assertRedirect()
        ->assertSessionHas('success', 'Gaji sebesar Rp 10.000 berhasil dicatat.');

    $this->assertDatabaseHas('payroll_payments', [
        'employee_id' => $tukang->id,
        'period' => '2026-11',
        'daily_salary_paid' => 0,
        'piecework_salary_paid' => 10000,
        'salary_paid' => 10000,
    ]);

    $this->get(route('admin.payroll.index', [
        'period' => '2026-11',
        'salary_type' => 'Tukang',
    ]))
        ->assertViewHas('summaries', fn (array $summaries): bool => $summaries[$tukang->id]['salary_due'] === 20000.0)
        ->assertViewHas('unpaidSalaryTotal', 20000.0);
});
