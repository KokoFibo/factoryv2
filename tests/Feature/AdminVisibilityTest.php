<?php

use App\Enums\KaryawanStatus;
use App\Enums\PayrollMethod;
use App\Models\AdminVisibilitySetting;
use App\Models\Karyawan;
use App\Models\User;
use App\Support\Attendance\AttendancePolicySettings;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

test('admin sees payroll details but primary and fixed salary above the limit are blank', function () {
    AdminVisibilitySetting::factory()->create(['admin_salary_limit' => 4_500_000]);
    $admin = User::factory()->create(['role' => 5]);
    Karyawan::factory()->create([
        'nip' => 900001,
        'nama' => 'Visible Salary Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 4_500_000,
        'gaji_bpjs' => 100_000,
    ]);
    Karyawan::factory()->create([
        'nip' => 900002,
        'nama' => 'Masked Salary Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 7_000_000,
        'gaji_bpjs' => 300_000,
        'gaji_overtime' => 500_000,
        'iuran_air' => 50_000,
        'iuran_locker' => 25_000,
    ]);

    $this->actingAs($admin)
        ->get('/admin/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('karyawans.data', 2)
            ->where('karyawans.data.0.nama', 'Masked Salary Employee')
            ->where('karyawans.data.0.salary_restricted', true)
            ->where('karyawans.data.0.gaji_pokok', null)
            ->where('karyawans.data.0.gaji_bpjs', 300_000)
            ->where('karyawans.data.0.gaji_overtime', 500_000)
            ->where('karyawans.data.0.iuran_air', 50_000)
            ->where('karyawans.data.0.iuran_locker', 25_000)
            ->where('karyawans.data.1.nama', 'Visible Salary Employee')
            ->where('karyawans.data.1.salary_restricted', false)
            ->where('karyawans.data.1.gaji_pokok', 4_500_000));
});

test('higher roles see salary values without masking', function (int $role) {
    AdminVisibilitySetting::factory()->create(['admin_salary_limit' => 4_500_000]);
    $user = User::factory()->create(['role' => $role]);
    Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 9_000_000,
    ]);

    $this->actingAs($user)
        ->get('/admin/employees')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('karyawans.data', 1)
            ->where('karyawans.data.0.salary_restricted', false)
            ->where('karyawans.data.0.gaji_pokok', 9_000_000));
})->with([
    'senior admin' => [6],
    'super admin' => [7],
    'developer' => [8],
]);

test('admin can open payroll for employee above the salary limit with only salary values hidden', function () {
    AdminVisibilitySetting::factory()->create(['admin_salary_limit' => 4_500_000]);
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'gaji_pokok' => 6_000_000,
        'gaji_tetap' => 750_000,
        'gaji_overtime' => 500_000,
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.employees.edit', $employee))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Employees/Form')
            ->where('salaryRestricted', true)
            ->where('employee.gaji_pokok', null)
            ->where('employee.gaji_tetap', null)
            ->where('employee.gaji_overtime', 500_000)
            ->where('employee.metode_penggajian', PayrollMethod::Monthly->value)
            ->where('options.payrollMethods.0.value', PayrollMethod::Hourly->value)
            ->where('options.payrollMethods.1.value', PayrollMethod::Monthly->value));
});

test('admin can edit employee within the salary limit', function () {
    AdminVisibilitySetting::factory()->create(['admin_salary_limit' => 4_500_000]);
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create(['gaji_pokok' => 4_500_000]);

    $this->actingAs($admin)
        ->get(route('admin.employees.edit', $employee))
        ->assertOk();
});

test('admin above the limit can update payroll except primary and fixed salary', function () {
    AdminVisibilitySetting::factory()->create(['admin_salary_limit' => 4_500_000]);
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'gaji_pokok' => 6_000_000,
        'gaji_tetap' => 750_000,
        'gaji_overtime' => 500_000,
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);
    $payload = $employee->only($employee->getFillable());
    $payload['nama'] = 'Updated Without Payroll Access';
    $payload['status_karyawan'] = $employee->status_karyawan->value;
    $payload['outsource'] = $employee->outsource->value;
    $payload['metode_penggajian'] = $employee->metode_penggajian->value;
    $payload['tanggal_lahir'] = $employee->tanggal_lahir?->toDateString();
    $payload['tanggal_bergabung'] = $employee->tanggal_bergabung?->toDateString();
    $payload['tanggal_resigned'] = $employee->tanggal_resigned?->toDateString();
    $payload['tanggal_blacklist'] = $employee->tanggal_blacklist?->toDateString();
    $payload['gaji_pokok'] = 9_000_000;
    $payload['gaji_tetap'] = 2_000_000;
    $payload['gaji_overtime'] = 2_000_000;
    $payload['metode_penggajian'] = PayrollMethod::Hourly->value;

    foreach (['potongan_jht', 'potongan_jp', 'potongan_jkk', 'potongan_jkm', 'potongan_kesehatan'] as $field) {
        $payload[$field] = (bool) ($payload[$field] ?? false);
    }

    $this->actingAs($admin)
        ->from(route('admin.employees.edit', $employee))
        ->put(route('admin.employees.update', $employee), $payload)
        ->assertRedirect(route('admin.employees.index'));

    expect($employee->refresh()->nama)->toBe('Updated Without Payroll Access')
        ->and($employee->gaji_pokok)->toBe(6_000_000)
        ->and($employee->gaji_tetap)->toBe(750_000)
        ->and($employee->gaji_overtime)->toBe(2_000_000)
        ->and($employee->metode_penggajian)->toBe(PayrollMethod::Hourly);
});

test('developer can adjust the salary masking limit', function () {
    $developer = User::factory()->create(['role' => 8]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'admin_salary_limit' => 4_500_000,
    ]);

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.admin-salary-limit.update'), [
            'admin_salary_limit' => 7_500_000,
        ])
        ->assertRedirect();

    expect((int) AdminVisibilitySetting::query()->value('admin_salary_limit'))
        ->toBe(7_500_000);
});

test('developer settings exposes the salary masking limit', function () {
    $developer = User::factory()->create(['role' => 8]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'admin_salary_limit' => 4_500_000,
    ]);

    $this->actingAs($developer)
        ->get('/admin/developer-settings')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('DeveloperSettings/Index')
            ->where('adminSalaryLimit', 4_500_000));
});

test('developer can adjust the attendance tolerance', function () {
    $developer = User::factory()->create(['role' => 8]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_tolerance_minutes' => 3,
    ]);

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.attendance-tolerance.update'), [
            'attendance_tolerance_minutes' => 5,
        ])
        ->assertRedirect();

    expect((int) AdminVisibilitySetting::query()->value('attendance_tolerance_minutes'))
        ->toBe(5);
});

test('developer settings exposes the attendance tolerance', function () {
    $developer = User::factory()->create(['role' => 8]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_tolerance_minutes' => 4,
    ]);

    $this->actingAs($developer)
        ->get('/admin/developer-settings')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('DeveloperSettings/Index')
            ->where('attendanceToleranceMinutes', 4));
});

test('attendance tolerance falls back to the configured default', function () {
    config()->set('attendance.tolerance_minutes', 7);
    Cache::forget(AttendancePolicySettings::CACHE_KEY);

    expect(app(AttendancePolicySettings::class)->toleranceMinutes())
        ->toBe(7);
});

test('attendance tolerance config uses the centralized default', function () {
    expect(config('attendance.tolerance_minutes'))
        ->toBe(AttendancePolicySettings::DEFAULT_TOLERANCE_MINUTES);
});

test('developer can choose two or four required punches for hourly OS employees', function () {
    $developer = User::factory()->create(['role' => 8]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_required_punch_count' => 4,
    ]);

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.attendance-required-punch-count.update'), [
            'attendance_required_punch_count' => 2,
        ])
        ->assertRedirect();

    expect((int) AdminVisibilitySetting::query()->value('attendance_required_punch_count'))
        ->toBe(2);

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.attendance-required-punch-count.update'), [
            'attendance_required_punch_count' => 3,
        ])
        ->assertSessionHasErrors('attendance_required_punch_count');
});

test('developer settings exposes the required punch count', function () {
    $developer = User::factory()->create(['role' => 8]);
    AdminVisibilitySetting::factory()->create([
        'id' => 1,
        'attendance_required_punch_count' => 2,
    ]);

    $this->actingAs($developer)
        ->get('/admin/developer-settings')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('DeveloperSettings/Index')
            ->where('attendanceRequiredPunchCount', 2));
});

test('admin roles can export employees', function (int $role, int $status) {
    $user = User::factory()->create(['role' => $role]);
    Karyawan::factory()->create(['nama' => 'Export Employee']);

    $response = $this->actingAs($user)->get(route('admin.employees.export'));

    $response->assertStatus($status);
})->with([
    'admin' => [5, 200],
    'senior admin' => [6, 200],
    'developer' => [8, 200],
]);

test('admin employee export masks salary above the configured limit', function () {
    AdminVisibilitySetting::factory()->create(['admin_salary_limit' => 4_500_000]);
    $admin = User::factory()->create(['role' => 5]);
    Karyawan::factory()->create([
        'nama' => 'Masked Export Salary',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 7_000_000,
    ]);
    $response = $this->actingAs($admin)->get(route('admin.employees.export', [
        'search' => 'Masked Export Salary',
    ]));
    $response->assertOk()->assertDownload();
    $archive = new ZipArchive;
    $archive->open($response->baseResponse->getFile()->getPathname());
    $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
    $archive->close();

    expect($sheet)->toContain('Disembunyikan')
        ->not->toContain('7000000');
});
