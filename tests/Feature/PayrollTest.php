<?php

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Models\AttendanceRecord;
use App\Models\Karyawan;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\SettingsSeeder;
use Database\Seeders\TaxTerRateSeeder;
use Inertia\Testing\AssertableInertia as Assert;

test('payroll period calculates employee gross deductions and net salary', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 750_000,
        'gaji_overtime' => 500_000,
        'gaji_shift_malam_satpam' => 100_000,
        'tunjangan_jabatan' => 300_000,
        'tunjangan_housing' => 400_000,
        'tunjangan_skill' => 100_000,
        'thr_amount' => 300_000,
        'thr_period' => '2026-11',
        'gaji_bpjs' => 250_000,
    ]);
    createPayrollMonthAttendance($employee, '2026-11-02', 2);

    $this->actingAs($admin)
        ->post('/admin/payroll', [
            'name' => 'Payroll November 2026',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'pay_date' => '2026-12-01',
            'notes' => 'November payroll',
        ])
        ->assertRedirect();

    $period = PayrollPeriod::query()->firstOrFail();
    $item = PayrollItem::query()->firstOrFail();

    expect($period->total_gross)->toBe(7_850_000)
        ->and($period->period_month)->toBe('2026-11')
        ->and($period->total_deductions)->toBe(0)
        ->and($period->total_net)->toBe(7_850_000)
        ->and($item->bonus)->toBe(0)
        ->and($item->thr_salary)->toBe(300_000)
        ->and($item->gross_salary)->toBe(7_850_000)
        ->and($item->net_salary)->toBe(7_850_000);
});

test('PPh 21 is calculated only for non OS employees', function () {
    $this->seed(TaxTerRateSeeder::class);
    $admin = User::factory()->create(['role' => 8]);
    $nonOs = Karyawan::factory()->create([
        'nip' => 900001,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'outsource' => OutsourceType::NonOs->value,
        'ptkp' => 'TK0',
        'gaji_pokok' => 6_000_000,
        'gaji_bpjs' => 6_000_000,
        'gaji_tetap' => 0,
        'gaji_overtime' => 0,
    ]);
    $os = Karyawan::factory()->create([
        'nip' => 900002,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'outsource' => OutsourceType::Os->value,
        'ptkp' => 'TK0',
        'gaji_pokok' => 6_000_000,
        'gaji_bpjs' => 6_000_000,
        'gaji_tetap' => 0,
        'gaji_overtime' => 0,
    ]);

    $this->actingAs($admin)->post('/admin/payroll', [
        'name' => 'Payroll PPh November 2026',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertRedirect();

    $items = PayrollItem::query()
        ->whereIn('karyawan_id', [$nonOs->id, $os->id])
        ->get()
        ->keyBy('karyawan_id');
    expect($items[$nonOs->id]->pph21)->toBe(45_000)
        ->and($items[$nonOs->id]->ter_category)->toBe('A')
        ->and($items[$os->id]->pph21)->toBe(0)
        ->and($items[$os->id]->tax_status)->toBe('not_applicable_outsourced');
});

test('JP cap and JKK rate settings change payroll BPJS amounts', function () {
    $this->seed(SettingsSeeder::class);
    $admin = User::factory()->create(['role' => 8]);
    Setting::putMany('payroll', [
        'jp_salary_cap' => 10_000_000,
        'jkk_company_rate' => 1.5,
    ]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'outsource' => OutsourceType::Os->value,
        'gaji_pokok' => 8_000_000,
        'gaji_tetap' => 0,
        'gaji_overtime' => 0,
        'gaji_bpjs' => 20_000_000,
        'potongan_jp' => true,
        'potongan_jkk' => true,
    ]);

    $this->actingAs($admin)->post('/admin/payroll', [
        'name' => 'Payroll Setting BPJS November 2026',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertRedirect();

    $item = PayrollItem::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($item->employee_jp)->toBe(100_000)
        ->and($item->company_jkk)->toBe(300_000);
});

test('only leave status is paid while sick and permission reduce payable days', function () {
    $admin = User::factory()->create(['role' => 8]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2026-01-01',
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 0,
        'gaji_overtime' => 0,
    ]);
    createPayrollMonthAttendance($employee, '2026-11-02');

    AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->orderBy('attendance_date')
        ->limit(3)
        ->get()
        ->each(function (AttendanceRecord $record, int $index): void {
            $record->update([
                'status' => $index < 2 ? 'leave' : 'sick',
                'worked_days' => 0,
                'worked_hours' => 0,
            ]);
        });

    $this->actingAs($admin)->post('/admin/payroll', [
        'name' => 'Payroll Cuti November 2026',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertRedirect();

    $item = PayrollItem::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($item->paid_leave_days)->toBe('2.0')
        ->and($item->unpaid_leave_days)->toBe('1.0')
        ->and($item->regular_work_salary)->toBe(4_800_000);
});

test('THR only enters payroll in its configured period', function () {
    $admin = User::factory()->create(['role' => 8]);
    Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_overtime' => 0,
        'thr_amount' => 2_000_000,
        'thr_period' => '2026-11',
    ]);

    $this->actingAs($admin)->post('/admin/payroll', [
        'name' => 'Payroll Oktober 2026',
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
        'pay_date' => '2026-11-01',
    ])->assertRedirect();

    $this->actingAs($admin)->post('/admin/payroll', [
        'name' => 'Payroll November 2026 THR',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertRedirect();

    expect(PayrollItem::query()->orderBy('payroll_period_id')->pluck('thr_salary')->all())
        ->toBe([0, 2_000_000]);
});

test('payroll period moves from draft to processed and paid', function () {
    $admin = User::factory()->create(['role' => 8]);
    Karyawan::factory()->create(['status_karyawan' => KaryawanStatus::Pkwt->value]);
    $period = PayrollPeriod::factory()->create();

    $this->actingAs($admin)
        ->post(route('admin.payroll.process', $period))
        ->assertRedirect();

    expect($period->refresh()->status)->toBe('processed')
        ->and($period->processed_by)->toBe($admin->id);

    $this->actingAs($admin)
        ->post(route('admin.payroll.pay', $period))
        ->assertRedirect();

    expect($period->refresh()->status)->toBe('paid');
});

test('payroll cannot be created without active employees', function () {
    $admin = User::factory()->create(['role' => 8]);

    $this->actingAs($admin)
        ->from('/admin/payroll')
        ->post('/admin/payroll', [
            'name' => 'Empty Payroll',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'pay_date' => '2026-12-01',
        ])
        ->assertSessionHasErrors('name');

    $this->assertDatabaseCount('payroll_periods', 0);
});

test('payroll pages render period details for developers', function () {
    $admin = User::factory()->create(['role' => 8]);
    $period = PayrollPeriod::factory()->create(['name' => 'November Payroll']);
    Karyawan::factory()->create(['status_karyawan' => KaryawanStatus::Pkwt->value]);

    $this->actingAs($admin)
        ->get(route('admin.payroll.show', $period))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Payroll/Show')
            ->where('period.name', 'November Payroll'));
});

test('payroll forbids non developer roles', function (int $role) {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)->get('/admin/payroll')->assertForbidden();
    $this->actingAs($user)->post('/admin/payroll', [
        'name' => 'Forbidden Payroll',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertForbidden();
})->with([
    'supervisor' => [4],
    'admin' => [5],
    'senior admin' => [6],
    'super admin' => [7],
]);

function createPayrollMonthAttendance(
    Karyawan $employee,
    string $startDate,
    int $overtimeHours = 0,
): void {
    $firstOvertime = true;

    for (
        $date = CarbonImmutable::parse($startDate);
        $date->lessThanOrEqualTo(CarbonImmutable::parse('2026-11-30'));
        $date = $date->addDay()
    ) {
        if ($date->isSunday()) {
            continue;
        }

        AttendanceRecord::factory()->for($employee)->create([
            'attendance_date' => $date->toDateString(),
            'status' => 'present',
            'worked_hours' => 8,
            'worked_days' => 1,
            'overtime_hours' => $firstOvertime ? $overtimeHours : 0,
            'has_missing_punch' => false,
        ]);
        $firstOvertime = false;
    }
}
