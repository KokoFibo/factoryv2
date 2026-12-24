<?php

use App\Enums\KaryawanStatus;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Models\Setting;
use App\Support\Payroll\EmployeeMigrationDestinationRegistry;
use App\Support\Payroll\EmployeeMigrationService;
use App\Support\Payroll\EmployeeMigrationObjectCopier;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

function configureSameDatabaseTarget(): void
{
    config()->set('employee_migrations.enabled', true);
    config()->set(
        'employee_migrations.destinations.officev2.connection',
        config('database.connections.mysql'),
    );
    config()->set('services.presensi_internal.base_url', 'https://presensi.test/api/v1');
    config()->set('services.presensi_migration.token', 'migration-token');
}

test('next nip uses the locked sequence and does not reuse the highest existing nip', function () {
    Karyawan::factory()->create(['nip' => 700]);

    expect(karyawan_next_nip())->toBe(701)
        ->and(karyawan_next_nip())->toBe(702);
});

test('archived migrated employees are hidden from normal tenant queries', function () {
    $employee = Karyawan::factory()->create();
    $employee->forceFill([
        'archived_at' => now(),
        'archive_reason' => 'migrated_out',
    ])->save();

    expect(Karyawan::query()->find($employee->id))->toBeNull()
        ->and(Karyawan::withoutGlobalScopes()->find($employee->id)?->id)->toBe($employee->id);
});

test('preflight blocks an employee who is still a leave approver', function () {
    configureSameDatabaseTarget();
    Http::fake([
        '*/internal/employee-migrations/preflight' => Http::response([
            'eligible' => true,
            'blockers' => [],
        ]),
    ]);
    $company = Company::query()->create(['name' => 'PT Test']);
    $approver = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 801,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    Karyawan::factory()->create([
        'company_id' => $company->id,
        'leave_supervisor_nip' => 801,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);

    $result = app(EmployeeMigrationService::class)->preflight($approver, 'officev2');

    expect($result['eligible'])->toBeFalse()
        ->and($result['blockers'])->toContain('Karyawan masih menjadi supervisor/manager untuk 1 karyawan sumber.');
});

test('preflight blocks pending leave owned by the migrating employee', function () {
    configureSameDatabaseTarget();
    Http::fake([
        '*/internal/employee-migrations/preflight' => Http::response([
            'eligible' => true,
            'blockers' => [],
        ]),
    ]);
    $company = Company::query()->create(['name' => 'PT Test']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    LeaveRequest::query()->create([
        'karyawan_id' => $employee->id,
        'status' => 'pending_supervisor',
        'type' => 'leave',
        'starts_on' => now()->toDateString(),
        'ends_on' => now()->addDay()->toDateString(),
        'total_days' => 1,
        'reason' => 'Keperluan keluarga',
    ]);

    $result = app(EmployeeMigrationService::class)->preflight($employee, 'officev2');

    expect($result['eligible'])->toBeFalse()
        ->and($result['blockers'])->toContain('Karyawan masih memiliki 1 pengajuan cuti pending.');
});

test('roles below five cannot use employee migration', function () {
    $employee = Karyawan::factory()->create();
    $admin = User::factory()->create(['role' => 4]);

    $this->actingAs($admin)
        ->postJson(route('admin.employees.migration.preflight', ['karyawan' => $employee->uuid]), [
            'target_tenant' => 'officev2',
        ])
        ->assertForbidden();
});

test('roles five through eight are allowed but the runtime setting must be enabled', function () {
    foreach ([5, 6, 7, 8] as $role) {
        $user = User::factory()->make(['role' => $role]);

        expect(\Illuminate\Support\Facades\Gate::forUser($user)->allows('use-employee-migration'))->toBeTrue();
    }

    expect(\Illuminate\Support\Facades\Gate::forUser(User::factory()->make(['role' => 4]))->allows('use-employee-migration'))->toBeFalse();

    config()->set('employee_migrations.enabled', false);
    Setting::putMany('general', ['employee_migration_enabled' => true]);

    expect(app(EmployeeMigrationDestinationRegistry::class)->enabled())->toBeTrue();

    Setting::putMany('general', ['employee_migration_enabled' => false]);

    expect(app(EmployeeMigrationDestinationRegistry::class)->enabled())->toBeFalse();
});

test('developer can enable and disable migration from application settings', function () {
    $developer = User::factory()->create(['role' => 8]);

    foreach ([true, false] as $enabled) {
        $this->actingAs($developer)
            ->put(route('admin.developer-settings.application-settings.update'), [
                'company_name' => 'PT Test',
                'jp_salary_cap' => 10_000_000,
                'jkk_company_rate' => 1,
                'employee_migration_enabled' => $enabled,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect(app(EmployeeMigrationDestinationRegistry::class)->enabled())->toBe($enabled);
    }
});

test('migration endpoint is hidden by server when the runtime setting is disabled', function () {
    config()->set('employee_migrations.enabled', false);
    Setting::putMany('general', ['employee_migration_enabled' => false]);
    $employee = Karyawan::factory()->create();
    $roleSeven = User::factory()->create(['role' => 7]);

    $this->actingAs($roleSeven)
        ->postJson(route('admin.employees.migration.preflight', ['karyawan' => $employee->uuid]), [
            'target_tenant' => 'officev2',
        ])
        ->assertNotFound();
});

test('document copy keeps source objects and cleanup only removes newly created target objects', function () {
    $sourceRoot = sys_get_temp_dir().'/migration-doc-source-'.uniqid();
    $legacyRoot = sys_get_temp_dir().'/migration-doc-legacy-'.uniqid();
    $targetRoot = sys_get_temp_dir().'/migration-doc-target-'.uniqid();
    Config::set('payroll.tenant_code', 'factoryv2');
    Config::set('filesystems.disks.tenant_s3', ['driver' => 'local', 'root' => $sourceRoot, 'throw' => true]);
    Config::set('filesystems.disks.payroll_s3', ['driver' => 'local', 'root' => $legacyRoot, 'throw' => true]);
    Storage::forgetDisk('tenant_s3');
    Storage::forgetDisk('payroll_s3');
    $sourceDisk = Storage::disk('tenant_s3');
    $legacyDisk = Storage::disk('payroll_s3');
    $targetDisk = Storage::build(['driver' => 'local', 'root' => $targetRoot, 'throw' => true]);
    $sourceDisk->put('employees/factoryv2/EMP1/surat.pdf', 'surat');
    $legacyDisk->put('Applicants/EMP1/foto.jpg', 'foto');
    $employee = Karyawan::factory()->create(['id_file_karyawan' => 'EMP1']);

    try {
        $result = app(EmployeeMigrationObjectCopier::class)->copy($employee, 'officev2', $targetDisk);

        expect($result['manifest'])->toHaveCount(2)
            ->and($targetDisk->get('employees/officev2/EMP1/surat.pdf'))->toBe('surat')
            ->and($targetDisk->get('employees/officev2/EMP1/foto.jpg'))->toBe('foto')
            ->and($sourceDisk->get('employees/factoryv2/EMP1/surat.pdf'))->toBe('surat')
            ->and($legacyDisk->get('Applicants/EMP1/foto.jpg'))->toBe('foto');

        app(EmployeeMigrationObjectCopier::class)->cleanupCreatedFiles($result['manifest'], $targetDisk);

        expect($targetDisk->exists('employees/officev2/EMP1/surat.pdf'))->toBeFalse()
            ->and($targetDisk->exists('employees/officev2/EMP1/foto.jpg'))->toBeFalse()
            ->and($sourceDisk->exists('employees/factoryv2/EMP1/surat.pdf'))->toBeTrue()
            ->and($legacyDisk->exists('Applicants/EMP1/foto.jpg'))->toBeTrue();
    } finally {
        File::deleteDirectory($sourceRoot);
        File::deleteDirectory($legacyRoot);
        File::deleteDirectory($targetRoot);
    }
});
