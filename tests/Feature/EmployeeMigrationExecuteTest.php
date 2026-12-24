<?php

use App\Enums\KaryawanStatus;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\LeaveRequest;
use App\Models\PayrollAdjustment;
use App\Models\PayrollPeriod;
use App\Models\PayrollVariable;
use App\Models\User;
use App\Support\Payroll\EmployeeMigrationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

test('full migration copies relations, archives source, and can rollback before target changes', function () {
    $base = config('database.connections.mysql');
    $targetDatabase = 'payroll_test_target';
    $pdo = new PDO(
        "mysql:host={$base['host']};port={$base['port']}",
        $base['username'],
        $base['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $pdo->exec("DROP DATABASE IF EXISTS `{$targetDatabase}`");
    $pdo->exec("CREATE DATABASE `{$targetDatabase}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = null;

    $connectionName = 'employee_migration_officev2';
    Config::set('employee_migrations.enabled', true);
    Config::set('employee_migrations.archive_days', 7);
    Config::set("database.connections.{$connectionName}", [
        ...$base,
        'database' => $targetDatabase,
    ]);
    Config::set('employee_migrations.destinations.officev2.connection', [
        ...$base,
        'database' => $targetDatabase,
    ]);
    Config::set('employee_migrations.destinations.officev2.storage', [
        'driver' => 'local',
        'root' => sys_get_temp_dir().'/employee-migration-target-'.uniqid(),
        'throw' => true,
    ]);
    Config::set('filesystems.disks.tenant_s3', [
        'driver' => 'local',
        'root' => sys_get_temp_dir().'/employee-migration-source-'.uniqid(),
        'throw' => true,
    ]);
    Config::set('filesystems.disks.payroll_s3', [
        'driver' => 'local',
        'root' => sys_get_temp_dir().'/employee-migration-legacy-'.uniqid(),
        'throw' => true,
    ]);
    Config::set('services.presensi_internal.base_url', 'https://presensi.test/api/v1');
    Config::set('services.presensi_migration.token', 'migration-token');
    DB::purge($connectionName);
    Artisan::call('migrate', [
        '--database' => $connectionName,
        '--force' => true,
    ]);

    $target = DB::connection($connectionName);
    $targetCompanyId = $target->table('companies')->insertGetId([
        'code' => 'officev2',
        'name' => 'PT Tujuan',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $targetPeriod = $target->table('payroll_periods')->insertGetId([
        'name' => '2026-12',
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-31',
        'pay_date' => '2026-12-25',
        'status' => 'closed',
        'period_month' => '2026-12',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $sourceCompany = Company::query()->create(['name' => 'PT Tujuan', 'code' => 'factoryv2']);
    $employee = Karyawan::factory()->create([
        'company_id' => $sourceCompany->id,
        'nip' => 901,
        'email' => 'migration-full@example.com',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'leave_supervisor_nip' => null,
        'leave_manager_nip' => null,
    ]);
    $variable = PayrollVariable::factory()->create(['type' => 'bonus', 'name' => 'Bonus Migrasi']);
    $adjustment = PayrollAdjustment::factory()->create([
        'karyawan_id' => $employee->id,
        'payroll_variable_id' => $variable->id,
        'type' => 'bonus',
        'name' => 'Bonus Migrasi',
        'amount' => 125000,
        'schedule_type' => 'one_time',
        'start_date' => '2026-12-01',
    ]);
    $period = PayrollPeriod::factory()->create(['name' => '2026-12', 'period_month' => '2026-12']);
    DB::table('payroll_adjustment_applications')->insert([
        'payroll_adjustment_id' => $adjustment->id,
        'payroll_period_id' => $period->id,
        'karyawan_id' => $employee->id,
        'period_month' => '2026-12',
        'type' => 'bonus',
        'name' => 'Bonus Migrasi',
        'amount' => 125000,
        'applied_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    LeaveRequest::query()->create([
        'karyawan_id' => $employee->id,
        'status' => 'approved',
        'type' => 'leave',
        'starts_on' => '2026-12-10',
        'ends_on' => '2026-12-10',
        'total_days' => 1,
        'reason' => 'Keperluan keluarga',
        'requested_by_nip' => $employee->nip,
    ]);
    AttendanceRecord::factory()->create([
        'karyawan_id' => $employee->id,
        'attendance_date' => '2026-12-09',
    ]);

    $presensiHash = str_repeat('a', 64);
    Http::fake([
        '*/internal/employee-migrations/preflight' => Http::response([
            'eligible' => true,
            'blockers' => [],
            'user_id' => 77,
        ]),
        '*/internal/employee-migrations/prepare' => Http::response([
            'status' => 'prepared',
            'user_id' => 77,
        ]),
        '*/internal/employee-migrations/commit' => Http::response([
            'status' => 'committed',
            'user_id' => 77,
            'committed_hash' => $presensiHash,
        ]),
        '*/internal/employee-migrations/rollback' => Http::response([
            'status' => 'rolled_back',
            'user_id' => 77,
        ]),
    ]);
    $actor = User::factory()->create(['role' => 8]);
    $service = app(EmployeeMigrationService::class);

    try {
        $operation = $service->start($employee, 'officev2', [], $actor);
        $operation = $service->run($operation);

        expect($operation->status)->toBe('completed', (string) $operation->error_message)
            ->and($operation->target_nip)->not->toBe($employee->nip)
            ->and(Karyawan::query()->find($employee->id))->toBeNull();

        $targetEmployee = $target->table('karyawans')->where('id', $operation->target_karyawan_id)->first();

        expect($targetEmployee->company_id)->toBe($targetCompanyId)
            ->and((int) $targetEmployee->nip)->toBe($operation->target_nip)
            ->and($target->table('payroll_adjustments')->where('karyawan_id', $operation->target_karyawan_id)->count())->toBe(1)
            ->and($target->table('payroll_adjustment_applications')->where('karyawan_id', $operation->target_karyawan_id)->count())->toBe(1)
            ->and($target->table('leave_requests')->where('karyawan_id', $operation->target_karyawan_id)->count())->toBe(1)
            ->and($target->table('attendance_records')->where('karyawan_id', $operation->target_karyawan_id)->count())->toBe(1)
            ->and($target->table('employee_migration_receipts')->where('operation_id', $operation->operation_id)->count())->toBe(1);

        $operation = $service->rollback($operation);

        expect($operation->status)->toBe('rolled_back')
            ->and(Karyawan::query()->find($employee->id)?->archived_at)->toBeNull()
            ->and($target->table('karyawans')->where('id', $operation->target_karyawan_id)->value('archived_at'))->not->toBeNull();
    } finally {
        $pdo = new PDO(
            "mysql:host={$base['host']};port={$base['port']}",
            $base['username'],
            $base['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec("DROP DATABASE IF EXISTS `{$targetDatabase}`");
        $pdo = null;
        Storage::forgetDisk('tenant_s3');
        Storage::forgetDisk('payroll_s3');
    }
});
