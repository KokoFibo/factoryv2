<?php

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Models\AttendanceRecord;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\PayrollAdjustment;
use App\Models\PayrollAttendanceExemption;
use App\Models\PayrollItem;
use App\Models\PayrollVariable;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('developer can create update and delete payroll attendance exemptions', function () {
    $developer = User::factory()->create(['role' => 8]);
    $employee = monthlyExemptionEmployee();

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.attendance-exemptions.store'), exemptionPayload($employee))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $exemption = PayrollAttendanceExemption::query()->firstOrFail();

    $this->actingAs($developer)
        ->put(
            route('admin.developer-settings.attendance-exemptions.update', $exemption),
            exemptionPayload($employee, [
                'reason' => 'Diperbarui developer',
                'notes' => 'Catatan baru',
            ]),
        )
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($exemption->refresh()->reason)->toBe('Diperbarui developer')
        ->and($exemption->notes)->toBe('Catatan baru');

    $this->actingAs($developer)
        ->delete(route('admin.developer-settings.attendance-exemptions.destroy', $exemption))
        ->assertRedirect();

    $this->assertModelMissing($exemption);
});

test('non developer cannot manage payroll attendance exemptions', function () {
    $superAdmin = User::factory()->create(['role' => 7]);
    $employee = monthlyExemptionEmployee();

    $this->actingAs($superAdmin)
        ->post(
            route('admin.developer-settings.attendance-exemptions.store'),
            exemptionPayload($employee),
        )
        ->assertForbidden();
});

test('exemption rejects hourly employees and overlapping active periods', function () {
    $developer = User::factory()->create(['role' => 8]);
    $hourly = monthlyExemptionEmployee([
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($developer)
        ->post(
            route('admin.developer-settings.attendance-exemptions.store'),
            exemptionPayload($hourly),
        )
        ->assertSessionHasErrors('karyawan_id');

    $monthly = monthlyExemptionEmployee();
    PayrollAttendanceExemption::query()->create([
        ...exemptionPayload($monthly),
        'created_by' => $developer->id,
        'updated_by' => $developer->id,
    ]);

    $this->actingAs($developer)
        ->post(
            route('admin.developer-settings.attendance-exemptions.store'),
            exemptionPayload($monthly, [
                'starts_on' => '2026-11-15',
                'ends_on' => '2026-12-15',
            ]),
        )
        ->assertSessionHasErrors('starts_on');

    expect(PayrollAttendanceExemption::query()->count())->toBe(1);
});

test('payroll exemption ignores punches and pays full salary without overtime or night shift', function () {
    $admin = User::factory()->create(['role' => 8]);
    $securityPosition = Jabatan::factory()->create([
        'id' => 17,
        'name' => 'Security',
    ]);
    $employee = monthlyExemptionEmployee([
        'gaji_pokok' => 5_000_000,
        'gaji_tetap' => 250_000,
        'gaji_overtime' => 500_000,
        'gaji_shift_malam_satpam' => 400_000,
        'jabatan_id' => $securityPosition->id,
        'outsource' => OutsourceType::Os->value,
    ]);
    PayrollAttendanceExemption::query()->create([
        ...exemptionPayload($employee),
        'created_by' => $admin->id,
        'updated_by' => $admin->id,
    ]);
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-03',
        'status' => 'absent',
        'worked_hours' => 0,
        'worked_days' => 0,
        'overtime_hours' => 5,
        'night_shift_allowance' => 3,
        'has_missing_punch' => true,
    ]);
    $bonus = PayrollVariable::query()->create(['type' => 'bonus', 'name' => 'Bonus Kinerja']);
    $deduction = PayrollVariable::query()->create(['type' => 'deduction', 'name' => 'Seragam']);
    PayrollAdjustment::query()->create([
        'karyawan_id' => $employee->id,
        'payroll_variable_id' => $bonus->id,
        'type' => 'bonus',
        'name' => $bonus->name,
        'amount' => 100_000,
        'schedule_type' => 'one_time',
        'start_date' => '2026-11-10',
        'end_date' => '2026-11-10',
        'is_active' => true,
    ]);
    PayrollAdjustment::query()->create([
        'karyawan_id' => $employee->id,
        'payroll_variable_id' => $deduction->id,
        'type' => 'deduction',
        'name' => $deduction->name,
        'amount' => 50_000,
        'schedule_type' => 'one_time',
        'start_date' => '2026-11-10',
        'end_date' => '2026-11-10',
        'is_active' => true,
    ]);

    $this->actingAs($admin)->post(route('admin.payroll.store'), [
        'name' => 'Payroll Exemption November 2026',
        'start_date' => '2026-11-01',
        'end_date' => '2026-11-30',
        'pay_date' => '2026-12-01',
    ])->assertRedirect();

    $item = PayrollItem::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($item->attendance_exempt)->toBeTrue()
        ->and($item->attendance_exempt_reason)->toBe('Karyawan tanpa presensi')
        ->and($item->regular_work_salary)->toBe(5_000_000)
        ->and($item->fixed_salary)->toBe(250_000)
        ->and($item->overtime_salary)->toBe(0)
        ->and($item->night_shift_salary)->toBe(0)
        ->and($item->missing_punch_penalty)->toBe(0)
        ->and($item->bonus)->toBe(100_000)
        ->and($item->other_deduction)->toBe(50_000);
});

test('exempt employees are hidden from attendance rows not attending count and anomaly scan', function () {
    $admin = User::factory()->create(['role' => 5]);
    $exempt = monthlyExemptionEmployee(['nip' => 810001]);
    $normal = monthlyExemptionEmployee(['nip' => 810002]);
    PayrollAttendanceExemption::query()->create([
        ...exemptionPayload($exempt),
        'created_by' => $admin->id,
        'updated_by' => $admin->id,
    ]);
    AttendanceRecord::factory()->for($exempt)->create([
        'attendance_date' => '2026-11-03',
        'status' => 'absent',
        'worked_hours' => 0,
        'worked_days' => 0,
        'has_missing_punch' => true,
    ]);
    $this->withoutVite();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-03',
            'not_attending_only' => 1,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('stats.notAttending', 1)
            ->has('records.data', 1)
            ->where('records.data.0.employee.nip', $normal->nip));

    $this->actingAs($admin)
        ->postJson(route('admin.attendance.anomalies'), [
            'start_date' => '2026-11-03',
            'end_date' => '2026-11-03',
        ])
        ->assertOk()
        ->assertJsonPath('summary.records', 0);
});

function monthlyExemptionEmployee(array $overrides = []): Karyawan
{
    return Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'metode_penggajian' => PayrollMethod::Monthly->value,
        'tanggal_bergabung' => '2026-01-01',
        ...$overrides,
    ]);
}

/**
 * @return array<string, mixed>
 */
function exemptionPayload(Karyawan $employee, array $overrides = []): array
{
    return [
        'karyawan_id' => $employee->id,
        'starts_on' => '2026-11-01',
        'ends_on' => '2026-11-30',
        'is_active' => true,
        'reason' => 'Karyawan tanpa presensi',
        'notes' => null,
        ...$overrides,
    ];
}
