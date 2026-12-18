<?php

use App\Enums\PayrollMethod;
use App\Http\Controllers\Admin\AttendanceController;
use App\Models\AdminVisibilitySetting;
use App\Models\AttendanceRecord;
use App\Models\CalendarOverride;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\NationalHoliday;
use App\Models\PayrollAuditLog;
use App\Models\RegularWorkSchedule;
use App\Models\User;
use App\Support\Attendance\AttendancePolicySettings;
use App\Support\Attendance\AttendanceScheduleResolver;
use App\Support\Attendance\RegularWorkScheduleResolver;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia as Assert;

test('admin can view attendance records and statistics', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'nama' => 'Attendance Employee',
        'gaji_pokok' => 4_500_000,
    ]);
    AttendanceRecord::factory()->create([
        'karyawan_id' => $employee->id,
        'attendance_date' => today(),
        'status' => 'present',
        'overtime_hours' => 1,
    ]);

    $this->actingAs($admin)
        ->get('/admin/attendance?date='.today()->toDateString().'&perPage=5')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Attendance/Index')
            ->has('records.data', 1)
            ->where('records.per_page', 5)
            ->where('records.data.0.employee.name', 'Attendance Employee')
            ->where('records.data.0.manual_hours_editable', true)
            ->where('manualHoursEnabled', false)
            ->where('filters.perPage', 5)
            ->where('filters.date', today()->toDateString())
            ->where('stats.present', 1)
            ->where('stats.overtimeHours', 1));
});

test('attendance opens on the latest available attendance date by default', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create();
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-18',
    ]);
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-21',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.date', '2026-11-21')
            ->has('records.data', 1));
});

test('admin can create update and delete attendance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['gaji_pokok' => 4_500_000]);

    $this->actingAs($admin)
        ->post('/admin/attendance', [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-20',
            'status' => 'late',
            'first_in' => '08:30',
            'first_out' => '17:00',
            'overtime_hours' => 0.75,
            'notes' => 'Traffic delay',
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $record = AttendanceRecord::query()->firstOrFail();

    expect($record->karyawan_id)->toBe($employee->id)
        ->and($record->recorded_by)->toBe($admin->id)
        ->and($record->status)->toBe('late')
        ->and($record->first_in)->toBe('08:30:00');

    $this->actingAs($admin)
        ->put(route('admin.attendance.update', $record), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-20',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '17:00',
            'overtime_hours' => 0,
            'notes' => null,
        ])
        ->assertRedirect();

    expect($record->refresh()->status)->toBe('present');

    $this->actingAs($admin)
        ->delete(route('admin.attendance.destroy', $record))
        ->assertRedirect();

    $this->assertModelMissing($record);
});

test('attendance rejects duplicate employee dates', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['gaji_pokok' => 4_500_000]);
    AttendanceRecord::factory()->create([
        'karyawan_id' => $employee->id,
        'attendance_date' => '2026-11-20',
    ]);

    $this->actingAs($admin)
        ->from('/admin/attendance')
        ->post('/admin/attendance', [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-20',
            'status' => 'present',
            'overtime_hours' => 0,
        ])
        ->assertSessionHasErrors('karyawan_id');
});

test('attendance forbids non admin roles', function () {
    $user = User::factory()->create(['role' => 4]);

    $this->actingAs($user)->get('/admin/attendance')->assertForbidden();
});

test('attendance exposes manual hours only when enabled', function (bool $enabled) {
    $admin = User::factory()->create(['role' => 5]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_manual_hours_enabled' => $enabled,
    ]);

    $this->withoutVite();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('manualHoursEnabled', $enabled));
})->with([
    'hidden by default' => [false],
    'enabled by privileged setting' => [true],
]);

test('admin can manually update attendance hour fields when enabled', function () {
    $admin = User::factory()->create(['role' => 5]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_manual_hours_enabled' => true,
    ]);
    $employee = Karyawan::factory()->create([
        'nip' => 880001,
        'nama' => 'Manual Hours Employee',
    ]);
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-20',
        'status' => 'absent',
        'worked_hours' => 8,
        'overtime_hours' => 1,
        'holiday_worked_hours' => 0,
        'holiday_overtime_hours' => 0,
        'night_shift_allowance' => 0,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.manual-hours.update', $record), [
            'worked_hours' => 7.5,
            'overtime_hours' => 2.5,
            'holiday_worked_hours' => 3,
            'holiday_overtime_hours' => 1.5,
            'night_shift_allowance' => 4,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($record->refresh())
        ->worked_hours->toBe('7.5')
        ->overtime_hours->toBe('2.5')
        ->holiday_worked_hours->toBe('3.0')
        ->holiday_overtime_hours->toBe('1.5')
        ->night_shift_allowance->toBe('4.0')
        ->recorded_by->toBe($admin->id);

    $auditLog = PayrollAuditLog::query()->latest('id')->firstOrFail();
    expect($auditLog)
        ->event_type->toBe('attendance_updated')
        ->subject_type->toBe('attendance_record')
        ->employee_nip->toBe('880001')
        ->employee_name->toBe('Manual Hours Employee');
    expect(collect($auditLog->changes)->pluck('field')->all())
        ->toContain(
            'worked_hours',
            'overtime_hours',
            'holiday_worked_hours',
            'holiday_overtime_hours',
            'night_shift_allowance',
        );
    expect($auditLog->metadata)->toMatchArray([
        'route' => 'admin.attendance.manual-hours.update',
        'method' => 'PUT',
    ]);
});

test('manual attendance hours are forbidden when the feature is disabled', function () {
    $admin = User::factory()->create(['role' => 5]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_manual_hours_enabled' => false,
    ]);
    $record = AttendanceRecord::factory()->create([
        'attendance_date' => '2026-11-20',
        'worked_hours' => 8,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.manual-hours.update', $record), [
            'worked_hours' => 6,
            'overtime_hours' => 1,
            'holiday_worked_hours' => 0,
            'holiday_overtime_hours' => 0,
            'night_shift_allowance' => 0,
        ])
        ->assertForbidden();

    expect($record->refresh()->worked_hours)->toBe('8.0');
});

test('manual attendance hours reject users without payroll management access', function () {
    $manager = User::factory()->create(['role' => 4]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_manual_hours_enabled' => true,
    ]);
    $record = AttendanceRecord::factory()->create([
        'attendance_date' => '2026-11-20',
        'worked_hours' => 8,
    ]);

    $this->actingAs($manager)
        ->put(route('admin.attendance.manual-hours.update', $record), [
            'worked_hours' => 6,
            'overtime_hours' => 1,
            'holiday_worked_hours' => 0,
            'holiday_overtime_hours' => 0,
            'night_shift_allowance' => 0,
        ])
        ->assertForbidden();

    expect($record->refresh()->worked_hours)->toBe('8.0');
});

test('manual attendance hours reject invalid hour values', function () {
    $admin = User::factory()->create(['role' => 5]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_manual_hours_enabled' => true,
    ]);
    $record = AttendanceRecord::factory()->create([
        'attendance_date' => '2026-11-20',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.manual-hours.update', $record), [
            'worked_hours' => 25,
            'overtime_hours' => -1,
            'holiday_worked_hours' => null,
            'holiday_overtime_hours' => 'invalid',
            'night_shift_allowance' => 25,
        ])
        ->assertSessionHasErrors([
            'worked_hours',
            'overtime_hours',
            'holiday_worked_hours',
            'holiday_overtime_hours',
            'night_shift_allowance',
        ]);
});

test('attendance filters employees by organization and position', function () {
    $admin = User::factory()->create(['role' => 5]);
    $company = Company::factory()->create(['name' => 'Company Match']);
    $directorate = Directorate::factory()->create(['name' => 'Directorate Match']);
    $department = Department::factory()->create(['name' => 'Department Match']);
    $jabatan = Jabatan::factory()->create(['name' => 'Jabatan Match']);
    $matchingEmployee = Karyawan::factory()->create([
        'nama' => 'Matching Employee',
        'company_id' => $company->id,
        'directorate_id' => $directorate->id,
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    $otherEmployee = Karyawan::factory()->create(['nama' => 'Other Employee']);
    AttendanceRecord::factory()->for($matchingEmployee)->create([
        'attendance_date' => '2026-11-20',
    ]);
    AttendanceRecord::factory()->for($otherEmployee)->create([
        'attendance_date' => '2026-11-20',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-20',
            'company_id' => $company->id,
            'directorate_id' => $directorate->id,
            'department_id' => $department->id,
            'jabatan_id' => $jabatan->id,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Matching Employee')
            ->where('records.data.0.employee.company', 'Company Match')
            ->where('records.data.0.employee.directorate', 'Directorate Match')
            ->has('options.directorates', 1)
            ->has('options.departments', 1)
            ->has('options.jabatans', 1));
});

test('attendance filters records by shift before rendering', function () {
    $admin = User::factory()->create(['role' => 5]);
    $dayEmployee = Karyawan::factory()->create(['nama' => 'Day Shift Employee']);
    $nightEmployee = Karyawan::factory()->create(['nama' => 'Night Shift Employee']);
    AttendanceRecord::factory()->for($dayEmployee)->create([
        'attendance_date' => '2026-11-19',
        'shift' => 'day',
    ]);
    AttendanceRecord::factory()->for($nightEmployee)->create([
        'attendance_date' => '2026-11-19',
        'shift' => 'night',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'shift' => 'night',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Night Shift Employee')
            ->where('filters.shift', 'night')
            ->has('options.shifts', 2));
});

test('attendance filters records by payroll method and exposes its label', function () {
    $admin = User::factory()->create(['role' => 5]);
    $hourlyEmployee = Karyawan::factory()->create([
        'nama' => 'Hourly Filter Employee',
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $monthlyEmployee = Karyawan::factory()->create([
        'nama' => 'Monthly Filter Employee',
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);
    AttendanceRecord::factory()->for($hourlyEmployee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
    ]);
    AttendanceRecord::factory()->for($monthlyEmployee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'payroll_method' => PayrollMethod::Hourly->value,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Hourly Filter Employee')
            ->where('records.data.0.payroll_method', 'hourly')
            ->where('records.data.0.payroll_method_label', 'Per Jam')
            ->where('filters.payrollMethod', 'hourly')
            ->has('options.payrollMethods', 2)
            ->where('extraColumns', function ($columns): bool {
                $keys = collect($columns)->pluck('key');

                return $keys->search('notes') === $keys->search('payroll_method') + 1;
            }));
});

test('attendance sorts records by payroll method in both directions', function () {
    $admin = User::factory()->create(['role' => 5]);
    $monthlyEmployee = Karyawan::factory()->create([
        'nama' => 'Monthly Sort Employee',
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);
    $hourlyEmployee = Karyawan::factory()->create([
        'nama' => 'Hourly Sort Employee',
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    AttendanceRecord::factory()->for($monthlyEmployee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'requires_review' => true,
        'has_missing_punch' => false,
    ]);
    AttendanceRecord::factory()->for($hourlyEmployee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'requires_review' => false,
        'has_missing_punch' => false,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'sort' => 'payroll_method',
            'direction' => 'asc',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.payroll_method', 'hourly')
            ->where('records.data.1.payroll_method', 'monthly'));

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'sort' => 'payroll_method',
            'direction' => 'desc',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.payroll_method', 'monthly')
            ->where('records.data.1.payroll_method', 'hourly'));
});

test('not attending filter also filters employees by payroll method', function () {
    $admin = User::factory()->create(['role' => 5]);
    $presentMonthly = Karyawan::factory()->create([
        'nama' => 'Present Monthly Employee',
        'status_karyawan' => 'PKWT',
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);
    Karyawan::factory()->create([
        'nama' => 'Absent Hourly Employee',
        'status_karyawan' => 'PKWT',
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    Karyawan::factory()->create([
        'nama' => 'Absent Monthly Employee',
        'status_karyawan' => 'PKWT',
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);
    AttendanceRecord::factory()->for($presentMonthly)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'not_attending_only' => 1,
            'payroll_method' => PayrollMethod::Monthly->value,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Absent Monthly Employee')
            ->where('records.data.0.payroll_method', 'monthly')
            ->where('records.data.0.payroll_method_label', 'Per Bulan')
            ->where('filters.payrollMethod', 'monthly'));
});

test('attendance tidak hadir filter includes leave sick permission and employees without records', function () {
    $admin = User::factory()->create(['role' => 5]);
    $present = Karyawan::factory()->create([
        'nama' => 'Present Employee',
        'status_karyawan' => 'PKWT',
        'tanggal_bergabung' => '2026-01-01',
    ]);
    $leave = Karyawan::factory()->create([
        'nip' => 1001,
        'nama' => 'Leave Employee',
        'status_karyawan' => 'PKWT',
        'tanggal_bergabung' => '2026-01-01',
    ]);
    $sick = Karyawan::factory()->create([
        'nip' => 1003,
        'nama' => 'Sick Employee',
        'status_karyawan' => 'PKWTT',
        'tanggal_bergabung' => '2026-01-01',
    ]);
    $permission = Karyawan::factory()->create([
        'nip' => 1004,
        'nama' => 'Permission Employee',
        'status_karyawan' => 'PKWT',
        'tanggal_bergabung' => '2026-01-01',
    ]);
    $withoutRecord = Karyawan::factory()->create([
        'nip' => 1002,
        'nama' => 'No Record Employee',
        'hp' => '081298765432',
        'status_karyawan' => 'PKWT',
        'tanggal_bergabung' => '2026-01-01',
    ]);
    Karyawan::factory()->create([
        'nama' => 'Resigned Employee',
        'status_karyawan' => 'Resigned',
    ]);

    AttendanceRecord::factory()->for($present)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
    ]);
    AttendanceRecord::factory()->for($leave)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'leave',
    ]);
    AttendanceRecord::factory()->for($sick)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'sick',
    ]);
    AttendanceRecord::factory()->for($permission)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'permission',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'not_attending_only' => 1,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 4)
            ->where('records.data.0.employee.name', 'Leave Employee')
            ->where('records.data.0.status', 'leave')
            ->where('records.data.1.employee.name', 'No Record Employee')
            ->where('records.data.1.employee.hp', '081298765432')
            ->where('records.data.1.has_attendance', false)
            ->where('records.data.2.employee.name', 'Sick Employee')
            ->where('records.data.3.employee.name', 'Permission Employee')
            ->where('records.data.3.status', 'permission')
            ->where('filters.notAttendingOnly', true)
            ->where('stats.notAttending', 4));
});

test('inline attendance records a night allowance only after night work is calculated', function (
    array $punchTimes,
    string $expectedShift,
    int $expectedAllowance,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            ...$punchTimes,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-19')
        ->firstOrFail();

    expect($record)
        ->shift->toBe($expectedShift)
        ->night_shift_allowance->toBe(number_format($expectedAllowance, 1, '.', ''));

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.night_shift_allowance', $expectedAllowance));
})->with([
    'day shift' => [[
        'first_in' => '08:00',
        'first_out' => '11:30',
        'second_in' => '12:30',
        'second_out' => '17:00',
        'overtime_in' => null,
        'overtime_out' => null,
    ], 'day', 0],
    'night shift with calculated work' => [[
        'first_in' => '20:00',
        'first_out' => '23:30',
        'second_in' => '00:30',
        'second_out' => '05:00',
        'overtime_in' => null,
        'overtime_out' => null,
    ], 'night', 1],
    'night shift without calculated work' => [[
        'first_in' => '20:00',
        'first_out' => null,
        'second_in' => null,
        'second_out' => null,
        'overtime_in' => null,
        'overtime_out' => null,
    ], 'night', 0],
]);

test('monthly employee with first in and early second out calculates without review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '07:38',
            'first_out' => null,
            'second_in' => null,
            'second_out' => '12:04',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-19')
        ->firstOrFail();

    expect($record)
        ->status->toBe('present')
        ->worked_hours->toBe('8.0')
        ->worked_days->toBe('1.0')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->early_leave_minutes->toBe(296)
        ->requires_review->toBeFalse()
        ->comparison_notes->toContain(
            'Karyawan bulanan: jam kerja reguler memakai maksimum jadwal; keterlambatan dan keluar cepat tidak mengurangi jam kerja.',
        );
});

test('general employee with only first in and first out requires review and records arrival lateness', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:10',
            'first_out' => '12:40',
            'second_in' => null,
            'second_out' => null,
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->status->toBe('late')
        ->worked_hours->toBe('8.0')
        ->worked_days->toBe('1.0')
        ->late_minutes->toBe(10)
        ->late_penalty_hours->toBeNull()
        ->early_leave_minutes->toBe(0)
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain(
            'Karyawan bulanan: jam kerja reguler memakai maksimum jadwal; keterlambatan dan keluar cepat tidak mengurangi jam kerja.',
        );
});

test('non-security profiles with only three punches require review', function (
    string $profile,
    string $departmentName,
    string $positionName,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => $departmentName]);
    $jabatan = Jabatan::factory()->create(['name' => $positionName]);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:00',
            'second_in' => '12:00',
            'second_out' => null,
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe($profile)
        ->effective_punch_count->toBe(3)
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue();
})->with([
    'general' => ['general', 'Production', 'General Worker'],
    'qc aging' => ['qc_aging', 'Quality', 'QC Aging'],
]);

test('general night shift uses the new 23:00 break shift without counting 23:04 as late', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '19:37',
            'first_out' => '23:04',
            'second_in' => '23:51',
            'second_out' => '08:03',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->status->toBe('present')
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('3.0')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->night_shift_allowance->toBe('1.0')
        ->requires_review->toBeFalse();
});

test('qc aging counts lateness and actual work before second out sixteen', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '09:00',
            'first_out' => '11:30',
            'second_in' => '12:30',
            'second_out' => '14:30',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-19')
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('qc_aging')
        ->status->toBe('late')
        ->worked_hours->toBe('3.0')
        ->overtime_hours->toBe('0.0')
        ->late_minutes->toBe(90)
        ->late_penalty_hours->toBeNull()
        ->early_leave_minutes->toBe(90);
});

test('qc aging late break return reduces regular hours while retaining the overtime subsidy', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-12-03',
            'status' => 'present',
            'first_in' => '07:41',
            'first_out' => '11:01',
            'second_in' => '12:04',
            'second_out' => '16:00',
            'overtime_in' => '18:00',
            'overtime_out' => '20:43',
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('qc_aging')
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->worked_hours->toBe('7.0')
        ->overtime_hours->toBe('1.5')
        ->comparison_notes->toContain(
            'QC Aging: second in melewati toleransi; jam mulai diakui 13:00, jam kerja reguler dipotong 1 jam.',
        );
});

test('qc aging late break return reduces regular hours on day and night shifts', function (
    string $shift,
    string $firstIn,
    string $firstOut,
    string $secondIn,
    string $secondOut,
    string $creditedReturn,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-12-03',
            'status' => 'present',
            'first_in' => $firstIn,
            'first_out' => $firstOut,
            'second_in' => $secondIn,
            'second_out' => $secondOut,
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('qc_aging')
        ->shift->toBe($shift)
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->worked_hours->toBe('7.0')
        ->comparison_notes->toContain(
            "QC Aging: second in melewati toleransi; jam mulai diakui {$creditedReturn}, jam kerja reguler dipotong 1 jam.",
        );
})->with([
    'day' => ['day', '08:00', '11:00', '12:04', '17:00', '13:00'],
    'night' => ['night', '20:00', '23:00', '00:04', '05:00', '01:00'],
]);

test('qc aging Friday late second in rounds the start of work to the next full hour after the scheduled return', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-12-04',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '10:00',
            'second_in' => '11:34',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('qc_aging')
        ->shift->toBe('day')
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->worked_hours->toBe('6.5')
        ->comparison_notes->toContain(
            'QC Aging: second in melewati toleransi; jam mulai diakui 12:30, jam kerja reguler dipotong 1 jam.',
        );
});

test('qc aging first in lateness reduces Saturday regular hours for day and night shifts', function (
    string $shift,
    string $firstIn,
    string $firstOut,
    string $secondIn,
    string $secondOut,
    string $creditedStart,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-12-05',
            'status' => 'present',
            'first_in' => $firstIn,
            'first_out' => $firstOut,
            'second_in' => $secondIn,
            'second_out' => $secondOut,
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('qc_aging')
        ->shift->toBe($shift)
        ->status->toBe('late')
        ->late_minutes->toBe(44)
        ->worked_hours->toBe('5.0')
        ->comparison_notes->toContain(
            "QC Aging: first in melewati toleransi; jam mulai diakui {$creditedStart}, jam kerja reguler dipotong 1 jam.",
        );
})->with([
    'saturday day' => ['day', '08:44', '11:00', '12:00', '15:00', '09:00'],
    'saturday night' => ['night', '20:44', '23:00', '00:00', '03:00', '21:00'],
]);

test('qc aging first in lateness is marked for every day and shift', function (
    string $date,
    string $shift,
    string $firstOut,
    string $secondIn,
    string $secondOut,
    string $overtimeIn,
    string $overtimeOut,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    $firstIn = $shift === 'night' ? '20:10' : '08:10';

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => $date,
            'status' => 'present',
            'first_in' => $firstIn,
            'first_out' => $firstOut,
            'second_in' => $secondIn,
            'second_out' => $secondOut,
            'overtime_in' => $overtimeIn,
            'overtime_out' => $overtimeOut,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('qc_aging')
        ->shift->toBe($shift)
        ->status->toBe('late')
        ->late_minutes->toBe(10)
        ->late_penalty_hours->toBeNull()
        ->comparison_notes->toContain('Terlambat masuk 10 menit.');
})->with([
    'sunday day' => ['2026-12-06', 'day', '11:00', '12:00', '17:00', '17:30', '19:00'],
    'sunday night' => ['2026-12-06', 'night', '23:00', '00:00', '05:00', '05:30', '07:00'],
    'monday day' => ['2026-12-07', 'day', '11:00', '12:00', '17:00', '17:30', '19:00'],
    'monday night' => ['2026-12-07', 'night', '23:00', '00:00', '05:00', '05:30', '07:00'],
    'tuesday day' => ['2026-12-08', 'day', '11:00', '12:00', '17:00', '17:30', '19:00'],
    'tuesday night' => ['2026-12-08', 'night', '23:00', '00:00', '05:00', '05:30', '07:00'],
    'wednesday day' => ['2026-12-09', 'day', '11:00', '12:00', '17:00', '17:30', '19:00'],
    'wednesday night' => ['2026-12-09', 'night', '23:00', '00:00', '05:00', '05:30', '07:00'],
    'thursday day' => ['2026-12-10', 'day', '11:00', '12:00', '17:00', '17:30', '19:00'],
    'thursday night' => ['2026-12-10', 'night', '23:00', '00:00', '05:00', '05:30', '07:00'],
    'friday day' => ['2026-12-11', 'day', '10:00', '11:30', '17:00', '17:30', '19:00'],
    'friday night' => ['2026-12-11', 'night', '23:00', '00:00', '05:00', '05:30', '07:00'],
    'saturday day' => ['2026-12-12', 'day', '11:00', '12:00', '15:00', '15:30', '17:00'],
    'saturday night' => ['2026-12-12', 'night', '23:00', '00:00', '03:00', '03:30', '05:00'],
]);

test('qc aging first in lateness is marked late while second out is missing', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-12-10',
            'status' => 'present',
            'first_in' => '08:10',
            'first_out' => '11:00',
            'second_in' => '12:00',
            'second_out' => null,
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->status->toBe('late')
        ->late_minutes->toBe(10)
        ->late_penalty_hours->toBeNull()
        ->has_missing_punch->toBeTrue()
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain('Terlambat masuk 10 menit.');
});

test('qc aging first in lateness follows the configured attendance tolerance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    $policySettings = app(AttendancePolicySettings::class);
    $payload = [
        'karyawan_id' => $employee->id,
        'attendance_date' => '2026-12-10',
        'status' => 'present',
        'first_in' => '08:05',
        'first_out' => '11:00',
        'second_in' => '12:00',
        'second_out' => '17:00',
        'overtime_in' => null,
        'overtime_out' => null,
    ];
    $policySettings->updateToleranceMinutes(5);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), $payload)
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->status->toBe('present')
        ->late_minutes->toBe(0);

    $policySettings->updateToleranceMinutes(3);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), $payload)
        ->assertRedirect();

    expect($record->refresh())
        ->status->toBe('late')
        ->late_minutes->toBe(5)
        ->late_penalty_hours->toBeNull();
});

test('qc aging deducts one regular hour for checkout before schedule without marking arrival late', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '07:42',
            'first_out' => '11:01',
            'second_in' => '11:53',
            'second_out' => '15:59',
            'overtime_in' => '16:59',
            'overtime_out' => '20:38',
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('qc_aging')
        ->status->toBe('present')
        ->worked_hours->toBe('7.0')
        ->overtime_hours->toBe('2.5')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->early_leave_minutes->toBe(0);
});

test('qc aging second out band keeps eight regular hours and subtracts one overtime hour', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:00',
            'second_in' => '12:00',
            'second_out' => '16:01',
            'overtime_in' => '16:56',
            'overtime_out' => '20:21',
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('2.0')
        ->late_minutes->toBe(0)
        ->requires_review->toBeFalse();
});

test('inline edit separates QC aging saturday second out overtime from the overtime pair', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-21',
            'status' => 'present',
            'first_in' => '07:20',
            'first_out' => '12:03',
            'second_in' => '12:55',
            'second_out' => '17:02',
            'overtime_in' => '17:56',
            'overtime_out' => '20:05',
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->shift->toBe('day')
        ->worked_hours->toBe('6.0')
        ->overtime_hours->toBe('4.0')
        ->late_minutes->toBe(0)
        ->requires_review->toBeFalse();
});

test('inline edit separates QC aging saturday night second out overtime from the overtime pair', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-21',
            'status' => 'present',
            'first_in' => '19:50',
            'first_out' => '23:00',
            'second_in' => '00:00',
            'second_out' => '05:02',
            'overtime_in' => '05:56',
            'overtime_out' => '08:05',
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->worked_hours->toBe('6.0')
        ->overtime_hours->toBe('4.0')
        ->late_minutes->toBe(0)
        ->night_shift_allowance->toBe('1.0')
        ->requires_review->toBeFalse();
});

test('qc aging treats checkout at sixteen twenty nine as on time without overtime', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:00',
            'second_in' => '12:00',
            'second_out' => '16:29',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->status->toBe('present')
        ->worked_hours->toBe('7.0')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->requires_review->toBeFalse();
});

test('qc aging night second out band subtracts one overtime hour from rounded overtime start', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '19:43',
            'first_out' => '23:00',
            'second_in' => '23:56',
            'second_out' => '04:29',
            'overtime_in' => '05:56',
            'overtime_out' => '08:21',
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->status->toBe('present')
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('1.0')
        ->late_minutes->toBe(0)
        ->night_shift_allowance->toBe('1.0');
});

test('qc aging night checkout at four twenty nine is on time with the night allowance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '20:00',
            'first_out' => '23:00',
            'second_in' => '00:00',
            'second_out' => '04:29',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->status->toBe('present')
        ->worked_hours->toBe('7.0')
        ->overtime_hours->toBe('0.0')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->night_shift_allowance->toBe('1.0')
        ->requires_review->toBeFalse();
});

test('qc aging night second out before four is counted as lateness', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '20:10',
            'first_out' => '23:00',
            'second_in' => '00:00',
            'second_out' => '03:59',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->status->toBe('late')
        ->worked_hours->toBe('6.0')
        ->late_minutes->toBe(10)
        ->late_penalty_hours->toBeNull()
        ->night_shift_allowance->toBe('0.0');
});

test('qc aging saturday early checkout is counted as lateness', function (
    string $firstOut,
    string $secondIn,
    string $secondOut,
    string $expectedShift,
    string $expectedWorkedHours,
    int $expectedEarlyLeaveMinutes,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Quality']);
    $jabatan = Jabatan::factory()->create(['name' => 'QC Aging']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    $firstIn = $expectedShift === 'night' ? '20:00' : '08:00';

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-21',
            'status' => 'present',
            'first_in' => $firstIn,
            'first_out' => $firstOut,
            'second_in' => $secondIn,
            'second_out' => $secondOut,
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->shift->toBe($expectedShift)
        ->schedule_profile->toBe('qc_aging')
        ->status->toBe('present')
        ->worked_hours->toBe($expectedWorkedHours)
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->early_leave_minutes->toBe($expectedEarlyLeaveMinutes)
        ->night_shift_allowance->toBe('0.0');
})->with([
    'saturday day' => ['11:00', '12:00', '14:00', 'day', '6.0', 120],
    'saturday night' => ['23:00', '00:00', '02:00', 'night', '6.0', 0],
]);

test('late night shift does not receive the extra one-hour allowance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '20:10',
            'first_out' => '23:30',
            'second_in' => '00:00',
            'second_out' => '05:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-19')
        ->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->status->toBe('late')
        ->late_minutes->toBe(10)
        ->late_penalty_hours->toBeNull()
        ->worked_hours->toBe('8.0')
        ->night_shift_allowance->toBe('0.0')
        ->comparison_notes->toContain('Allowance shift malam tidak diberikan karena ada keterlambatan.');
});

test('security checkout before schedule is counted as a normal full shift', function (
    string $date,
    string $firstIn,
    string $secondOut,
    string $expectedWorkedHours,
) {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Security']);
    $jabatan = Jabatan::factory()->create(['name' => 'Security']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => $date,
            'status' => 'present',
            'first_in' => $firstIn,
            'first_out' => null,
            'second_in' => null,
            'second_out' => $secondOut,
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', $date)
        ->firstOrFail();

    expect($record)
        ->status->toBe('present')
        ->worked_hours->toBe($expectedWorkedHours)
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->early_leave_minutes->toBe(0);
})->with([
    'day shift checkout before 20:00' => [
        '2026-11-20',
        '08:00',
        '15:00',
        '7.5',
    ],
    'night shift checkout before 08:00' => [
        '2026-11-20',
        '20:00',
        '04:00',
        '8.0',
    ],
]);

test('security saturday night weights overtime before and after five', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Security']);
    $jabatan = Jabatan::factory()->create(['name' => 'Security']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-21',
            'status' => 'present',
            'first_in' => '17:00',
            'first_out' => null,
            'second_in' => null,
            'second_out' => '06:29',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-21')
        ->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('security')
        ->shift->toBe('night')
        ->expected_check_out->toBe('00:00:00')
        ->second_out_day_offset->toBe(1)
        ->worked_hours->toBe('6.0')
        ->overtime_hours->toBe('11.0')
        ->comparison_notes->toContain('lembur pukul 00:00-05:00 dikali 2, setelah 05:00 dikali 1.');
});

test('security night arrival lateness removes the night allowance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Security']);
    $jabatan = Jabatan::factory()->create(['name' => 'Security']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '20:10',
            'first_out' => null,
            'second_in' => null,
            'second_out' => '05:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->status->toBe('late')
        ->late_minutes->toBe(10)
        ->late_penalty_hours->toBeNull()
        ->worked_hours->toBe('8.0')
        ->night_shift_allowance->toBe('0.0')
        ->comparison_notes->toContain('Allowance shift malam tidak diberikan karena ada keterlambatan.');
});

test('saturday regular work uses six hours before lateness is deducted separately from overtime', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-21',
            'status' => 'present',
            'first_in' => '07:43',
            'first_out' => '12:00',
            'second_in' => '13:04',
            'second_out' => '16:06',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-21')
        ->firstOrFail();

    expect($record)
        ->status->toBe('late')
        ->worked_hours->toBe('5.0')
        ->overtime_hours->toBe('1.0')
        ->late_minutes->toBe(4)
        ->late_penalty_hours->toBeNull();
});

test('attendance defaults to five rows with missing punch first and supports late filter', function () {
    $admin = User::factory()->create(['role' => 5]);
    $missingEmployee = Karyawan::factory()->create(['nama' => 'Alpha Missing']);
    $completeEmployee = Karyawan::factory()->create(['nama' => 'Beta Complete']);
    AttendanceRecord::factory()->for($missingEmployee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'late',
        'late_minutes' => 30,
        'has_missing_punch' => true,
    ]);
    AttendanceRecord::factory()->for($completeEmployee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'late_minutes' => 0,
        'has_missing_punch' => false,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.per_page', 5)
            ->where('records.data.0.employee.name', 'Alpha Missing'));

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'late_only' => 1,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Alpha Missing')
            ->where('filters.lateOnly', true));
});

test('attendance exposes punch fields that caused lateness', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['nama' => 'Late Punch Employee']);
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'late',
        'late_minutes' => 25,
        'comparison_notes' => implode(' ', [
            'Terlambat masuk 10 menit.',
            'Keluar istirahat 6 menit lebih awal.',
            'Terlambat masuk istirahat 4 menit.',
            'Checkout 5 menit lebih awal.',
        ]),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.employee.name', 'Late Punch Employee')
            ->where('records.data.0.late_fields', [
                'first_in',
                'first_out',
                'second_in',
                'second_out',
            ]));
});

test('attendance marks early first out and second out punches for blue emphasis', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['nama' => 'Early Punch Employee']);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:29',
            'second_in' => '12:30',
            'second_out' => '16:30',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.late_minutes', 0)
            ->where('records.data.0.late_fields', ['first_out', 'second_out']));
});

test('attendance does not mark an on-time second out blue from the early first out note', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['nama' => 'On Time Checkout Employee']);
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-12-03',
        'status' => 'present',
        'shift' => 'day',
        'schedule_profile' => 'general',
        'first_in' => '07:39:00',
        'first_out' => '10:59:00',
        'second_in' => '11:59:00',
        'second_out' => '18:04:00',
        'expected_check_in' => '08:00:00',
        'expected_check_out' => '17:00:00',
        'late_minutes' => 0,
        'early_leave_minutes' => 0,
        'comparison_notes' => implode(' ', [
            'Keluar istirahat 1 menit lebih awal.',
            'Checkout kedua melewati jam kerja; kelebihan waktu dihitung sebagai lembur.',
        ]),
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-12-03']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.second_out', '18:04')
            ->where('records.data.0.late_fields', ['first_out']));
});

test('attendance review filter shows unresolved and resolved records for the selected date', function () {
    $admin = User::factory()->create([
        'name' => 'Review Admin',
        'role' => 5,
    ]);
    $pendingEmployee = Karyawan::factory()->create([
        'nip' => 1001,
        'nama' => 'Pending Review',
    ]);
    $resolvedEmployee = Karyawan::factory()->create([
        'nip' => 1002,
        'nama' => 'Resolved Review',
    ]);
    $normalEmployee = Karyawan::factory()->create(['nama' => 'Normal Attendance']);
    $otherDateEmployee = Karyawan::factory()->create(['nama' => 'Other Date Review']);
    AttendanceRecord::factory()->for($pendingEmployee)->create([
        'attendance_date' => '2026-11-19',
        'requires_review' => true,
    ]);
    AttendanceRecord::factory()->for($resolvedEmployee)->create([
        'attendance_date' => '2026-11-19',
        'requires_review' => false,
        'review_resolved_at' => now(),
        'review_resolved_by' => $admin->id,
    ]);
    AttendanceRecord::factory()->for($normalEmployee)->create([
        'attendance_date' => '2026-11-19',
        'requires_review' => false,
    ]);
    AttendanceRecord::factory()->for($otherDateEmployee)->create([
        'attendance_date' => '2026-11-20',
        'requires_review' => true,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'review_only' => 1,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 2)
            ->where('records.data.0.employee.name', 'Pending Review')
            ->where('records.data.0.requires_review', true)
            ->where('records.data.0.review_resolved_at', null)
            ->where('records.data.1.employee.name', 'Resolved Review')
            ->where('records.data.1.requires_review', false)
            ->where('records.data.1.review_resolved_by', 'Review Admin')
            ->where('filters.reviewOnly', true)
            ->where('filters.sort', 'employee.nip')
            ->where('filters.direction', 'asc'));
});

test('review filter keeps an edited record until review is done', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['nama' => 'Edited Review Employee']);
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'late',
        'first_in' => '08:10:00',
        'has_missing_punch' => true,
        'requires_review' => true,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:30',
            'second_in' => '12:30',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    expect($record->refresh())
        ->requires_review->toBeTrue()
        ->review_resolved_at->toBeNull();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'review_only' => 1,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Edited Review Employee'));

    $this->actingAs($admin)
        ->put(route('admin.attendance.resolve-review', $record))
        ->assertRedirect();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'review_only' => 1,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Edited Review Employee')
            ->where('records.data.0.requires_review', false)
            ->where('records.data.0.review_resolved_by', $admin->name));
});

test('editing reviewed attendance requires another review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['nama' => 'Previously Reviewed Employee']);
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'first_in' => '08:00:00',
        'first_out' => '12:00:00',
        'second_in' => '13:00:00',
        'second_out' => '17:00:00',
        'expected_check_in' => '08:00:00',
        'expected_check_out' => '17:00:00',
        'worked_hours' => 8,
        'overtime_hours' => 0,
        'holiday_worked_hours' => 0,
        'holiday_overtime_hours' => 0,
        'night_shift_allowance' => 0,
        'late_minutes' => 0,
        'early_leave_minutes' => 0,
        'has_missing_punch' => false,
        'requires_review' => false,
        'review_resolved_at' => now(),
        'review_resolved_by' => $admin->id,
        'review_resolution_note' => 'Review sebelumnya.',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '12:00',
            'second_in' => '13:00',
            'second_out' => '16:30',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    expect($record->refresh())
        ->requires_review->toBeTrue()
        ->review_resolved_at->toBeNull()
        ->review_resolved_by->toBeNull()
        ->review_resolution_note->toBeNull()
        ->comparison_notes->toContain('Data diubah setelah review; menunggu review ulang.');

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'review_only' => 1,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Previously Reviewed Employee')
            ->where('records.data.0.requires_review', true));
});

test('changing the regular schedule reopens a resolved attendance review', function () {
    $developer = User::factory()->create(['role' => 8]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'first_in' => '08:00:00',
        'first_out' => '11:00:00',
        'second_in' => '12:00:00',
        'second_out' => '17:00:00',
        'expected_check_in' => '08:00:00',
        'expected_check_out' => '17:00:00',
        'worked_hours' => 8,
        'late_minutes' => 0,
        'early_leave_minutes' => 0,
        'has_missing_punch' => false,
        'requires_review' => false,
        'review_resolved_at' => now(),
        'review_resolved_by' => $developer->id,
        'review_resolution_note' => 'Review sebelumnya.',
    ]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.regular-work-schedules.store'), [
            'name' => 'Perubahan Reguler',
            'starts_on' => '2026-11-18',
            'ends_on' => null,
            'schedule_profile' => 'general',
            'day_type' => 'sunday_thursday',
            'shift' => 'day',
            'check_in' => '08:00',
            'check_out' => '17:00',
            'check_out_day_offset' => 0,
            'standard_work_hours' => 8,
            'expected_punch_count' => 4,
            'breaks' => [
                ['break_out' => '13:00', 'break_in' => '14:00'],
            ],
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $regularSchedule = RegularWorkSchedule::query()
        ->where('name', 'Perubahan Reguler')
        ->with('breaks')
        ->firstOrFail();
    $closestSchedule = (new RegularWorkScheduleResolver)->findClosestFor(
        'general',
        'sunday_thursday',
        CarbonImmutable::parse('2026-11-19'),
        CarbonImmutable::parse('2026-11-19 08:00:00'),
    );
    expect($closestSchedule?->id)->toBe($regularSchedule->id);
    $resolvedSchedule = app(AttendanceScheduleResolver::class)->resolve(
        $employee,
        CarbonImmutable::parse('2026-11-19'),
        CarbonImmutable::parse('2026-11-19 08:00:00'),
    );
    expect($regularSchedule->breaks)->toHaveCount(1)
        ->and($resolvedSchedule->breakRules)->toHaveCount(1)
        ->and($resolvedSchedule->breakWindowStart)->toBe('13:00');

    expect($record->refresh())
        ->status->toBe('present')
        ->worked_hours->toBe('8.0')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->requires_review->toBeTrue()
        ->review_resolved_at->toBeNull()
        ->review_resolved_by->toBeNull()
        ->comparison_notes->toContain('Jadwal kerja berubah setelah review; menunggu review ulang.');
    $this->assertDatabaseHas('regular_work_schedules', [
        'name' => 'Perubahan Reguler',
        'starts_on' => '2026-11-18',
    ]);
    expect(RegularWorkSchedule::query()->where('name', 'Perubahan Reguler')->firstOrFail()->breaks)
        ->toHaveCount(1);
});

test('saving reviewed attendance without changes preserves review', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create();
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'first_in' => '08:00:00',
        'first_out' => '12:00:00',
        'second_in' => '13:00:00',
        'second_out' => '17:00:00',
        'expected_check_in' => '08:00:00',
        'expected_check_out' => '17:00:00',
        'shift' => 'day',
        'schedule_profile' => 'general',
        'worked_hours' => 8,
        'overtime_hours' => 0,
        'holiday_worked_hours' => 0,
        'holiday_overtime_hours' => 0,
        'night_shift_allowance' => 0,
        'late_minutes' => 0,
        'early_leave_minutes' => 0,
        'has_missing_punch' => false,
        'requires_review' => false,
        'review_resolved_at' => now(),
        'review_resolved_by' => $admin->id,
        'review_resolution_note' => 'Review sebelumnya.',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '12:00',
            'second_in' => '13:00',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    expect($record->refresh())
        ->requires_review->toBeFalse()
        ->review_resolved_at->not->toBeNull()
        ->review_resolved_by->toBe($admin->id)
        ->review_resolution_note->toBe('Review sebelumnya.');
});

test('selected attendance sort takes precedence over review priority', function () {
    $admin = User::factory()->create(['role' => 5]);
    $pendingEmployee = Karyawan::factory()->create([
        'nip' => 2001,
        'nama' => 'Pending Sort Employee',
    ]);
    $reviewedEmployee = Karyawan::factory()->create([
        'nip' => 2002,
        'nama' => 'Reviewed Sort Employee',
    ]);
    AttendanceRecord::factory()->for($pendingEmployee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'late',
        'first_in' => '08:10:00',
        'late_minutes' => 10,
        'has_missing_punch' => true,
        'requires_review' => true,
    ]);
    AttendanceRecord::factory()->for($reviewedEmployee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'late',
        'first_in' => '08:05:00',
        'late_minutes' => 5,
        'requires_review' => false,
        'review_resolved_at' => now(),
        'review_resolved_by' => $admin->id,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'sort' => 'late_minutes',
            'direction' => 'desc',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.employee.name', 'Pending Sort Employee'));

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $pendingEmployee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '12:00',
            'second_in' => '13:00',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'sort' => 'late_minutes',
            'direction' => 'desc',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.employee.name', 'Reviewed Sort Employee')
            ->where('records.data.1.employee.name', 'Pending Sort Employee')
            ->where('records.data.1.requires_review', true));
});

test('admin can delete all attendance records for one date', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create();
    $selectedRecord = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-20',
    ]);
    $otherRecord = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-21',
    ]);

    $this->actingAs($admin)
        ->delete(route('admin.attendance.destroy-day'), [
            'attendance_date' => '2026-11-20',
        ])
        ->assertRedirect();

    $this->assertModelMissing($selectedRecord);
    $this->assertModelExists($otherRecord);
});

test('attendance date metadata marks sunday and national holidays', function () {
    $admin = User::factory()->create(['role' => 5]);
    NationalHoliday::factory()->create([
        'name' => 'Hari Libur Uji',
        'starts_on' => '2026-11-22',
        'ends_on' => '2026-11-22',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-22']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('dateInfo.isSunday', true)
            ->where('dateInfo.isHoliday', true)
            ->where('dateInfo.holidayName', 'Hari Libur Uji'));
});

test('attendance skips employees without punch and updates an incomplete row inline', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nama' => 'Incomplete Punch Employee',
        'hp' => '081234567890',
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    Karyawan::factory()->create([
        'nama' => 'No Punch Employee',
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'present',
        'first_in' => '07:41:00',
        'first_out' => null,
        'second_in' => null,
        'second_out' => null,
        'overtime_in' => null,
        'overtime_out' => null,
        'has_missing_punch' => true,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('records.data', 1)
            ->where('records.data.0.employee.name', 'Incomplete Punch Employee')
            ->where('records.data.0.employee.hp', '081234567890')
            ->where('records.data.0.has_attendance', true)
            ->where('records.data.0.has_missing_punch', true));

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '07:41',
            'first_out' => '12:05',
            'second_in' => '12:54',
            'second_out' => null,
            'overtime_in' => '17:49',
            'overtime_out' => '20:06',
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->second_out->toBeNull()
        ->overtime_in->toBe('17:49:00')
        ->overtime_out->toBe('20:06:00')
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('2.0')
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain('Karyawan bulanan dengan tiga punch wajib review');
});

test('inline edit recalculates holiday pay from the employee company calendar', function (
    bool $companyUsesHolidayPay,
    string $expectedWorkedHours,
    string $expectedHolidayHours,
) {
    $admin = User::factory()->create(['role' => 5]);
    $company = Company::factory()->create(['name' => 'Company Inline']);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    NationalHoliday::factory()->create([
        'name' => 'Libur Nasional Jumat',
        'starts_on' => '2026-11-20',
        'ends_on' => '2026-11-20',
    ]);
    $override = $companyUsesHolidayPay
        ? null
        : CalendarOverride::factory()->create([
            'company_id' => $company->id,
            'calendar_date' => '2026-11-20',
            'name' => 'Masuk seperti Jumat biasa',
            'is_holiday_pay' => false,
            'schedule_day_type' => 'friday',
        ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-20',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:30',
            'second_in' => '12:30',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-20')
        ->firstOrFail();

    expect($record)
        ->is_holiday_pay->toBe($companyUsesHolidayPay)
        ->calendar_override_id->toBe($override?->id)
        ->worked_hours->toBe($expectedWorkedHours)
        ->holiday_worked_hours->toBe($expectedHolidayHours)
        ->requires_review->toBeFalse();
})->with([
    'company treats the holiday as a normal Friday' => [false, '7.5', '0.0'],
    'company keeps global holiday pay' => [true, '0.0', '16.0'],
]);

test('correcting punches recalculates hours but keeps review for admin resolution', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'late',
        'first_in' => '08:10:00',
        'late_minutes' => 10,
        'late_penalty_hours' => 1,
        'has_missing_punch' => true,
        'requires_review' => true,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:30',
            'second_in' => '12:30',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-19')
        ->firstOrFail();

    expect($record)
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->worked_hours->toBe('8.0')
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain('Status review dipertahankan sampai admin menghapusnya secara manual.')
        ->review_resolved_at->toBeNull();
});

test('inline edit removes late status when corrected punches are on schedule', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create();
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'status' => 'late',
        'first_in' => '08:10:00',
        'late_minutes' => 10,
        'late_penalty_hours' => 1,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'late',
            'first_in' => '08:00',
            'first_out' => '11:30',
            'second_in' => '12:30',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-19')
        ->firstOrFail();

    expect($record)
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.status', 'present')
            ->where('records.data.0.status_label', 'Hadir')
            ->where('records.data.0.late_minutes', 0));
});

test('hourly OS early break out changes actual work without becoming a late arrival', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:29',
            'second_in' => '12:30',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-19')
        ->firstOrFail();

    expect($record)
        ->status->toBe('present')
        ->worked_hours->toBe('7.0')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->comparison_notes->toContain('Keluar istirahat 1 menit lebih awal.');
});

test('inline edit applies zero tolerance to the new first break shift', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '10:59',
            'second_in' => '12:00',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->whereDate('attendance_date', '2026-11-19')
        ->firstOrFail();

    expect($record)
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->comparison_notes->toContain('Keluar istirahat 1 menit lebih awal.');
});

test('inline edit and late field markers use the developer attendance tolerance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $department = Department::factory()->create(['name' => 'Production']);
    $jabatan = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nama' => 'Tolerance Employee',
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
    ]);
    $settings = app(AttendancePolicySettings::class);

    $settings->updateToleranceMinutes(5);
    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:05',
            'first_out' => '11:30',
            'second_in' => '12:30',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull();

    $settings->updateToleranceMinutes(0);
    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:01',
            'first_out' => '11:30',
            'second_in' => '12:30',
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($record->refresh())
        ->status->toBe('late')
        ->late_minutes->toBe(1)
        ->late_penalty_hours->toBeNull();

    $controller = app(AttendanceController::class);
    $latePunchFields = new ReflectionMethod($controller, 'latePunchFields');
    $latePunchFields->setAccessible(true);

    expect($latePunchFields->invoke($controller, $record->refresh()))
        ->toBe(['first_in']);
});

test('inline edit reviews attendance when only one break punch exists', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create();

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:30',
            'second_in' => null,
            'second_out' => '17:00',
            'overtime_in' => null,
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->requires_review->toBeTrue()
        ->has_missing_punch->toBeTrue()
        ->comparison_notes->toContain('Karyawan bulanan dengan tiga punch wajib review');
});

test('inline edit reviews attendance when only one overtime punch exists', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create();

    $this->actingAs($admin)
        ->put(route('admin.attendance.update-inline'), [
            'karyawan_id' => $employee->id,
            'attendance_date' => '2026-11-19',
            'status' => 'present',
            'first_in' => '08:00',
            'first_out' => '11:30',
            'second_in' => '12:30',
            'second_out' => '17:00',
            'overtime_in' => '18:00',
            'overtime_out' => null,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->requires_review->toBeTrue()
        ->has_missing_punch->toBeTrue()
        ->comparison_notes->toContain('Pasangan masuk dan keluar lembur tidak lengkap.');
});

test('admin can resolve review without changing attendance punches', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create();
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'first_in' => '08:00:00',
        'requires_review' => true,
        'comparison_notes' => 'Punch keluar belum lengkap.',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.attendance.resolve-review', $record))
        ->assertRedirect();

    expect($record->refresh())
        ->requires_review->toBeFalse()
        ->first_in->toBe('08:00:00')
        ->comparison_notes->toBe('Punch keluar belum lengkap.')
        ->review_resolved_at->not->toBeNull()
        ->review_resolved_by->toBe($admin->id)
        ->review_resolution_note->toBe('Data ditandai sudah benar oleh admin.');
});

test('done review keeps the monthly count until review metadata is deleted', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create();
    $record = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-19',
        'requires_review' => true,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.monthly_review_count', 1));

    $this->actingAs($admin)
        ->put(route('admin.attendance.resolve-review', $record))
        ->assertRedirect();

    expect($record->refresh())
        ->requires_review->toBeFalse()
        ->review_resolved_at->not->toBeNull();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.monthly_review_count', 1));

    $this->actingAs($admin)
        ->delete(route('admin.attendance.destroy-review', $record))
        ->assertRedirect();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-19']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.monthly_review_count', 0));
});

test('admin can delete review metadata without marking data correct', function () {
    $admin = User::factory()->create(['role' => 5]);
    $record = AttendanceRecord::factory()->create([
        'requires_review' => false,
        'review_resolved_at' => now(),
        'review_resolved_by' => $admin->id,
        'review_resolution_note' => 'Data sebelumnya ditandai benar.',
    ]);

    $this->actingAs($admin)
        ->delete(route('admin.attendance.destroy-review', $record))
        ->assertRedirect();

    expect($record->refresh())
        ->requires_review->toBeFalse()
        ->review_resolved_at->toBeNull()
        ->review_resolved_by->toBeNull()
        ->review_resolution_note->toBeNull();
});

test('attendance shows monthly review count and penalty after three reviews', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['nama' => 'Monthly Review Employee']);

    foreach (range(2, 5) as $day) {
        AttendanceRecord::factory()->for($employee)->create([
            'attendance_date' => "2026-11-0{$day}",
            'requires_review' => true,
        ]);
    }

    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-11-06',
        'requires_review' => false,
        'review_resolved_at' => now(),
        'review_resolved_by' => $admin->id,
        'review_resolution_note' => 'Sudah diperiksa.',
    ]);

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-05']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.monthly_review_count', 5)
            ->where('records.data.0.review_penalty_hours', 2));
});

test('non admin cannot resolve or delete attendance review', function () {
    $user = User::factory()->create(['role' => 4]);
    $record = AttendanceRecord::factory()->create([
        'requires_review' => true,
    ]);

    $this->actingAs($user)
        ->delete(route('admin.attendance.destroy-review', $record))
        ->assertForbidden();
    $this->actingAs($user)
        ->put(route('admin.attendance.resolve-review', $record))
        ->assertForbidden();

    expect($record->refresh()->requires_review)->toBeTrue();
});

test('attendance detail returns the selected employee monthly summary', function () {
    $admin = User::factory()->create(['role' => 5]);
    $company = Company::factory()->create(['name' => 'Detail Company']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nama' => 'Monthly Detail Employee',
        'nip' => 88001,
    ]);
    $firstRecord = AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-12-02',
        'status' => 'present',
        'worked_hours' => 7,
        'overtime_hours' => 1,
        'holiday_worked_hours' => 0,
        'holiday_overtime_hours' => 0,
        'late_minutes' => 0,
        'late_penalty_hours' => null,
        'night_shift_allowance' => 1,
        'worked_days' => 1,
    ]);
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-12-03',
        'status' => 'late',
        'worked_hours' => 7,
        'overtime_hours' => 0,
        'holiday_worked_hours' => 0,
        'holiday_overtime_hours' => 0,
        'late_minutes' => 20,
        'late_penalty_hours' => 1,
        'night_shift_allowance' => 0,
        'worked_days' => 1,
    ]);
    AttendanceRecord::factory()->for($employee)->create([
        'attendance_date' => '2026-12-04',
        'status' => 'present',
        'worked_hours' => 0,
        'overtime_hours' => 0,
        'holiday_worked_hours' => 14,
        'holiday_overtime_hours' => 2,
        'late_minutes' => 0,
        'late_penalty_hours' => null,
        'night_shift_allowance' => 1,
        'worked_days' => 1,
    ]);

    $this->actingAs($admin)
        ->getJson(route('admin.attendance.detail', $firstRecord))
        ->assertOk()
        ->assertJsonPath('employee.name', 'Monthly Detail Employee')
        ->assertJsonPath('employee.company', 'Detail Company')
        ->assertJsonPath('period.value', '2026-12')
        ->assertJsonPath('summary.worked_hours', 14)
        ->assertJsonPath('summary.overtime_hours', 1)
        ->assertJsonPath('summary.holiday_worked_hours', 14)
        ->assertJsonPath('summary.holiday_overtime_hours', 2)
        ->assertJsonPath('summary.late_minutes', 20)
        ->assertJsonPath('summary.late_count', 1)
        ->assertJsonPath('summary.late_penalty_hours', 1)
        ->assertJsonPath('summary.night_shift_allowance', 2)
        ->assertJsonPath('summary.worked_days', 3)
        ->assertJsonPath('summary.half_day_count', 2)
        ->assertJsonPath('summary.record_count', 3);

    $this->actingAs(User::factory()->create(['role' => 4]))
        ->getJson(route('admin.attendance.detail', $firstRecord))
        ->assertForbidden();
});
