<?php

use App\Enums\PayrollMethod;
use App\Models\AdminVisibilitySetting;
use App\Models\AttendanceImport;
use App\Models\AttendanceRecord;
use App\Models\CalendarOverride;
use App\Models\Company;
use App\Models\Department;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\NationalHoliday;
use App\Models\SpecialWorkSchedule;
use App\Models\User;
use App\Support\Attendance\AttendancePolicySettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;

test('admin imports attendance with employee matching and schedule comparison', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $securityDepartment = Department::factory()->create(['name' => 'Security']);
    $quality = Department::factory()->create(['name' => 'Quality']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $security = Jabatan::factory()->create(['name' => 'Security']);
    $qcAging = Jabatan::factory()->create(['name' => 'QC Aging']);

    $employees = [
        1001 => Karyawan::factory()->create([
            'nip' => 1001,
            'nama' => 'Database Employee',
            'department_id' => $production->id,
            'jabatan_id' => $generalWorker->id,
            'metode_penggajian' => PayrollMethod::Monthly->value,
        ]),
        1002 => Karyawan::factory()->create([
            'nip' => 1002,
            'nama' => 'Hourly Late Employee',
            'department_id' => $production->id,
            'jabatan_id' => $generalWorker->id,
            'metode_penggajian' => PayrollMethod::Hourly->value,
        ]),
        1003 => Karyawan::factory()->create([
            'nip' => 1003,
            'nama' => 'No Punch Employee',
            'department_id' => $production->id,
            'jabatan_id' => $generalWorker->id,
        ]),
        1004 => Karyawan::factory()->create([
            'nip' => 1004,
            'nama' => 'Duplicate Punch Employee',
            'department_id' => $production->id,
            'jabatan_id' => $generalWorker->id,
        ]),
        1005 => Karyawan::factory()->create([
            'nip' => 1005,
            'nama' => 'Missing Punch Employee',
            'department_id' => $production->id,
            'jabatan_id' => $generalWorker->id,
        ]),
        2001 => Karyawan::factory()->create([
            'nip' => 2001,
            'nama' => 'Night Security',
            'department_id' => $securityDepartment->id,
            'jabatan_id' => $security->id,
        ]),
        3001 => Karyawan::factory()->create([
            'nip' => 3001,
            'nama' => 'QC Aging Employee',
            'department_id' => $quality->id,
            'jabatan_id' => $qcAging->id,
        ]),
    ];

    $file = UploadedFile::fake()->createWithContent(
        '19 november.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [1001, 'Excel Employee Name', 'PD', '7:55 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:05 PM'],
            [1002, 'Excel Late Employee', 'PD', '8:04 AM'],
            [null, null, null, '11:35 AM'],
            [null, null, null, '12:25 PM'],
            [null, null, null, '5:00 PM'],
            [1003, 'No Punch Employee', 'PD', null],
            [1004, 'Duplicate Punch Employee', 'PD', '7:58 AM'],
            [null, null, null, '7:58 AM'],
            [null, null, null, '7:58 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:00 PM'],
            [1005, 'Missing Punch Employee', 'PD', '7:55 AM'],
            [null, null, null, '12:00 PM'],
            [null, null, null, '5:00 PM'],
            [2001, 'Night Security', 'Security', '7:45 PM'],
            [null, null, null, '7:05 AM+'],
            [3001, 'QC Aging Employee', 'Quality', '8:00 AM'],
            [null, null, null, '11:00 AM'],
            [null, null, null, '12:00 PM'],
            [null, null, null, '5:00 PM'],
            [9999, 'Unknown Employee', 'PD', '7:45 AM'],
            [null, null, null, '12:00 PM'],
            [null, null, null, '1:00 PM'],
            [null, null, null, '5:00 PM'],
        ]),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirectToRoute('admin.attendance.index', [
            'date' => '2026-11-19',
        ]);

    $import = AttendanceImport::query()->firstOrFail();

    expect($import)
        ->attendance_date->toDateString()->toBe('2026-11-19')
        ->and($import->processed_employee_count)->toBe(6)
        ->and($import->skipped_without_punch_count)->toBe(1)
        ->and($import->unmatched_employee_count)->toBe(1)
        ->and($import->raw_punch_count)->toBe(23)
        ->and($import->duplicate_punch_count)->toBe(2)
        ->and($import->missing_punch_count)->toBe(1)
        ->and($import->late_count)->toBe(1)
        ->and($import->unmatched_user_ids)->toBe(['9999']);

    $records = AttendanceRecord::query()
        ->where('attendance_import_id', $import->id)
        ->get()
        ->keyBy('karyawan_id');

    expect($records)->toHaveCount(6)
        ->and($records->has($employees[1003]->id))->toBeFalse();

    expect($records[$employees[1001]->id])
        ->status->toBe('present')
        ->shift->toBe('day')
        ->schedule_profile->toBe('general')
        ->first_in->toBe('07:55:00')
        ->first_out->toBe('11:30:00')
        ->second_in->toBe('12:30:00')
        ->second_out->toBe('17:05:00')
        ->worked_hours->toBe('8.0')
        ->night_shift_allowance->toBe('0.0')
        ->raw_punch_count->toBe(4)
        ->effective_punch_count->toBe(4)
        ->late_minutes->toBe(0)
        ->has_missing_punch->toBeFalse();

    expect($records[$employees[1002]->id])
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->late_penalty_hours->toBeNull();

    expect($records[$employees[1004]->id])
        ->raw_punch_count->toBe(6)
        ->effective_punch_count->toBe(4)
        ->duplicate_punch_count->toBe(2)
        ->first_in->toBe('07:58:00')
        ->first_out->toBe('11:30:00')
        ->second_in->toBe('12:30:00')
        ->second_out->toBe('17:00:00')
        ->has_duplicate_punch->toBeTrue()
        ->requires_review->toBeFalse();

    expect($records[$employees[1005]->id])
        ->effective_punch_count->toBe(3)
        ->has_missing_punch->toBeTrue()
        ->early_leave_minutes->toBe(0);

    expect($records[$employees[2001]->id])
        ->status->toBe('present')
        ->schedule_profile->toBe('security')
        ->shift->toBe('night')
        ->effective_punch_count->toBe(2)
        ->has_missing_punch->toBeFalse()
        ->first_in->toBe('19:45:00')
        ->first_out->toBeNull()
        ->second_in->toBeNull()
        ->second_out->toBe('07:05:00')
        ->last_out_day_offset->toBe(1)
        ->worked_hours->toBe('8.0')
        ->night_shift_allowance->toBe('1.0')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->early_leave_minutes->toBe(0)
        ->requires_review->toBeFalse();

    expect($records[$employees[3001]->id])
        ->schedule_profile->toBe('qc_aging')
        ->requires_review->toBeFalse();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-19',
            'search' => 'Database Employee',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Attendance/Index')
            ->where('records.data.0.employee.name', 'Database Employee')
            ->where('records.data.0.first_in', '07:55')
            ->where('records.data.0.clock_slots.1.time', '11:30')
            ->where('recentImports.0.filename', '19 november.xlsx')
            ->where('stats.incomplete', 1));
});

test('attendance import doubles regular and overtime hours on a national holiday', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 5001,
        'nama' => 'Holiday Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    NationalHoliday::factory()->create([
        'name' => 'Hari Libur Uji',
        'starts_on' => '2026-11-19',
        'ends_on' => '2026-11-19',
        'total_days' => 1,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'holiday.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Holiday Employee', 'Production', '8:00 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '6:30 PM'],
        ]),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe('0.0')
        ->overtime_hours->toBe('0.0')
        ->holiday_worked_hours->toBe('16.0')
        ->holiday_overtime_hours->toBe('3.0')
        ->comparison_notes->toContain('dikali 2');
});

test('attendance import applies a company calendar override on a national holiday', function () {
    $admin = User::factory()->create(['role' => 5]);
    $company = Company::factory()->create(['name' => 'Company Hari Kerja']);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 5002,
        'nama' => 'Company Workday Employee',
        'company_id' => $company->id,
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    NationalHoliday::factory()->create([
        'name' => 'Libur Nasional Jumat',
        'starts_on' => '2026-11-20',
        'ends_on' => '2026-11-20',
    ]);
    $override = CalendarOverride::factory()->create([
        'company_id' => $company->id,
        'calendar_date' => '2026-11-20',
        'name' => 'Jumat tetap masuk',
        'is_holiday_pay' => false,
        'schedule_day_type' => 'friday',
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'company-workday.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '20'],
            [$employee->nip, 'Company Workday Employee', 'Production', '8:00 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-20'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->is_holiday_pay->toBeFalse()
        ->calendar_override_id->toBe($override->id)
        ->worked_hours->toBe('7.5')
        ->holiday_worked_hours->toBe('0.0')
        ->comparison_notes->toContain('diperlakukan sebagai hari kerja');
});

test('attendance import maps checkout near the shift end before overtime', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 2017,
        'nama' => 'Patmawati',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'patmawati.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Patmawati', 'Production', '7:41 AM'],
            [null, null, null, '12:05 PM'],
            [null, null, null, '12:54 PM'],
            [null, null, null, '5:49 PM'],
            [null, null, null, '8:06 PM'],
        ]),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->first_in->toBe('07:41:00')
        ->first_out->toBe('12:05:00')
        ->second_in->toBe('12:54:00')
        ->second_out->toBe('17:49:00')
        ->overtime_in->toBe('20:06:00')
        ->overtime_out->toBeNull()
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('0.5')
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain('Punch masuk lembur ditemukan tanpa punch keluar lembur.');
});

test('attendance import maps two effective punches to first in and second out', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6017,
        'nama' => 'Two Punch Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'two-punch.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '24'],
            [$employee->nip, 'Two Punch Employee', 'Production', '6:46 AM'],
            [null, null, null, '6:46 AM'],
            [null, null, null, '6:47 AM'],
            [null, null, null, null],
            [null, null, null, null],
            [null, null, null, '4:05 PM'],
        ], '2026-11-24'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->first_in->toBe('06:46:00')
        ->first_out->toBeNull()
        ->second_in->toBeNull()
        ->second_out->toBe('16:05:00')
        ->raw_punch_count->toBe(4)
        ->effective_punch_count->toBe(2)
        ->duplicate_punch_count->toBe(2)
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeFalse()
        ->worked_hours->toBe('8.0')
        ->comparison_notes->toContain(
            'Karyawan bulanan: jam kerja reguler memakai maksimum jadwal; keterlambatan dan keluar cepat tidak mengurangi jam kerja.',
        );
});

test('attendance import calculates hourly partial punch pairs from actual work segments', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $morningEmployee = Karyawan::factory()->create([
        'nip' => 6096,
        'nama' => 'Partial Morning Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $afternoonEmployee = Karyawan::factory()->create([
        'nip' => 6097,
        'nama' => 'Partial Afternoon Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'partial-two-punch.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$morningEmployee->nip, 'Partial Morning Employee', 'Production', '8:00 AM'],
            [null, null, null, '10:00 AM'],
            [$afternoonEmployee->nip, 'Partial Afternoon Employee', 'Production', '12:15 PM'],
            [null, null, null, '3:45 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $records = AttendanceRecord::query()
        ->whereIn('karyawan_id', [$morningEmployee->id, $afternoonEmployee->id])
        ->get()
        ->keyBy('karyawan_id');

    expect($records[$morningEmployee->id])
        ->first_in->toBe('08:00:00')
        ->first_out->toBe('10:00:00')
        ->second_in->toBeNull()
        ->second_out->toBeNull()
        ->worked_hours->toBe('2.0')
        ->overtime_hours->toBe('0.0')
        ->requires_review->toBeTrue()
        ->and($records[$afternoonEmployee->id])
        ->first_in->toBeNull()
        ->first_out->toBeNull()
        ->second_in->toBe('12:15:00')
        ->second_out->toBe('15:45:00')
        ->worked_hours->toBe('2.8')
        ->overtime_hours->toBe('0.0')
        ->requires_review->toBeTrue();
});

test('attendance import rounds second in start to the next hour for Friday partial pairs', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $morningEmployee = Karyawan::factory()->create([
        'nip' => 6094,
        'nama' => 'Friday Partial Morning',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $afternoonEmployee = Karyawan::factory()->create([
        'nip' => 6095,
        'nama' => 'Friday Partial Afternoon',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'friday-partial-two-punch.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '20'],
            [$morningEmployee->nip, 'Friday Partial Morning', 'Production', '8:15 AM'],
            [null, null, null, '10:45 AM'],
            [$afternoonEmployee->nip, 'Friday Partial Afternoon', 'Production', '12:15 PM'],
            [null, null, null, '3:45 PM'],
        ], '2026-11-20'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $records = AttendanceRecord::query()
        ->whereIn('karyawan_id', [$morningEmployee->id, $afternoonEmployee->id])
        ->get()
        ->keyBy('karyawan_id');

    expect($records[$morningEmployee->id])
        ->first_in->toBe('08:15:00')
        ->first_out->toBe('10:45:00')
        ->worked_hours->toBe('1.5')
        ->requires_review->toBeTrue()
        ->and($records[$afternoonEmployee->id])
        ->second_in->toBe('12:15:00')
        ->second_out->toBe('15:45:00')
        ->worked_hours->toBe('2.8')
        ->requires_review->toBeTrue();
});

test('attendance import splits Saturday second in and second out at the day shift checkout', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6098,
        'nama' => 'Saturday Partial Afternoon',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'saturday-partial-two-punch.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '21'],
            [$employee->nip, 'Saturday Partial Afternoon', 'Production', '1:30 PM'],
            [null, null, null, '6:00 PM'],
        ], '2026-11-21'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->shift->toBe('day')
        ->expected_check_out->toBe('15:00:00')
        ->second_in->toBe('13:30:00')
        ->second_out->toBe('18:00:00')
        ->worked_hours->toBe('1.0')
        ->overtime_hours->toBe('3.0')
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain('Jam mulai efektif second in: 14:00.');
});

test('attendance import maps the break pair inside the configured break window', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6021,
        'nama' => 'Break Window Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'break-window.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '20'],
            [$employee->nip, 'Break Window Employee', 'Production', '7:36 AM'],
            [null, null, null, '7:47 AM'],
            [null, null, null, '7:47 AM'],
            [null, null, null, '12:03 PM'],
            [null, null, null, '12:03 PM'],
            [null, null, null, '12:12 PM'],
            [null, null, null, '12:42 PM'],
            [null, null, null, '12:42 PM'],
            [null, null, null, '6:03 PM'],
            [null, null, null, '6:03 PM'],
        ], '2026-11-20'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->first_in->toBe('07:36:00')
        ->first_out->toBe('12:03:00')
        ->second_in->toBe('12:42:00')
        ->second_out->toBe('18:03:00')
        ->overtime_in->toBeNull()
        ->overtime_out->toBeNull()
        ->raw_punch_count->toBe(10)
        ->effective_punch_count->toBe(5)
        ->duplicate_punch_count->toBe(5)
        ->worked_hours->toBe('7.5')
        ->overtime_hours->toBe('1.0')
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeFalse();
});

test('attendance import chooses the break pair by the closest scheduled window', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6022,
        'nama' => 'Break Window Score Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'break-window-score.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Break Window Score Employee', 'Production', '8:00 AM'],
            [null, null, null, '10:50 AM'],
            [null, null, null, '11:05 AM'],
            [null, null, null, '1:40 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->first_out->toBe('10:50:00')
        ->second_in->toBe('11:05:00')
        ->second_out->toBe('17:00:00')
        ->worked_hours->toBe('8.0')
        ->ignored_punch_count->toBe(1);
});

test('attendance import keeps a first out before the first break in the first window', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6023,
        'nama' => 'Early First Break Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'early-first-break.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Early First Break Employee', 'Production', '8:00 AM'],
            [null, null, null, '10:00 AM'],
            [null, null, null, '12:00 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->first_out->toBe('10:00:00')
        ->second_in->toBe('12:00:00')
        ->worked_hours->toBe('8.0');
});

test('attendance import maps the new production break shifts', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $dayEmployee = Karyawan::factory()->create([
        'nip' => 6091,
        'nama' => 'Break Shift One Day',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $nightEmployee = Karyawan::factory()->create([
        'nip' => 6092,
        'nama' => 'Break Shift One Night',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'break-shift-one.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$dayEmployee->nip, 'Break Shift One Day', 'Production', '8:00 AM'],
            [null, null, null, '11:00 AM'],
            [null, null, null, '12:00 PM'],
            [null, null, null, '5:00 PM'],
            [$nightEmployee->nip, 'Break Shift One Night', 'Production', '8:00 PM'],
            [null, null, null, '11:30 PM'],
            [null, null, null, '12:00 AM+'],
            [null, null, null, '5:00 AM+'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $records = AttendanceRecord::query()
        ->whereIn('karyawan_id', [$dayEmployee->id, $nightEmployee->id])
        ->get()
        ->keyBy('karyawan_id');

    expect($records[$dayEmployee->id])
        ->first_out->toBe('11:00:00')
        ->second_in->toBe('12:00:00')
        ->worked_hours->toBe('8.0')
        ->requires_review->toBeFalse()
        ->and($records[$nightEmployee->id])
        ->shift->toBe('night')
        ->first_out->toBe('23:30:00')
        ->second_in->toBe('00:00:00')
        ->worked_hours->toBe('8.0')
        ->requires_review->toBeFalse();
});

test('attendance import maps checkout after a missing break return to second out', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6095,
        'nama' => 'Missing Break Return Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'missing-break-return.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Missing Break Return Employee', 'Production', '6:47 AM'],
            [null, null, null, '12:17 PM'],
            [null, null, null, '6:02 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->first_in->toBe('06:47:00')
        ->first_out->toBe('12:17:00')
        ->second_in->toBeNull()
        ->second_out->toBe('18:02:00')
        ->overtime_in->toBeNull()
        ->overtime_out->toBeNull()
        ->requires_review->toBeTrue();
});

test('attendance import remaps punches using the active special schedule', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6096,
        'nama' => 'Special Schedule Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $specialSchedule = SpecialWorkSchedule::factory()->create([
        'name' => 'Jadwal Ramadan Uji',
        'starts_on' => '2026-11-19',
        'ends_on' => '2026-11-19',
        'schedule_profile' => 'general',
        'day_type' => 'sunday_thursday',
        'shift' => 'day',
        'check_in' => '09:00:00',
        'check_out' => '16:00:00',
        'check_out_day_offset' => 0,
        'standard_work_hours' => 6,
        'expected_punch_count' => 4,
        'overtime_starts_at' => '17:00:00',
        'overtime_ends_at' => '20:00:00',
    ]);
    $specialSchedule->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:00',
        'break_in' => '13:00',
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'special-schedule.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Special Schedule Employee', 'Production', '8:55 AM'],
            [null, null, null, '12:05 PM'],
            [null, null, null, '1:05 PM'],
            [null, null, null, '4:02 PM'],
            [null, null, null, '5:10 PM'],
            [null, null, null, '7:20 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->expected_check_in->toBe('09:00:00')
        ->expected_check_out->toBe('16:00:00')
        ->first_in->toBe('08:55:00')
        ->first_out->toBe('12:05:00')
        ->second_in->toBe('13:05:00')
        ->second_out->toBe('16:02:00')
        ->overtime_in->toBe('17:10:00')
        ->overtime_out->toBe('19:20:00');
});

test('attendance import keeps a midday break punch out of second out and applies late night allowance rules', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $halfDayEmployee = Karyawan::factory()->create([
        'nip' => 6093,
        'nama' => 'Half Day Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $lateNightEmployee = Karyawan::factory()->create([
        'nip' => 6094,
        'nama' => 'Late Night Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'half-day-and-late-night.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$halfDayEmployee->nip, 'Half Day Employee', 'Production', '7:38 AM'],
            [null, null, null, '12:04 PM'],
            [$lateNightEmployee->nip, 'Late Night Employee', 'Production', '8:10 PM'],
            [null, null, null, '11:00 PM'],
            [null, null, null, '12:00 AM+'],
            [null, null, null, '5:00 AM+'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $records = AttendanceRecord::query()
        ->whereIn('karyawan_id', [$halfDayEmployee->id, $lateNightEmployee->id])
        ->get()
        ->keyBy('karyawan_id');

    expect($records[$halfDayEmployee->id])
        ->status->toBe('present')
        ->first_out->toBe('12:04:00')
        ->second_in->toBeNull()
        ->second_out->toBeNull()
        ->worked_hours->toBe('8.0')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->requires_review->toBeTrue()
        ->and($records[$lateNightEmployee->id])
        ->shift->toBe('night')
        ->status->toBe('late')
        ->worked_hours->toBe('8.0')
        ->night_shift_allowance->toBe('0.0');
});

test('attendance import ignores extra punches still inside the break window', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6027,
        'nama' => 'Break Window Noise Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'break-window-noise.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Break Window Noise Employee', 'Production', '5:04 AM'],
            [null, null, null, '7:21 AM'],
            [null, null, null, '7:36 AM'],
            [null, null, null, '11:33 AM'],
            [null, null, null, '11:35 AM'],
            [null, null, null, '12:22 PM'],
            [null, null, null, '12:22 PM'],
            [null, null, null, '12:52 PM'],
            [null, null, null, '5:30 PM'],
            [null, null, null, '7:03 PM'],
            [null, null, null, '7:03 PM'],
            [null, null, null, '7:40 PM'],
            [null, null, null, '7:47 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->first_in->toBe('05:04:00')
        ->first_out->toBe('11:33:00')
        ->second_in->toBe('12:22:00')
        ->second_out->toBe('17:30:00')
        ->overtime_in->toBe('19:03:00')
        ->overtime_out->toBe('19:40:00')
        ->ignored_punch_count->toBe(3)
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeFalse();
});

test('attendance import marks an early break out as late for day and night shifts', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $dayEmployee = Karyawan::factory()->create([
        'nip' => 6022,
        'nama' => 'Early Day Break Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $nightEmployee = Karyawan::factory()->create([
        'nip' => 6023,
        'nama' => 'Early Night Break Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'early-break.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$dayEmployee->nip, 'Early Day Break Employee', 'Production', '8:00 AM'],
            [null, null, null, '11:29 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:00 PM'],
            [$nightEmployee->nip, 'Early Night Break Employee', 'Production', '8:00 PM'],
            [null, null, null, '11:29 PM'],
            [null, null, null, '11:30 PM'],
            [null, null, null, '5:00 AM+'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $records = AttendanceRecord::query()
        ->whereIn('karyawan_id', [$dayEmployee->id, $nightEmployee->id])
        ->get()
        ->keyBy('karyawan_id');

    expect($records[$dayEmployee->id])
        ->first_out->toBe('11:29:00')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->comparison_notes->toContain('Keluar istirahat 1 menit lebih awal.');

    expect($records[$nightEmployee->id])
        ->shift->toBe('night')
        ->first_out->toBe('23:29:00')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->late_penalty_hours->toBeNull()
        ->comparison_notes->toContain('Keluar istirahat 1 menit lebih awal.');
});

test('attendance import deducts one regular hour when first out precedes the first break', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6024,
        'nama' => 'Early First Out Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'early-first-out.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Early First Out Employee', 'Production', '7:35 AM'],
            [null, null, null, '10:59 AM'],
            [null, null, null, '11:45 AM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()
        ->where('karyawan_id', $employee->id)
        ->firstOrFail();

    expect($record)
        ->worked_hours->toBe('7.0')
        ->status->toBe('present')
        ->late_minutes->toBe(0)
        ->comparison_notes->toContain(
            'Jam kerja reguler: maksimum 8 jam - total potongan 1 jam (first out 1 jam) = 7 jam.',
        );
});

test('attendance import maps a late break return beyond the break grace window', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6098,
        'nama' => 'Late Break Return Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'late-break-return.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '23'],
            [$employee->nip, 'Late Break Return Employee', 'Production', '8:00 AM'],
            [null, null, null, '11:43 AM'],
            [null, null, null, '2:04 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-23'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    expect(AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail())
        ->first_out->toBe('11:43:00')
        ->second_in->toBe('14:04:00')
        ->second_out->toBe('17:00:00')
        ->status->toBe('late')
        ->late_minutes->toBe(94)
        ->worked_hours->toBe('6.0')
        ->requires_review->toBeFalse()
        ->comparison_notes->toContain('Terlambat masuk istirahat 94 menit.');
});

test('attendance import deducts regular work hours by full late hours', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $fourMinuteEmployee = Karyawan::factory()->create([
        'nip' => 6028,
        'nama' => 'Four Minute Late',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $lateArrivalEmployee = Karyawan::factory()->create([
        'nip' => 6029,
        'nama' => 'Late Arrival Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'late-work-deduction.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$fourMinuteEmployee->nip, 'Four Minute Late', 'Production', '8:04 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:00 PM'],
            [$lateArrivalEmployee->nip, 'Late Arrival Employee', 'Production', '9:53 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $records = AttendanceRecord::query()
        ->whereIn('karyawan_id', [$fourMinuteEmployee->id, $lateArrivalEmployee->id])
        ->get()
        ->keyBy('karyawan_id');

    expect($records[$fourMinuteEmployee->id])
        ->late_minutes->toBe(4)
        ->late_penalty_hours->toBeNull()
        ->worked_hours->toBe('7.0')
        ->status->toBe('late');

    expect($records[$lateArrivalEmployee->id])
        ->late_minutes->toBe(113)
        ->late_penalty_hours->toBeNull()
        ->worked_hours->toBe('6.0')
        ->status->toBe('late');
});

test('attendance import uses the configured attendance tolerance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6032,
        'nama' => 'Configured Tolerance',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    AdminVisibilitySetting::factory()->create(['id' => 1]);
    app(AttendancePolicySettings::class)->updateToleranceMinutes(0);
    $file = UploadedFile::fake()->createWithContent(
        'configured-tolerance.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Configured Tolerance', 'Production', '8:03 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->status->toBe('late')
        ->late_minutes->toBe(3)
        ->late_penalty_hours->toBeNull()
        ->worked_hours->toBe('7.0');
});

test('attendance import deducts holiday work hours by late penalty hours', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6030,
        'nama' => 'Holiday Late Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'holiday-late-deduction.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '22'],
            [$employee->nip, 'Holiday Late Employee', 'Production', '9:01 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-22'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->is_holiday_pay->toBeTrue()
        ->worked_hours->toBe('0.0')
        ->holiday_worked_hours->toBe('14.0')
        ->late_penalty_hours->toBeNull()
        ->late_minutes->toBe(61)
        ->status->toBe('late');
});

test('attendance import applies second in return time and tolerance', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6031,
        'nama' => 'Late Break Return',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'late-break-return.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Late Break Return', 'Production', '8:00 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:34 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->status->toBe('late')
        ->late_minutes->toBe(4)
        ->late_penalty_hours->toBeNull()
        ->worked_hours->toBe('7.0')
        ->comparison_notes->toContain('Terlambat masuk istirahat 4 menit.');
});

test('attendance import keeps an active review after corrected punches are imported', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6020,
        'nama' => 'Corrected Punch Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $incompleteFile = UploadedFile::fake()->createWithContent(
        'incomplete-punch.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Corrected Punch Employee', 'Production', '8:00 AM'],
        ], '2026-11-19'),
    );
    $correctedFile = UploadedFile::fake()->createWithContent(
        'corrected-punch.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Corrected Punch Employee', 'Production', '8:00 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '12:30 PM'],
            [null, null, null, '5:00 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $incompleteFile,
        ])
        ->assertRedirect();
    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $correctedFile,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->worked_hours->toBe('8.0')
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain('Status review dipertahankan sampai admin menghapusnya secara manual.');
});

test('attendance import counts saturday night work from seventeen and overtime after midnight', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6018,
        'nama' => 'Saturday Night Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'saturday-night.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '21'],
            [$employee->nip, 'Saturday Night Employee', 'Production', '4:39 PM'],
            [null, null, null, '1:03 AM+'],
        ], '2026-11-21'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->expected_check_in->toBe('17:00:00')
        ->expected_check_out->toBe('00:00:00')
        ->first_in->toBe('16:39:00')
        ->second_out->toBe('01:03:00')
        ->second_out_day_offset->toBe(1)
        ->worked_hours->toBe('6.0')
        ->overtime_hours->toBe('1.0');
});

test('attendance import infers next day on night shift punches without plus suffix', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6026,
        'nama' => 'Night Rollover Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'night-rollover.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '20'],
            [$employee->nip, 'Night Rollover Employee', 'Production', '7:46 PM'],
            [null, null, null, '12:01 AM'],
            [null, null, null, '12:52 AM'],
            [null, null, null, '6:33 AM'],
        ], '2026-11-20'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->first_in->toBe('19:46:00')
        ->first_out->toBe('00:01:00')
        ->first_out_day_offset->toBe(1)
        ->second_in->toBe('00:52:00')
        ->second_in_day_offset->toBe(1)
        ->second_out->toBe('06:33:00')
        ->second_out_day_offset->toBe(1)
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('1.5')
        ->night_shift_allowance->toBe('1.0')
        ->requires_review->toBeFalse();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', ['date' => '2026-11-20']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('records.data.0.first_out_day_offset', 1));
});

test('attendance import does not count saturday overtime under thirty minutes after midnight', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 6028,
        'nama' => 'Saturday Short Overtime Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'saturday-short-overtime.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '21'],
            [$employee->nip, 'Saturday Short Overtime Employee', 'Production', '4:33 PM'],
            [null, null, null, '8:36 PM'],
            [null, null, null, '9:10 PM'],
            [null, null, null, '12:12 AM+'],
        ], '2026-11-21'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->shift->toBe('night')
        ->expected_check_in->toBe('17:00:00')
        ->expected_check_out->toBe('00:00:00')
        ->worked_hours->toBe('6.0')
        ->overtime_hours->toBe('0.0');
});

test('attendance import caps saturday security regular work at six hours', function () {
    $admin = User::factory()->create(['role' => 5]);
    $securityDepartment = Department::factory()->create(['name' => 'Security']);
    $securityPosition = Jabatan::factory()->create(['name' => 'Security']);
    $employee = Karyawan::factory()->create([
        'nip' => 6019,
        'nama' => 'Saturday Security Employee',
        'department_id' => $securityDepartment->id,
        'jabatan_id' => $securityPosition->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'security-overtime.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '21'],
            [$employee->nip, 'Saturday Security Employee', 'Security', '5:00 PM'],
            [null, null, null, '1:00 AM+'],
        ], '2026-11-21'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('security')
        ->shift->toBe('night')
        ->expected_check_out->toBe('00:00:00')
        ->worked_hours->toBe('6.0')
        ->overtime_hours->toBe('2.0')
        ->night_shift_allowance->toBe('1.0')
        ->has_missing_punch->toBeFalse();
});

test('attendance import ignores extra punches for two-punch security', function () {
    $admin = User::factory()->create(['role' => 5]);
    $securityDepartment = Department::factory()->create(['name' => 'Security']);
    $securityPosition = Jabatan::factory()->create(['name' => 'Security']);
    $employee = Karyawan::factory()->create([
        'nip' => 6024,
        'nama' => 'Two Punch Saturday Security',
        'department_id' => $securityDepartment->id,
        'jabatan_id' => $securityPosition->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'two-punch-security.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '21'],
            [$employee->nip, 'Two Punch Saturday Security', 'Security', '7:02 PM'],
            [null, null, null, '7:02 PM'],
            [null, null, null, '7:02 PM'],
            [null, null, null, '7:25 PM'],
            [null, null, null, '7:26 PM'],
            [null, null, null, '7:26 PM'],
            [null, null, null, '7:09 AM+'],
            [null, null, null, '7:09 AM+'],
            [null, null, null, '7:09 AM+'],
            [null, null, null, '7:09 AM+'],
        ], '2026-11-21'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->schedule_profile->toBe('security')
        ->shift->toBe('night')
        ->first_in->toBe('19:02:00')
        ->first_out->toBeNull()
        ->second_in->toBeNull()
        ->second_out->toBe('07:09:00')
        ->second_out_day_offset->toBe(1)
        ->overtime_in->toBeNull()
        ->overtime_out->toBeNull()
        ->raw_punch_count->toBe(10)
        ->effective_punch_count->toBe(3)
        ->duplicate_punch_count->toBe(7)
        ->ignored_punch_count->toBe(1)
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeFalse()
        ->comparison_notes->toContain('1 punch tambahan diabaikan setelah pemetaan slot.');
});

test('attendance import reviews security when two punches are near checkout', function () {
    $admin = User::factory()->create(['role' => 5]);
    $securityDepartment = Department::factory()->create(['name' => 'Security']);
    $securityPosition = Jabatan::factory()->create(['name' => 'Security']);
    $employee = Karyawan::factory()->create([
        'nip' => 6025,
        'nama' => 'Ambiguous Security Checkout',
        'department_id' => $securityDepartment->id,
        'jabatan_id' => $securityPosition->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'ambiguous-security-checkout.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Ambiguous Security Checkout', 'Security', '7:46 PM'],
            [null, null, null, '12:02 AM+'],
            [null, null, null, '12:30 AM+'],
            [null, null, null, '6:02 AM+'],
            [null, null, null, '6:58 AM+'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->first_in->toBe('19:46:00')
        ->first_out->toBeNull()
        ->second_in->toBeNull()
        ->second_out->toBe('06:58:00')
        ->second_out_day_offset->toBe(1)
        ->ignored_punch_count->toBe(3)
        ->has_missing_punch->toBeFalse()
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain('2 punch berada di sekitar jam pulang Security; checkout perlu ditinjau.');
});

test('attendance import keeps a fourth punch inside fifty nine minutes as second checkout', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 7017,
        'nama' => 'Late Checkout Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'late-checkout.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Late Checkout Employee', 'Production', '7:20 AM'],
            [null, null, null, '12:05 PM'],
            [null, null, null, '12:31 PM'],
            [null, null, null, '5:50 PM'],
        ]),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->second_out->toBe('17:50:00')
        ->overtime_out->toBeNull()
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('0.5');
});

test('attendance import keeps a fourth punch after the overtime threshold as second checkout', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $employee = Karyawan::factory()->create([
        'nip' => 7018,
        'nama' => 'Long Work Employee',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'long-work.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Long Work Employee', 'Production', '8:00 AM'],
            [null, null, null, '12:00 PM'],
            [null, null, null, '1:00 PM'],
            [null, null, null, '8:06 PM'],
        ]),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $record = AttendanceRecord::query()->where('karyawan_id', $employee->id)->firstOrFail();

    expect($record)
        ->second_out->toBe('20:06:00')
        ->overtime_out->toBeNull()
        ->worked_hours->toBe('8.0')
        ->overtime_hours->toBe('3.0');
});

test('attendance import rejects a multi-day workbook', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['nip' => 1001]);
    $file = UploadedFile::fake()->createWithContent(
        'multi-day.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$employee->nip, 'Employee', 'Production', '8:00 AM'],
        ], '2026-11-19', '2026-11-20'),
    );

    $this->actingAs($admin)
        ->from(route('admin.attendance.index'))
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect(route('admin.attendance.index'))
        ->assertSessionHasErrors('attendance_file');

    expect(AttendanceImport::query()->count())->toBe(0);
});

test('attendance import forbids users who cannot manage payroll', function () {
    $user = User::factory()->create(['role' => 4]);

    $this->actingAs($user)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => UploadedFile::fake()->create('attendance.xlsx', 10),
        ])
        ->assertForbidden();
});

test('monthly import rejects a two-punch break pair and any three-punch sequence', function () {
    $admin = User::factory()->create(['role' => 5]);
    $production = Department::factory()->create(['name' => 'Production']);
    $generalWorker = Jabatan::factory()->create(['name' => 'General Worker']);
    $breakPairEmployee = Karyawan::factory()->create([
        'nip' => 6041,
        'nama' => 'Monthly Break Pair',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $threePunchEmployee = Karyawan::factory()->create([
        'nip' => 6042,
        'nama' => 'Monthly Three Punch',
        'department_id' => $production->id,
        'jabatan_id' => $generalWorker->id,
    ]);
    $file = UploadedFile::fake()->createWithContent(
        'monthly-partial-punches.xlsx',
        attendanceImportWorkbook([
            ['User ID', 'Name', 'Department', '19'],
            [$breakPairEmployee->nip, 'Monthly Break Pair', 'Production', '11:30 AM'],
            [null, null, null, '1:00 PM'],
            [$threePunchEmployee->nip, 'Monthly Three Punch', 'Production', '8:00 AM'],
            [null, null, null, '11:30 AM'],
            [null, null, null, '1:00 PM'],
        ], '2026-11-19'),
    );

    $this->actingAs($admin)
        ->post(route('admin.attendance.import'), [
            'attendance_file' => $file,
        ])
        ->assertRedirect();

    $breakPair = AttendanceRecord::query()
        ->where('karyawan_id', $breakPairEmployee->id)
        ->firstOrFail();
    $threePunch = AttendanceRecord::query()
        ->where('karyawan_id', $threePunchEmployee->id)
        ->firstOrFail();

    expect($breakPair)
        ->first_out->toBe('11:30:00')
        ->second_in->toBe('13:00:00')
        ->worked_hours->toBe('8.0')
        ->requires_review->toBeTrue()
        ->and($threePunch)
        ->worked_hours->toBe('8.0')
        ->requires_review->toBeTrue()
        ->comparison_notes->toContain('Karyawan bulanan dengan tiga punch wajib review');
});

/**
 * @param  list<array{0: int|string|null, 1: string|null, 2: string|null, 3: string|null}>  $rows
 */
function attendanceImportWorkbook(
    array $rows,
    string $periodStart = '2026-11-19',
    ?string $periodEnd = null,
): string {
    $periodEnd ??= $periodStart;
    $directory = sys_get_temp_dir();
    File::ensureDirectoryExists($directory);
    $path = $directory.'/attendance-import-'.bin2hex(random_bytes(6)).'.xlsx';
    $archive = new ZipArchive;

    if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Unable to create attendance workbook fixture.');
    }

    try {
        $archive->addFromString('[Content_Types].xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
    <Default Extension="xml" ContentType="application/xml"/>
    <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
    <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>
XML);
        $archive->addFromString('_rels/.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML);
        $archive->addFromString('xl/workbook.xml', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
    <sheets>
        <sheet name="Attendance Logs" sheetId="1" r:id="rId1"/>
    </sheets>
</workbook>
XML);
        $archive->addFromString('xl/_rels/workbook.xml.rels', <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
</Relationships>
XML);

        $sheetRows = [
            ['Attendance Logs', null, null, null],
            ["Period : {$periodStart} ~ {$periodEnd}", null, null, null],
        ];
        $sheetRows = [...$sheetRows, ...$rows];
        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        foreach ($sheetRows as $rowIndex => $row) {
            $rowNumber = $rowIndex + 1;
            $sheetXml .= '<row r="'.$rowNumber.'">';

            foreach (['A', 'B', 'C', 'D'] as $columnIndex => $column) {
                $value = $row[$columnIndex] ?? null;

                if ($value === null || $value === '') {
                    continue;
                }

                $reference = $column.$rowNumber;

                if (is_int($value) || ctype_digit((string) $value)) {
                    $sheetXml .= '<c r="'.$reference.'"><v>'.htmlspecialchars(
                        (string) $value,
                        ENT_XML1 | ENT_QUOTES,
                        'UTF-8',
                    ).'</v></c>';

                    continue;
                }

                $sheetXml .= '<c r="'.$reference.'" t="inlineStr"><is><t xml:space="preserve">'
                    .htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                    .'</t></is></c>';
            }

            $sheetXml .= '</row>';
        }

        $sheetXml .= '</sheetData></worksheet>';
        $archive->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
    } finally {
        $archive->close();
    }

    $content = File::get($path);
    File::delete($path);

    return $content;
}
