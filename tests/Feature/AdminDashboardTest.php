<?php

use App\Enums\KaryawanStatus;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('renders the payroll dashboard with live summary data', function () {
    $user = User::factory()->create(['role' => 5, 'email_verified_at' => now()]);

    $this->actingAs($user)
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard')
            ->has('stats')
            ->has('today')
            ->where('auth.can.superAdmin', false)
            ->where('turnoverPeriod.mode', 'yearly'));
});

test('redirects guests from the payroll workspace to login', function () {
    $this->get('/admin')->assertRedirect(route('login'));
});

test('dashboard renders education turnover and half-day statistics for the selected month', function () {
    $admin = User::factory()->create(['role' => 5, 'email_verified_at' => now()]);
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
            ->where('turnoverPeriod.mode', 'monthly')
            ->where('turnoverPeriod.year', 2026)
            ->where('turnoverPeriod.month', 12)
            ->where('educationStats.total', 4)
            ->where('educationStats.items.0.level', 'SMA/SMK')
            ->where('educationStats.items.1.level', 'D3')
            ->where('educationStats.items.2.level', 'S1')
            ->where('educationStats.items.2.total', 1)
            ->where('turnoverByCompany.items.0.company_name', 'Company A')
            ->where('turnoverByCompany.items.0.opening', 3)
            ->where('turnoverByCompany.items.0.joined', 1)
            ->where('turnoverByCompany.items.0.left', 1)
            ->where('turnoverByCompany.items.0.closing', 3)
            ->where('turnoverByCompany.items.1.company_name', 'Company B')
            ->where('turnoverByCompany.items.1.left', 1)
            ->where('halfDayAttendance.record_count', 1)
            ->where('halfDayAttendance.employee_count', 1)
            ->where('halfDayAttendance.records.0.half_day_threshold_hours', 7)
            ->where('stats.halfDayEmployees', 1));
});

test('dashboard renders yearly turnover by company', function () {
    $admin = User::factory()->create(['role' => 5, 'email_verified_at' => now()]);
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
        ->get('/admin?year=2026')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('turnoverPeriod.mode', 'yearly')
            ->where('turnoverPeriod.year', 2026)
            ->where('turnoverPeriod.month', null)
            ->where('turnoverPeriod.label', 'Tahun 2026')
            ->where('turnoverByCompany.items.0.company_name', 'Company Tahunan')
            ->where('turnoverByCompany.items.0.opening', 4)
            ->where('turnoverByCompany.items.0.joined', 1)
            ->where('turnoverByCompany.items.0.left', 2)
            ->where('turnoverByCompany.items.0.closing', 3)
            ->where('turnoverByCompany.items.0.turnover_rate', 57.1)
            ->where('turnoverByCompany.totals.left', 2));
});

test('turnover month refresh only reloads turnover props', function () {
    $admin = User::factory()->create(['role' => 5, 'email_verified_at' => now()]);

    $response = $this->actingAs($admin)
        ->get('/admin?turnover_period=monthly&month=2026-12')
        ->assertOk();

    $response->assertInertia(fn (Assert $page) => $page
        ->component('Dashboard')
        ->reloadOnly(['turnoverByCompany', 'turnoverPeriod'], fn (Assert $reload) => $reload
            ->has('turnoverByCompany')
            ->where('turnoverPeriod.mode', 'monthly')
            ->where('turnoverPeriod.year', 2026)
            ->where('turnoverPeriod.month', 12)
            ->missing('stats')
            ->missing('educationStats')
            ->missing('halfDayAttendance')));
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
