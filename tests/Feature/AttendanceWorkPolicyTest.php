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

test('hourly OS employee work hours use actual work segments without the break', function () {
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
        ->worked_hours->toBe('6.0')
        ->standard_work_hours->toBe('7.5')
        ->overtime_hours->toBe('0.0')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->early_leave_minutes->toBe(90)
        ->requires_review->toBeFalse();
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
        ->worked_hours->toBe('5.0')
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->late_penalty_hours->toBeNull()
        ->requires_review->toBeFalse();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-20']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.status_label', 'Terlambat')
            ->where('records.data.0.late_fields', ['first_in']));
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
        ->worked_hours->toBe('6.0')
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

test('monthly employee uses the same actual segment calculation as hourly employee', function () {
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
        ->worked_hours->toBe('5.0')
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
            ->where('records.data.0.late_fields', ['first_in']));
});

test('monthly employee stopped at break does not receive the former floored five hours', function () {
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
        ->worked_hours->toBe('4.0')
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue();
});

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
        ->worked_hours->toBe('6.0')
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeFalse();
});

test('monthly night employee with second in and second out counts the afternoon segment with review', function () {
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
        ->worked_hours->toBe('2.0')
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue();
});

test('monthly employee with only first out and second in gets zero hours and review', function () {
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
        ->worked_hours->toBe('0.0')
        ->requires_review->toBeTrue();
});

test('monthly employee with three punches gets zero hours and review', function () {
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
        ->worked_hours->toBe('0.0')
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

test('hourly employee with two endpoint punches uses the special schedule maximum and requires review', function () {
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
        ->worked_hours->toBe('6.0')
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeTrue();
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
                ['08:00', '11:30', '13:00', '15:30'],
            ),
        )
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->worked_hours->toBe('0.0')
        ->holiday_worked_hours->toBe('12.0')
        ->overtime_hours->toBe('0.0')
        ->is_holiday_pay->toBeTrue()
        ->requires_review->toBeFalse();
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

test('QC Aging keeps its existing work hour calculation', function () {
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
