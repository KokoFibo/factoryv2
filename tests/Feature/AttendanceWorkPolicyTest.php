<?php

use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Models\AttendanceRecord;
use App\Models\CalendarOverride;
use App\Models\Company;
use App\Models\Department;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\NationalHoliday;
use App\Models\SpecialWorkSchedule;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function attendancePolicyEmployee(
    OutsourceType $outsource,
    PayrollMethod $payrollMethod,
): Karyawan {
    $department = Department::factory()->create(['name' => 'Production']);
    $position = Jabatan::factory()->create(['name' => 'General Worker']);

    return Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
        'outsource' => $outsource->value,
        'metode_penggajian' => $payrollMethod->value,
    ]);
}

function attendancePolicyPayload(
    Karyawan $employee,
    string $date,
    array $punches,
): array {
    return [
        'karyawan_id' => $employee->id,
        'attendance_date' => $date,
        'status' => 'present',
        'first_in' => $punches[0] ?? null,
        'first_out' => $punches[1] ?? null,
        'second_in' => $punches[2] ?? null,
        'second_out' => $punches[3] ?? null,
        'overtime_in' => $punches[4] ?? null,
        'overtime_out' => $punches[5] ?? null,
    ];
}

test('hourly OS Friday work subtracts each rounded late and early slot', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['08:00', '11:30', '13:00', '15:30'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe('5.5')
        ->standard_work_hours->toBe('7.5')
        ->overtime_hours->toBe('0.0')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->early_leave_minutes->toBe(90)
        ->requires_review->toBeFalse();
});

test('general Friday day deducts one rounded hour for checkout at 16:59', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['08:00', '11:30', '13:03', '16:59'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe('6.5')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->early_leave_minutes->toBe(1)
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 7.5 jam - total potongan 1 jam (second out 1 jam) = 6.5 jam.',
        );
});

test('early first out deducts hourly hours while monthly keeps the schedule maximum', function (
    OutsourceType $outsource,
    PayrollMethod $payrollMethod,
    string $expectedWorkedHours,
    bool $shouldDeduct,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee($outsource, $payrollMethod);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['07:35', '10:59', '11:45', '17:00'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe($expectedWorkedHours)
        ->status->toBe('present')
        ->late_minutes->toBe(0);

    if ($shouldDeduct) {
        expect($record->comparison_notes)->toContain(
            'Jam kerja reguler: maksimum 8 jam - total potongan 1 jam (first out 1 jam) = 7 jam.',
        );
    } else {
        expect($record->comparison_notes)->toContain(
            'Karyawan bulanan: jam kerja reguler memakai maksimum jadwal; keterlambatan dan keluar cepat tidak mengurangi jam kerja.',
        );
    }
})->with([
    'hourly OS' => [OutsourceType::Os, PayrollMethod::Hourly, '7.0', true],
    'monthly non OS' => [OutsourceType::NonOs, PayrollMethod::Monthly, '8.0', false],
]);

test('first out at the earliest break start does not cut regular work hours', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['08:00', '11:00', '12:00', '17:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('8.0')
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 8 jam - total potongan 0 jam = 8 jam.',
        );
});

test('general night shift allowance requires on-time first out and second out', function (
    string $firstOut,
    string $secondOut,
    string $expectedNote,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['20:00', $firstOut, '00:00', $secondOut],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->night_shift_allowance->toBe('0.0')
        ->comparison_notes->toContain($expectedNote);
})->with([
    'early first out' => [
        '22:59',
        '05:00',
        'Allowance shift malam tidak diberikan karena first out lebih cepat dari jadwal istirahat.',
    ],
    'early second out' => [
        '23:00',
        '04:59',
        'Allowance shift malam tidak diberikan karena second out lebih cepat dari jadwal pulang.',
    ],
]);

test('general night segments follow the day rule across Sunday through Friday and break choices', function (
    string $date,
    string $firstOut,
    string $secondIn,
    string $expectedWorkedHours,
    string $expectedHolidayHours,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                $date,
                ['20:00', $firstOut, $secondIn, '04:59'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->worked_hours->toBe($expectedWorkedHours)
        ->holiday_worked_hours->toBe($expectedHolidayHours)
        ->early_leave_minutes->toBe(1)
        ->night_shift_allowance->toBe('0.0');
})->with([
    'sunday 23:30 break' => ['2026-11-22', '23:30', '00:30', '0.0', '14.0'],
    'monday 23:00 break' => ['2026-11-23', '23:00', '00:00', '7.0', '0.0'],
    'tuesday 23:30 break' => ['2026-11-24', '23:30', '00:30', '7.0', '0.0'],
    'wednesday 00:00 break' => ['2026-11-25', '00:00', '01:00', '7.0', '0.0'],
    'thursday 23:30 break' => ['2026-11-26', '23:30', '00:30', '7.0', '0.0'],
    'friday 23:30 break' => ['2026-11-27', '23:30', '00:30', '7.0', '0.0'],
]);

test('general Friday night uses half-hour pre-break rounding and full-hour checkout rounding', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-27',
                ['19:46', '23:36', '00:17', '05:59'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('0.5')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->night_shift_allowance->toBe('1.0');
});

test('general Saturday day and night use the same segment rules as weekdays', function (
    string $shift,
    string $firstIn,
    string $firstOut,
    string $secondIn,
    string $secondOut,
    string $expectedWorkedHours,
    string $expectedNightAllowance,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-21',
                [$firstIn, $firstOut, $secondIn, $secondOut],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe($shift)
        ->standard_work_hours->toBe('6.0')
        ->worked_hours->toBe($expectedWorkedHours)
        ->overtime_hours->toBe('0.0')
        ->night_shift_allowance->toBe($expectedNightAllowance);
})->with([
    'day first break' => ['day', '08:00', '11:00', '12:00', '15:00', '6.0', '0.0'],
    'day last break' => ['day', '08:00', '12:00', '13:00', '15:00', '6.0', '0.0'],
    'day early checkout' => ['day', '08:00', '11:00', '12:00', '14:59', '5.0', '0.0'],
    'night first break' => ['night', '17:00', '20:30', '21:30', '00:00', '6.0', '1.0'],
    'night last break' => ['night', '17:00', '21:00', '22:00', '00:00', '6.0', '1.0'],
    'night early checkout' => ['night', '17:00', '20:30', '21:30', '23:59', '5.0', '0.0'],
]);

test('general Saturday late second in is capped at five regular hours on both shifts', function (
    string $shift,
    string $firstIn,
    string $firstOut,
    string $secondIn,
    string $secondOut,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-21',
                [$firstIn, $firstOut, $secondIn, $secondOut],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe($shift)
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->standard_work_hours->toBe('6.0')
        ->worked_hours->toBe('5.0')
        ->night_shift_allowance->toBe('0.0')
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 6 jam - total potongan 1 jam (second in 1 jam) = 5 jam.',
        );
})->with([
    'saturday day' => ['day', '08:00', '11:30', '12:34', '15:00'],
    'saturday night' => ['night', '17:00', '20:30', '21:34', '00:00'],
]);

test('general Saturday late first in stays capped at five regular hours on both shifts', function (
    string $shift,
    string $firstIn,
    string $firstOut,
    string $secondIn,
    string $secondOut,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-21',
                [$firstIn, $firstOut, $secondIn, $secondOut],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe($shift)
        ->status->toBe('late')
        ->late_minutes->toBe(34)
        ->standard_work_hours->toBe('6.0')
        ->worked_hours->toBe('5.0')
        ->night_shift_allowance->toBe('0.0');
})->with([
    'saturday day' => ['day', '08:34', '11:00', '12:00', '15:00'],
    'saturday night' => ['night', '17:34', '20:30', '21:30', '00:00'],
]);

test('general weekday work sums the rounded duration of every late and early slot', function (
    string $shift,
    string $firstIn,
    string $firstOut,
    string $secondIn,
    string $secondOut,
    string $expectedNightAllowance,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-23',
                [$firstIn, $firstOut, $secondIn, $secondOut],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe($shift)
        ->standard_work_hours->toBe('8.0')
        ->worked_hours->toBe('4.0')
        ->late_minutes->toBe(8)
        ->night_shift_allowance->toBe($expectedNightAllowance)
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 8 jam - total potongan 4 jam (first in 1 jam, first out 1 jam, second in 1 jam, second out 1 jam) = 4 jam.',
        );
})->with([
    'monday day' => ['day', '08:04', '10:59', '12:04', '16:59', '0.0'],
    'monday night' => ['night', '20:04', '22:59', '00:04', '04:59', '0.0'],
]);

test('general employee rounds each slot up before summing work hour deductions', function (
    array $punches,
    string $expectedWorkedHours,
    string $expectedNote,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, '2026-11-23', $punches),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe($expectedWorkedHours)
        ->comparison_notes->toContain($expectedNote);
})->with([
    'late arrival 1 hour 53 minutes' => [
        ['09:53', '11:00', '11:59', '17:00'],
        '6.0',
        'Jam kerja reguler: maksimum 8 jam - total potongan 2 jam (first in 2 jam) = 6 jam.',
    ],
    'four slots summed after individual rounding' => [
        ['09:53', '11:10', '12:40', '16:30'],
        '3.0',
        'Jam kerja reguler: maksimum 8 jam - total potongan 5 jam (first in 2 jam, first out 1 jam, second in 1 jam, second out 1 jam) = 3 jam.',
    ],
]);

test('hourly first in uses hourly tolerance and deducts work from the credited start', function (
    string $date,
    array $punches,
    string $expectedShift,
    string $expectedWorkedHours,
    string $expectedOvertimeHours,
    int $expectedLateMinutes,
    string $expectedNote,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, $date, $punches),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->shift->toBe($expectedShift)
        ->status->toBe('late')
        ->late_minutes->toBe($expectedLateMinutes)
        ->worked_hours->toBe($expectedWorkedHours)
        ->overtime_hours->toBe($expectedOvertimeHours)
        ->requires_review->toBeFalse()
        ->comparison_notes->toContain($expectedNote);
})->with([
    'regular day within tolerance after nine' => [
        '2026-11-19',
        ['09:01', '12:02', '12:53', '18:02'],
        'day',
        '7.0',
        '1.0',
        61,
        'Jam kerja reguler: maksimum 8 jam - total potongan 1 jam (first in 1 jam) = 7 jam.',
    ],
    'regular day beyond tolerance after nine' => [
        '2026-11-19',
        ['09:04', '12:02', '12:53', '18:02'],
        'day',
        '6.0',
        '1.0',
        64,
        'Jam kerja reguler: maksimum 8 jam - total potongan 2 jam (first in 2 jam) = 6 jam.',
    ],
    'regular night within tolerance after nine' => [
        '2026-11-19',
        ['21:01', '23:00', '00:00', '05:00'],
        'night',
        '7.0',
        '0.0',
        61,
        'Jam kerja reguler: maksimum 8 jam - total potongan 1 jam (first in 1 jam) = 7 jam.',
    ],
    'friday day within tolerance after nine' => [
        '2026-11-20',
        ['09:01', '11:30', '13:00', '18:02'],
        'day',
        '6.5',
        '1.0',
        61,
        'Jam kerja reguler: maksimum 7.5 jam - total potongan 1 jam (first in 1 jam) = 6.5 jam.',
    ],
    'saturday day within tolerance after nine' => [
        '2026-11-21',
        ['09:01', '11:00', '12:00', '18:00'],
        'day',
        '5.0',
        '3.0',
        61,
        'Jam kerja reguler: maksimum 6 jam - total potongan 1 jam (first in 1 jam) = 5 jam.',
    ],
]);

test('qc aging first in uses hourly tolerance for full-four-punch attendance', function (
    string $firstIn,
    string $creditedStart,
    int $penaltyHours,
    string $expectedWorkedHours,
    int $expectedLateMinutes,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $position = Jabatan::factory()->create(['name' => 'QC Aging Staff']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                [$firstIn, '11:00', '12:00', '17:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->schedule_profile->toBe('qc_aging')
        ->status->toBe('late')
        ->late_minutes->toBe($expectedLateMinutes)
        ->worked_hours->toBe($expectedWorkedHours)
        ->comparison_notes->toContain(
            "QC Aging: first in melewati toleransi; jam mulai diakui {$creditedStart}, jam kerja reguler dipotong {$penaltyHours} jam.",
        );
})->with([
    'within tolerance after nine' => ['09:01', '09:00', 1, '7.0', 61],
    'beyond tolerance after nine' => ['09:04', '10:00', 2, '6.0', 64],
]);

test('QC Aging non-monthly deducts the rounded duration of late and early slots', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging Staff']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-23',
                ['09:53', '10:30', '11:30', '17:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->schedule_profile->toBe('qc_aging')
        ->worked_hours->toBe('5.0')
        ->comparison_notes->toContain(
            'QC Aging: first in melewati toleransi; jam mulai diakui 10:00, jam kerja reguler dipotong 2 jam.',
        )
        ->comparison_notes->toContain(
            'First out lebih cepat dari jadwal istirahat: jam kerja reguler dipotong 1 jam.',
        );
});

test('general employee late break return uses the nearest first out window even beyond grace', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-23',
                ['08:00', '11:43', '14:04', '17:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->status->toBe('late')
        ->late_minutes->toBe(94)
        ->worked_hours->toBe('6.0')
        ->requires_review->toBeFalse()
        ->comparison_notes->toContain('Terlambat masuk istirahat 94 menit.')
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 8 jam - total potongan 2 jam (second in 2 jam) = 6 jam.',
        );
});

test('general punches outside every scheduled break window require review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-23',
                ['08:00', '14:00', '14:30', '17:00'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->requires_review->toBeTrue()
        ->worked_hours->toBe('8.0')
        ->comparison_notes->toContain(
            'Jendela istirahat tidak cocok dengan pedoman jadwal',
        );
});

test('early first out and second out each deduct their own rounded hour', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-12-03',
                ['07:39', '10:59', '11:59', '16:59'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe('6.0')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->comparison_notes->toContain('Checkout 1 menit lebih awal.')
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 8 jam - total potongan 2 jam (first out 1 jam, second out 1 jam) = 6 jam.',
        );
});

test('night early second out uses the same rounded-segment calculation without another cut', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['20:00', '22:59', '00:00', '04:59'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->worked_hours->toBe('6.0')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->comparison_notes->toContain('Checkout 1 menit lebih awal.')
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 8 jam - total potongan 2 jam (first out 1 jam, second out 1 jam) = 6 jam.',
        );
});

test('night work rounds each actual segment down before adding them', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-12-03',
                ['19:29', '00:03', '00:51', '04:59'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->worked_hours->toBe('7.0')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 8 jam - total potongan 1 jam (second out 1 jam) = 7 jam.',
        );
});

test('hourly OS employee late arrival is rounded to the next credited hour', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['08:04', '11:30', '13:00', '15:30'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe('4.5')
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->late_penalty_hours->toBeNull()
        ->requires_review->toBeFalse();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-20']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.status_label', 'Terlambat')
            ->where('records.data.0.late_fields', ['first_in', 'second_out']));
});

test('friday day shift keeps a half-hour regular result after lateness', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['08:04', '11:30', '13:00', '17:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('6.5')
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->requires_review->toBeFalse();
});

test('hourly OS early arrival never starts credited work before the day schedule', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['06:01', '11:30', '13:00', '15:30'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('5.5')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->requires_review->toBeFalse();
});

test('hourly OS early arrival never starts credited work before the night schedule', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['18:01', '23:00', '00:00', '03:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->shift->toBe('night')
        ->worked_hours->toBe('6.0')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->requires_review->toBeFalse();
});

test('monthly employee keeps the schedule maximum and still marks lateness and early checkout blue', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::NonOs, PayrollMethod::Monthly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['08:04', '11:30', '13:00', '15:30'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe('7.5')
        ->overtime_hours->toBe('0.0')
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->late_penalty_hours->toBeNull()
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeFalse();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-20']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.status_label', 'Terlambat')
            ->where('records.data.0.late_fields', ['first_in', 'second_out']));
});

test('monthly employee with a partial punch pair gets maximum hours and review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Monthly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-12-03',
                ['06:52', '12:30', null, null],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('8.0')
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue();
});

test('hourly partial punch pairs use credited first or second start and require review', function (
    string $date,
    array $punches,
    string $expectedWorkedHours,
    int $expectedLateMinutes,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, $date, $punches),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe($expectedWorkedHours)
        ->overtime_hours->toBe('0.0')
        ->late_minutes->toBe($expectedLateMinutes)
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue();
})->with([
    'morning two hours' => ['2026-11-19', ['08:00', '10:00', null, null], '2.0', 0],
    'morning four hours' => ['2026-11-19', ['08:00', '12:00', null, null], '4.0', 0],
    'afternoon three hours' => ['2026-11-19', [null, null, '12:00', '15:00'], '3.0', 0],
    'afternoon five hours' => ['2026-11-19', [null, null, '12:00', '17:00'], '5.0', 0],
    'afternoon second in after tolerance uses next hour' => ['2026-11-19', [null, null, '12:15', '15:45'], '2.8', 0],
    'friday afternoon second in after tolerance uses next hour' => ['2026-11-20', [null, null, '12:15', '15:45'], '2.8', 0],
    'friday morning with forty five minutes' => ['2026-11-20', ['08:00', '10:45', null, null], '2.5', 0],
    'friday late arrival rounds to thirty minutes' => ['2026-11-20', ['08:15', '10:45', null, null], '1.5', 15],
    'friday afternoon starts at exact hour' => ['2026-11-20', [null, null, '13:00', '15:45'], '2.8', 0],
    'friday night second in after tolerance uses next hour' => ['2026-11-20', [null, null, '00:30', '03:00'], '2.0', 0],
    'afternoon second in within tolerance keeps the hour' => ['2026-11-19', [null, null, '13:03', '17:00'], '4.0', 0],
    'afternoon second in beyond tolerance uses next hour' => ['2026-11-19', [null, null, '13:04', '17:00'], '3.0', 0],
    'first in within tolerance uses schedule start' => ['2026-11-19', ['08:03', '10:45', null, null], '2.0', 0],
    'first in beyond tolerance uses next hour' => ['2026-11-19', ['08:15', '10:45', null, null], '1.0', 15],
    'first in and first out only keeps legacy work rounding' => ['2026-11-19', ['09:01', '12:00', null, null], '2.0', 61],
]);

test('second in and second out use the nearest break, credited start, and checkout overtime', function (
    string $date,
    array $punches,
    string $expectedWorkedHours,
    string $expectedOvertimeHours,
    string $expectedStart,
    string $expectedBreak,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, $date, $punches),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->worked_hours->toBe($expectedWorkedHours)
        ->overtime_hours->toBe($expectedOvertimeHours)
        ->late_minutes->toBe(0)
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain("Jam mulai efektif second in: {$expectedStart}.")
        ->comparison_notes->toContain($expectedBreak);
})->with([
    'regular day' => [
        '2026-11-19',
        [null, null, '13:30', '18:00'],
        '3.0',
        '1.0',
        '14:00',
        'Kelompok istirahat terdekat: Istirahat 3 12:00-13:00.',
    ],
    'regular night' => [
        '2026-11-19',
        [null, null, '00:30', '06:00'],
        '4.0',
        '1.0',
        '01:00',
        'Kelompok istirahat terdekat: Istirahat 2 23:30-00:30.',
    ],
    'friday day' => [
        '2026-11-20',
        [null, null, '13:30', '18:00'],
        '3.0',
        '1.0',
        '14:00',
        'Kelompok istirahat terdekat: Istirahat 1 11:30-13:00.',
    ],
    'friday night' => [
        '2026-11-20',
        [null, null, '00:30', '06:00'],
        '4.0',
        '1.0',
        '01:00',
        'Kelompok istirahat terdekat: Istirahat 2 23:30-00:30.',
    ],
    'saturday day' => [
        '2026-11-21',
        [null, null, '13:30', '18:00'],
        '1.0',
        '3.0',
        '14:00',
        'Kelompok istirahat terdekat: Istirahat 3 12:00-13:00.',
    ],
    'saturday night' => [
        '2026-11-21',
        [null, null, '22:30', '05:00'],
        '1.0',
        '5.0',
        '23:00',
        'Kelompok istirahat terdekat: Istirahat 2 21:00-22:00.',
    ],
]);

test('qc aging second in and second out use the QC checkout boundary for Saturday shifts', function (
    string $date,
    array $punches,
    string $expectedWorkedHours,
    string $expectedOvertimeHours,
    string $expectedStart,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging Staff']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, $date, $punches),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->schedule_profile->toBe('qc_aging')
        ->worked_hours->toBe($expectedWorkedHours)
        ->overtime_hours->toBe($expectedOvertimeHours)
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain("Jam mulai efektif second in: {$expectedStart}.");
})->with([
    'saturday day' => [
        '2026-11-21',
        [null, null, '13:30', '18:00'],
        '1.0',
        '3.0',
        '14:00',
    ],
    'saturday night' => [
        '2026-11-21',
        [null, null, '23:30', '05:00'],
        '3.0',
        '2.0',
        '00:00',
    ],
]);

test('hourly QC Aging second in and second out pairs use the credited start and require review', function (
    string $date,
    array $punches,
    string $expectedWorkedHours,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging Staff']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, $date, $punches),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->schedule_profile->toBe('qc_aging')
        ->worked_hours->toBe($expectedWorkedHours)
        ->overtime_hours->toBe('0.0')
        ->requires_review->toBeTrue();
})->with([
    'monday morning pair with late arrival' => ['2026-11-23', ['08:15', '10:45', null, null], '1.0'],
    'monday afternoon second in after tolerance uses next hour' => ['2026-11-23', [null, null, '12:15', '15:45'], '2.8'],
    'friday afternoon second in after tolerance uses next hour' => ['2026-11-20', [null, null, '12:15', '15:45'], '2.8'],
]);

test('monthly employee with first in and second out is calculated without review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Monthly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['08:00', null, null, '15:30'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('7.5')
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeFalse();
});

test('monthly night employee with second in and second out calculates until checkout and requires review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Monthly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                [null, null, '00:00', '03:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->shift->toBe('night')
        ->worked_hours->toBe('3.0')
        ->overtime_hours->toBe('0.0')
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue();
});

test('monthly employee with only first out and second in gets maximum hours and review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Monthly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                [null, '23:00', '00:00', null],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('8.0')
        ->requires_review->toBeTrue();
});

test('monthly employee with three punches gets maximum hours and review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Monthly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['08:00', '11:30', '13:00', null],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('7.5')
        ->requires_review->toBeTrue();
});

test('hourly and monthly employees calculate two-punch work pairs and overtime with review', function (
    string $payrollMethod,
    array $punches,
    string $expectedWorkedHours,
) {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(
        OutsourceType::Os,
        PayrollMethod::from($payrollMethod),
    );

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, '2026-11-19', $punches),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe($expectedWorkedHours)
        ->overtime_hours->toBe('1.0')
        ->requires_review->toBeTrue();
})->with([
    'hourly first in and first out' => ['hourly', ['08:00', '18:00', null, null], '8.0'],
    'monthly first in and first out' => ['monthly', ['08:00', '18:00', null, null], '8.0'],
    'hourly second in and second out' => ['hourly', [null, null, '13:00', '18:00'], '4.0'],
    'monthly second in and second out' => ['monthly', [null, null, '13:00', '18:00'], '4.0'],
]);

test('hourly employee with first in and second out gets the friday maximum and review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, '2026-11-20', ['08:00', null, null, '17:00']),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('7.5')
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue();
});

test('hourly employee with only first in and second out gets maximum regular hours plus overtime and review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, '2026-11-19', ['08:00', null, null, '18:00']),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('1.0')
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue();
});

test('monthly QC Aging keeps maximum regular hours and adds overtime while marking deviations blue', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['08:04', '11:00', '12:04', '15:59', '18:00', '20:43'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('qc_aging')
        ->status->toBe('late')
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('2.5')
        ->requires_review->toBeFalse()
        ->comparison_notes->toContain(
            'Karyawan bulanan: jam kerja reguler memakai maksimum jadwal; keterlambatan dan keluar cepat tidak mengurangi jam kerja.',
        );

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.late_fields', ['first_in', 'second_in', 'second_out']));
});

test('monthly Security keeps maximum regular hours and adds overtime without lateness penalty', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Security']);
    $jabatan = Jabatan::factory()->create(['name' => 'Security']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['20:10', null, null, '10:00'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('security')
        ->status->toBe('late')
        ->late_minutes->toBe(10)
        ->late_penalty_hours->toBeNull()
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('2.0')
        ->night_shift_allowance->toBe('0.0')
        ->requires_review->toBeFalse();
});

test('hourly Security Friday day uses the 7.5 hour schedule maximum despite lateness', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Security']);
    $jabatan = Jabatan::factory()->create(['name' => 'Security']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['09:53', null, null, '20:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->schedule_profile->toBe('security')
        ->standard_work_hours->toBe('7.5')
        ->worked_hours->toBe('7.5')
        ->overtime_hours->toBe('0.0')
        ->status->toBe('late')
        ->requires_review->toBeFalse();
});

test('night shift segments and second in lateness use full timestamps across midnight', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['20:00', '23:00', '00:04', '05:00'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->worked_hours->toBe('7.0')
        ->standard_work_hours->toBe('8.0')
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->requires_review->toBeFalse();
});

test('hourly employee with two endpoint punches uses special schedule maximum without review when two punches are enabled', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);
    $specialSchedule = SpecialWorkSchedule::factory()->create([
        'name' => 'Jadwal Ramadan Uji',
        'starts_on' => '2027-02-10',
        'ends_on' => '2027-02-10',
        'schedule_profile' => 'general',
        'day_type' => 'sunday_thursday',
        'shift' => 'day',
        'check_in' => '09:00:00',
        'check_out' => '16:00:00',
        'check_out_day_offset' => 0,
        'standard_work_hours' => 6,
        'expected_punch_count' => 2,
    ]);
    $specialSchedule->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:00',
        'break_in' => '13:00',
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload($employee, '2027-02-10', ['09:00', null, null, '15:00']),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('5.0')
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeFalse();
});

test('first in rounding follows a full-four-punch Ramadan schedule', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);
    $specialSchedule = SpecialWorkSchedule::factory()->create([
        'name' => 'Jadwal Ramadan Uji',
        'starts_on' => '2027-02-10',
        'ends_on' => '2027-02-10',
        'schedule_profile' => 'general',
        'day_type' => 'sunday_thursday',
        'shift' => 'day',
        'check_in' => '09:00:00',
        'check_out' => '16:00:00',
        'check_out_day_offset' => 0,
        'standard_work_hours' => 6,
        'expected_punch_count' => 4,
    ]);
    $specialSchedule->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:00',
        'break_in' => '13:00',
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2027-02-10',
                ['10:01', '12:00', '13:00', '16:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->schedule_profile->toBe('general')
        ->status->toBe('late')
        ->late_minutes->toBe(61)
        ->worked_hours->toBe('5.0')
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 6 jam - total potongan 1 jam (first in 1 jam) = 5 jam.',
        )
        ->comparison_notes->toContain('Menggunakan jadwal khusus: Jadwal Ramadan Uji.');
});

test('new employee policy still maps hours into holiday fields on a national holiday', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);
    NationalHoliday::factory()->create([
        'name' => 'Libur Nasional Uji',
        'starts_on' => '2026-11-20',
        'ends_on' => '2026-11-20',
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['09:01', '11:00', '12:00', '17:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('0.0')
        ->holiday_worked_hours->toBe('14.0')
        ->overtime_hours->toBe('0.0')
        ->status->toBe('late')
        ->late_minutes->toBe(61)
        ->is_holiday_pay->toBeTrue()
        ->requires_review->toBeFalse();
});

test('first in rounding follows the working schedule from a calendar override', function () {
    $admin = User::factory()->create(['role' => 5]);
    $company = Company::factory()->create();
    $employee = attendancePolicyEmployee(OutsourceType::Os, PayrollMethod::Hourly);
    $employee->update(['company_id' => $company->id]);
    NationalHoliday::factory()->create([
        'name' => 'Libur Nasional Uji',
        'starts_on' => '2026-11-20',
        'ends_on' => '2026-11-20',
    ]);
    $override = CalendarOverride::factory()->create([
        'company_id' => $company->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Jumat tetap bekerja',
        'is_holiday_pay' => false,
        'schedule_day_type' => 'friday',
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['09:01', '11:30', '13:00', '18:02'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->calendar_override_id->toBe($override->id)
        ->is_holiday_pay->toBeFalse()
        ->status->toBe('late')
        ->late_minutes->toBe(61)
        ->worked_hours->toBe('6.5')
        ->overtime_hours->toBe('1.0')
        ->holiday_worked_hours->toBe('0.0')
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 7.5 jam - total potongan 1 jam (first in 1 jam) = 6.5 jam.',
        );
});

test('calendar exception replaces national holiday treatment for the new employee policy', function () {
    $admin = User::factory()->create(['role' => 5]);
    $company = Company::factory()->create();
    $employee = attendancePolicyEmployee(OutsourceType::NonOs, PayrollMethod::Monthly);
    $employee->update(['company_id' => $company->id]);
    NationalHoliday::factory()->create([
        'name' => 'Libur Nasional Uji',
        'starts_on' => '2026-11-20',
        'ends_on' => '2026-11-20',
    ]);
    $override = CalendarOverride::factory()->create([
        'company_id' => $company->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Jumat tetap bekerja',
        'is_holiday_pay' => false,
        'schedule_day_type' => 'friday',
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['08:00', '11:30', '13:00', '17:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->calendar_override_id->toBe($override->id)
        ->is_holiday_pay->toBeFalse()
        ->worked_hours->toBe('7.5')
        ->holiday_worked_hours->toBe('0.0')
        ->requires_review->toBeFalse();
});

test('QC Aging group one uses the scheduled maximum minus one regular hour', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'QC Aging']);
    $position = Jabatan::factory()->create(['name' => 'QC Aging Staff']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
        'outsource' => OutsourceType::Os->value,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-19',
                ['08:00', '11:00', '12:00', '15:00'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->schedule_profile->toBe('qc_aging')
        ->worked_hours->toBe('6.0')
        ->requires_review->toBeFalse();
});

test('QC Aging Friday day group one uses maximum minus one hour and reduces overtime', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'QC Aging']);
    $position = Jabatan::factory()->create(['name' => 'QC Aging Staff']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
        'outsource' => OutsourceType::Os->value,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['07:42', '10:01', '11:25', '16:02', '16:53', '20:17'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->schedule_profile->toBe('qc_aging')
        ->standard_work_hours->toBe('7.5')
        ->worked_hours->toBe('7.5')
        ->overtime_hours->toBe('2.0')
        ->requires_review->toBeFalse();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-20']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.early_leave_minutes', 0)
            ->where('records.data.0.late_fields', []));
});

test('QC Aging Friday checkout before 16 is marked as leaving early and still receives overtime subsidy', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'QC Aging']);
    $position = Jabatan::factory()->create(['name' => 'QC Aging Staff']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $position->id,
        'outsource' => OutsourceType::Os->value,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(
            route('admin.attendance.update-inline'),
            attendancePolicyPayload(
                $employee,
                '2026-11-20',
                ['07:41', '11:01', '11:53', '15:59', '16:53', '20:17'],
            ),
        )
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe('5.5')
        ->overtime_hours->toBe('2.0')
        ->comparison_notes->toContain('Keluar lebih cepat sebelum 16:00: potongan 1 jam.');

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-20']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.late_fields', ['second_in', 'second_out']));
});
