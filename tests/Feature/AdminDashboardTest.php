<?php

use App\Enums\KaryawanStatus;
use App\Models\AttendanceRecord;
use App\Models\CalendarOverride;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\User;
use App\Support\DashboardAnalyticsService;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;

test('renders the payroll dashboard with live summary data', function () {
    $user = User::factory()->create(['role' => 5, 'email_verified_at' => now()]);

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('stats')
            ->has('dashboardMonth')
            ->has('educationStats')
            ->has('employeeHighlights.month')
            ->has('employeeHighlights.birthdays')
            ->has('employeeHighlights.blacklisted_employees')
            ->where('auth.can.absenceRisk', true)
            ->where('auth.can.dashboardRisk', false)
            ->missing('turnoverByCompany')
            ->missing('halfDayAttendance')
            ->missing('employeeHighlights.absent_over_three_days')
            ->missing('employeeHighlights.birthday_distribution')
            ->has('today')
            ->where('auth.can.superAdmin', false));
});

test('redirects guests from the payroll workspace to login', function () {
    $this->get('/admin')->assertRedirect(route('login'));
});

test('dashboard renders education and exposes turnover and half-day only through risk data', function () {
    $admin = User::factory()->create(['role' => 6, 'email_verified_at' => now()]);
    $companyA = Company::factory()->create(['name' => 'Company A', 'code' => 'A']);
    $companyB = Company::factory()->create(['name' => 'Company B', 'code' => 'B']);
    $openingA = Karyawan::factory()->create([
        'company_id' => $companyA->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2026-11-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
        'pendidikan' => 'S1',
    ]);
    Karyawan::factory()->create([
        'company_id' => $companyA->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2026-12-03',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
        'pendidikan' => 'SMA/SMK',
    ]);
    Karyawan::factory()->create([
        'company_id' => $companyA->id,
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'tanggal_bergabung' => '2026-10-01',
        'tanggal_resigned' => '2026-12-10',
        'tanggal_blacklist' => null,
        'pendidikan' => 'S2',
    ]);
    Karyawan::factory()->create([
        'company_id' => $companyB->id,
        'status_karyawan' => KaryawanStatus::Blacklist->value,
        'tanggal_bergabung' => '2026-09-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => '2026-12-15',
        'pendidikan' => 'S1',
    ]);
    $halfDayEmployee = Karyawan::factory()->create([
        'company_id' => $companyB->id,
        'status_karyawan' => KaryawanStatus::Pkwtt->value,
        'tanggal_bergabung' => '2026-12-05',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
        'pendidikan' => null,
    ]);
    AttendanceRecord::factory()->for($openingA)->create([
        'attendance_date' => '2026-12-02',
        'status' => 'present',
        'worked_hours' => 7,
        'standard_work_hours' => 14,
        'late_penalty_hours' => null,
        'holiday_worked_hours' => 0,
    ]);
    $earlyLeaveEmployee = Karyawan::factory()->create([
        'company_id' => $companyA->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2026-11-15',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
        'pendidikan' => 'D3',
    ]);
    AttendanceRecord::factory()->for($earlyLeaveEmployee)->create([
        'attendance_date' => '2026-12-03',
        'status' => 'late',
        'worked_hours' => 7,
        'standard_work_hours' => 16,
        'late_penalty_hours' => 1,
        'holiday_worked_hours' => 0,
    ]);
    AttendanceRecord::factory()->for($halfDayEmployee)->create([
        'attendance_date' => '2026-12-04',
        'status' => 'present',
        'worked_hours' => 6,
        'standard_work_hours' => 14,
        'late_penalty_hours' => null,
        'holiday_worked_hours' => 0,
    ]);

    $this->actingAs($admin)
        ->get('/admin?turnover_period=monthly&month=2026-12')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('dashboardMonth.value', '2026-12')
            ->where('educationStats.total', 4)
            ->where('educationStats.items.0.level', 'SMA/SMK')
            ->where('educationStats.items.1.level', 'D3')
            ->where('educationStats.items.2.level', 'S1')
            ->where('educationStats.items.2.total', 1)
            ->missing('turnoverByCompany')
            ->missing('halfDayAttendance'));

    $this->actingAs($admin)
        ->getJson(route('admin.dashboard.data.turnover', [
            'turnover_period' => 'monthly',
            'month' => '2026-12',
        ]))
        ->assertOk()
        ->assertJsonPath('turnoverPeriod.mode', 'monthly')
        ->assertJsonPath('turnoverPeriod.year', 2026)
        ->assertJsonPath('turnoverPeriod.month', 12)
        ->assertJsonPath('turnoverByCompany.items.0.company_name', 'Company A')
        ->assertJsonPath('turnoverByCompany.items.0.opening', 3)
        ->assertJsonPath('turnoverByCompany.items.0.joined', 1)
        ->assertJsonPath('turnoverByCompany.items.0.left', 1)
        ->assertJsonPath('turnoverByCompany.items.0.closing', 3)
        ->assertJsonPath('turnoverByCompany.items.1.company_name', 'Company B')
        ->assertJsonPath('turnoverByCompany.items.1.left', 1);

    $this->actingAs($admin)
        ->getJson(route('admin.dashboard.data.half-day', ['month' => '2026-12']))
        ->assertOk()
        ->assertJsonPath('halfDayAttendance.record_count', 1)
        ->assertJsonPath('halfDayAttendance.employee_count', 1)
        ->assertJsonPath('halfDayAttendance.records.0.half_day_threshold_hours', 7);
});

test('dashboard renders yearly turnover by company', function () {
    $admin = User::factory()->create(['role' => 6, 'email_verified_at' => now()]);
    $company = Company::factory()->create(['name' => 'Company Tahunan', 'code' => 'YEAR']);

    foreach ([
        ['name' => 'Aktif 1', 'status' => KaryawanStatus::Pkwt->value, 'joined' => '2024-01-10', 'resigned' => null, 'blacklist' => null],
        ['name' => 'Aktif 2', 'status' => KaryawanStatus::Pkwt->value, 'joined' => '2024-02-10', 'resigned' => null, 'blacklist' => null],
        ['name' => 'Resigned', 'status' => KaryawanStatus::Resigned->value, 'joined' => '2024-03-10', 'resigned' => '2026-06-10', 'blacklist' => null],
        ['name' => 'Blacklist', 'status' => KaryawanStatus::Blacklist->value, 'joined' => '2024-04-10', 'resigned' => null, 'blacklist' => '2026-08-10'],
        ['name' => 'Masuk Tahun Ini', 'status' => KaryawanStatus::Pkwt->value, 'joined' => '2026-02-10', 'resigned' => null, 'blacklist' => null],
    ] as $employee) {
        Karyawan::factory()->create([
            'company_id' => $company->id,
            'nama' => $employee['name'],
            'status_karyawan' => $employee['status'],
            'tanggal_bergabung' => $employee['joined'],
            'tanggal_resigned' => $employee['resigned'],
            'tanggal_blacklist' => $employee['blacklist'],
        ]);
    }

    $this->actingAs($admin)
        ->getJson(route('admin.dashboard.data.turnover', ['year' => 2026]))
        ->assertOk()
        ->assertJsonPath('turnoverPeriod.mode', 'yearly')
        ->assertJsonPath('turnoverPeriod.year', 2026)
        ->assertJsonPath('turnoverPeriod.month', null)
        ->assertJsonPath('turnoverPeriod.label', 'Tahun 2026')
        ->assertJsonPath('turnoverByCompany.items.0.company_name', 'Company Tahunan')
        ->assertJsonPath('turnoverByCompany.items.0.opening', 4)
        ->assertJsonPath('turnoverByCompany.items.0.joined', 1)
        ->assertJsonPath('turnoverByCompany.items.0.left', 2)
        ->assertJsonPath('turnoverByCompany.items.0.closing', 3)
        ->assertJsonPath('turnoverByCompany.items.0.turnover_rate', 57.1)
        ->assertJsonPath('turnoverByCompany.totals.left', 2);
});

test('dashboard renders employee status totals birthdays and monthly employee lists', function () {
    $this->travelTo('2026-12-15 09:00:00');
    $admin = User::factory()->create(['role' => 6, 'email_verified_at' => now()]);
    $januaryBirthday = Karyawan::factory()->create([
        'nama' => 'January Birthday',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_lahir' => '1990-01-20',
        'tanggal_bergabung' => '2026-01-10',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    Karyawan::factory()->create([
        'nama' => 'December Late Birthday',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_lahir' => '1995-12-21',
        'tanggal_bergabung' => '2026-12-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    Karyawan::factory()->create([
        'nama' => 'December Early Birthday',
        'status_karyawan' => KaryawanStatus::Pkwtt->value,
        'tanggal_lahir' => '1998-12-03',
        'tanggal_bergabung' => '2025-06-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    Karyawan::factory()->create([
        'nama' => 'New Without Birthday',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_lahir' => null,
        'tanggal_bergabung' => '2026-12-05',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    Karyawan::factory()->create([
        'nama' => 'December Leaver',
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'tanggal_lahir' => '1993-02-10',
        'tanggal_bergabung' => '2026-12-10',
        'tanggal_resigned' => '2026-12-12',
        'tanggal_blacklist' => null,
    ]);
    Karyawan::factory()->create([
        'nama' => 'Blacklisted Employee',
        'status_karyawan' => KaryawanStatus::Blacklist->value,
        'tanggal_lahir' => '1994-03-10',
        'tanggal_bergabung' => '2025-04-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => '2026-12-14',
    ]);

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->where('stats.employees', 6)
            ->where('stats.activeEmployees', 4)
            ->where('stats.resignedEmployees', 1)
            ->where('stats.blacklistedEmployees', 1)
            ->where('employeeHighlights.month.value', '2026-12')
            ->has('employeeHighlights.month_options', 5)
            ->where('employeeHighlights.month_options.0.value', '2026-10')
            ->where('employeeHighlights.month_options.0.label', 'Oktober 2026')
            ->where('employeeHighlights.month_options.1.value', '2026-11')
            ->where('employeeHighlights.month_options.2.value', '2026-12')
            ->where('employeeHighlights.month_options.3.value', '2027-01')
            ->where('employeeHighlights.month_options.4.value', '2027-02')
            ->missing('employeeHighlights.birthday_distribution')
            ->has('employeeHighlights.birthdays', 2)
            ->where('employeeHighlights.birthdays.0.nama', 'December Early Birthday')
            ->where('employeeHighlights.birthdays.1.nama', 'December Late Birthday')
            ->has('employeeHighlights.new_employees', 3)
            ->where('employeeHighlights.new_employees.0.nama', 'December Leaver')
            ->has('employeeHighlights.resigned_employees', 1)
            ->where('employeeHighlights.resigned_employees.0.nama', 'December Leaver')
            ->has('employeeHighlights.blacklisted_employees', 1)
            ->where('employeeHighlights.blacklisted_employees.0.nama', 'Blacklisted Employee')
            ->where('employeeHighlights.blacklisted_employees.0.tanggal_blacklist', '2026-12-14'));

    $this->actingAs($admin)
        ->get('/admin?employee_month=2027-01')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('employeeHighlights.month.value', '2027-01')
            ->has('employeeHighlights.birthdays', 1)
            ->where('employeeHighlights.birthdays.0.nama', $januaryBirthday->nama)
            ->has('employeeHighlights.new_employees', 0)
            ->has('employeeHighlights.resigned_employees', 0)
            ->has('employeeHighlights.blacklisted_employees', 0));

    $this->actingAs($admin)
        ->getJson(route('admin.dashboard.data.birthday-distribution'))
        ->assertOk()
        ->assertJsonPath('birthdayDistribution.total', 3)
        ->assertJsonPath('birthdayDistribution.months.0.label', 'Januari')
        ->assertJsonPath('birthdayDistribution.months.0.total', 1)
        ->assertJsonPath('birthdayDistribution.months.0.percentage', 33.3)
        ->assertJsonPath('birthdayDistribution.months.1.total', 0)
        ->assertJsonPath('birthdayDistribution.months.1.percentage', 0)
        ->assertJsonPath('birthdayDistribution.months.11.label', 'Desember')
        ->assertJsonPath('birthdayDistribution.months.11.total', 2)
        ->assertJsonPath('birthdayDistribution.months.11.percentage', 66.7);
});

test('dashboard employee month choices follow the current month and reject out-of-window values', function () {
    $this->travelTo('2027-01-15 09:00:00');
    $admin = User::factory()->create(['role' => 5, 'email_verified_at' => now()]);

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('employeeHighlights.month.value', '2027-01')
            ->has('employeeHighlights.month_options', 5)
            ->where('employeeHighlights.month_options.0.value', '2026-11')
            ->where('employeeHighlights.month_options.1.value', '2026-12')
            ->where('employeeHighlights.month_options.2.value', '2027-01')
            ->where('employeeHighlights.month_options.3.value', '2027-02')
            ->where('employeeHighlights.month_options.4.value', '2027-03'));

    $this->actingAs($admin)
        ->get('/admin?employee_month=2026-05')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('employeeHighlights.month.value', '2027-01')
            ->has('employeeHighlights.month_options', 5));
});

test('dashboard lists active employees absent for more than three working days', function () {
    $this->travelTo('2026-12-11 09:00:00');
    $admin = User::factory()->create(['role' => 6, 'email_verified_at' => now()]);
    $absentEmployee = Karyawan::factory()->create([
        'nama' => 'Absent Four Days',
        'hp' => '081234567890',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2026-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    $threeDaysEmployee = Karyawan::factory()->create([
        'nama' => 'Absent Three Days',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2026-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    $leaveEmployee = Karyawan::factory()->create([
        'nama' => 'Leave Breaks Absence',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2026-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    $holidayCompany = Company::factory()->create(['name' => 'Holiday Company', 'code' => 'HOL']);
    $holidayEmployee = Karyawan::factory()->create([
        'nama' => 'Holiday Skips Absence',
        'company_id' => $holidayCompany->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2026-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    Karyawan::factory()->create([
        'nama' => 'Resigned Not Listed',
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'tanggal_bergabung' => '2026-01-01',
        'tanggal_resigned' => '2026-12-01',
        'tanggal_blacklist' => null,
    ]);

    AttendanceRecord::factory()->for($absentEmployee)->create([
        'attendance_date' => '2026-12-05',
        'status' => 'present',
    ]);

    foreach (['2026-12-07', '2026-12-08', '2026-12-09'] as $date) {
        AttendanceRecord::factory()->for($absentEmployee)->create([
            'attendance_date' => $date,
            'status' => 'absent',
        ]);
    }

    AttendanceRecord::factory()->for($threeDaysEmployee)->create([
        'attendance_date' => '2026-12-07',
        'status' => 'present',
    ]);
    AttendanceRecord::factory()->for($leaveEmployee)->create([
        'attendance_date' => '2026-12-07',
        'status' => 'present',
    ]);
    AttendanceRecord::factory()->for($leaveEmployee)->create([
        'attendance_date' => '2026-12-08',
        'status' => 'absent',
    ]);
    AttendanceRecord::factory()->for($leaveEmployee)->create([
        'attendance_date' => '2026-12-09',
        'status' => 'leave',
    ]);
    AttendanceRecord::factory()->for($holidayEmployee)->create([
        'attendance_date' => '2026-12-05',
        'status' => 'present',
    ]);
    AttendanceRecord::factory()->for($holidayEmployee)->create([
        'attendance_date' => '2026-12-07',
        'status' => 'absent',
    ]);
    AttendanceRecord::factory()->for($holidayEmployee)->create([
        'attendance_date' => '2026-12-08',
        'status' => 'absent',
    ]);
    CalendarOverride::factory()->create([
        'company_id' => $holidayCompany->id,
        'calendar_date' => '2026-12-09',
        'is_holiday_pay' => true,
    ]);

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('employeeHighlights.absent_over_three_days'));

    $this->actingAs($admin)
        ->getJson(route('admin.dashboard.data.absence-risk'))
        ->assertOk()
        ->assertJsonCount(1, 'absenceRisk')
        ->assertJsonPath('absenceRisk.0.nama', $absentEmployee->nama)
        ->assertJsonPath('absenceRisk.0.hp', '081234567890')
        ->assertJsonPath('absenceRisk.0.status', KaryawanStatus::Pkwt->value)
        ->assertJsonPath('absenceRisk.0.absent_working_days', 4)
        ->assertJsonPath('absenceRisk.0.last_attendance_date', '2026-12-05');
});

test('absence risk refresh clears only its cached snapshot before recalculating', function () {
    $senior = User::factory()->create(['role' => 6, 'email_verified_at' => now()]);

    $this->mock(DashboardAnalyticsService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('forgetAbsenceRisk')->once();
        $mock->shouldReceive('absenceRisk')->once()->andReturn(['absenceRisk' => []]);
    });

    $this->actingAs($senior)
        ->getJson(route('admin.dashboard.data.absence-risk', ['refresh' => 1]))
        ->assertOk()
        ->assertJsonPath('absenceRisk', []);
});

test('turnover data endpoint returns only the requested period', function () {
    $admin = User::factory()->create(['role' => 6, 'email_verified_at' => now()]);

    $this->actingAs($admin)
        ->getJson(route('admin.dashboard.data.turnover', [
            'turnover_period' => 'monthly',
            'month' => '2026-12',
        ]))
        ->assertOk()
        ->assertJsonStructure(['turnoverByCompany', 'turnoverPeriod'])
        ->assertJsonMissingPath('stats')
        ->assertJsonMissingPath('educationStats')
        ->assertJsonMissingPath('halfDayAttendance')
        ->assertJsonPath('turnoverPeriod.mode', 'monthly')
        ->assertJsonPath('turnoverPeriod.year', 2026)
        ->assertJsonPath('turnoverPeriod.month', 12);
});

test('senior and super admin dashboards receive shared overview while risk data stays role restricted', function () {
    $admin = User::factory()->create(['role' => 5, 'email_verified_at' => now()]);
    $senior = User::factory()->create(['role' => 6, 'email_verified_at' => now()]);
    $superAdmin = User::factory()->create(['role' => 7, 'email_verified_at' => now()]);

    $this->actingAs($senior)
        ->get(route('admin.senior-admin-dashboard.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('SeniorAdmin/Dashboard')
            ->has('stats')
            ->has('educationStats')
            ->has('employeeHighlights.birthdays')
            ->missing('turnoverByCompany')
            ->missing('halfDayAttendance'));

    $this->actingAs($superAdmin)
        ->get(route('admin.super-admin-dashboard.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('SuperAdmin/Dashboard')
            ->has('stats')
            ->has('educationStats')
            ->has('employeeHighlights.birthdays')
            ->missing('turnoverByCompany')
            ->missing('halfDayAttendance'));

    $this->actingAs($admin)
        ->getJson(route('admin.dashboard.data.absence-risk'))
        ->assertOk()
        ->assertJsonStructure(['absenceRisk']);

    $this->actingAs($senior)
        ->getJson(route('admin.dashboard.data.absence-risk'))
        ->assertOk()
        ->assertJsonStructure(['absenceRisk']);

    $this->actingAs($superAdmin)
        ->getJson(route('admin.dashboard.data.absence-risk'))
        ->assertOk()
        ->assertJsonStructure(['absenceRisk']);
});

test('employee page reports missing duplicate and invalid BRI accounts', function () {
    $admin = User::factory()->create(['role' => 5, 'email_verified_at' => now()]);
    Karyawan::factory()->create([
        'nama' => 'Missing Account',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'nama_bank' => null,
        'nomor_rekening' => null,
    ]);
    Karyawan::factory()->create([
        'nama' => 'Invalid BRI',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'nama_bank' => 'BRI',
        'nomor_rekening' => '1234567890',
    ]);
    Karyawan::withoutEvents(function (): void {
        Karyawan::factory()->create([
            'nama' => 'Duplicate One',
            'uuid' => '00000000-0000-4000-8000-000000000001',
            'status_karyawan' => KaryawanStatus::Pkwt->value,
            'nama_bank' => 'BCA',
            'nomor_rekening' => '9988776655',
            'nomor_rekening_hash' => null,
        ]);
        Karyawan::factory()->create([
            'nama' => 'Duplicate Two',
            'uuid' => '00000000-0000-4000-8000-000000000002',
            'status_karyawan' => KaryawanStatus::Pkwtt->value,
            'nama_bank' => 'BCA',
            'nomor_rekening' => '9988776655',
            'nomor_rekening_hash' => null,
        ]);
    });
    Karyawan::factory()->create([
        'nama' => 'Valid BRI',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'nama_bank' => 'BRI',
        'nomor_rekening' => '001234567890123',
    ]);

    $this->actingAs($admin)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('bankAccountAudit'));

    $this->actingAs($admin)
        ->get('/admin/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('bankAccountAudit.missing_count', 1)
            ->where('bankAccountAudit.duplicate_employee_count', 2)
            ->where('bankAccountAudit.invalid_bri_count', 1)
            ->where('bankAccountAudit.affected_employee_count', 4)
            ->has('bankAccountAudit.employees', 4));
});
