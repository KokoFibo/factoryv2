<?php

use App\Enums\PayrollMethod;
use App\Models\Karyawan;
use App\Models\SalaryAdjustmentHistory;
use App\Models\User;
use App\Support\Payroll\LegacySalaryHistoryImportService;
use App\Support\Payroll\SalaryAdjustmentHistoryService;
use Inertia\Testing\AssertableInertia as Assert;

test('monthly salary history never converts the salary to an hourly rate', function () {
    $seniorAdmin = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'nip' => 880001,
        'nama' => 'Monthly History Employee',
        'metode_penggajian' => PayrollMethod::Monthly->value,
        'tanggal_bergabung' => '2025-01-10',
        'gaji_pokok' => 3_000_000,
        'gaji_overtime' => 25_000,
    ]);
    $service = app(SalaryAdjustmentHistoryService::class);

    $service->recordInitialSalary($employee, $seniorAdmin);
    $before = $employee->only(['gaji_pokok', 'gaji_overtime', 'thr_amount', 'thr_period']);
    $employee->update(['gaji_pokok' => 3_500_000]);
    $service->recordEmployeeEdit($employee->refresh(), $before, $seniorAdmin);

    $this->actingAs($seniorAdmin)
        ->getJson(route('admin.employees.salary-adjustments.history', $employee))
        ->assertOk()
        ->assertJsonPath('employee.payroll_method', 'monthly')
        ->assertJsonPath('employee.base_salary_label', 'Gaji bulanan')
        ->assertJsonPath('histories.0.new_base_salary', 3_000_000)
        ->assertJsonPath('histories.1.old_base_salary', 3_000_000)
        ->assertJsonPath('histories.1.new_base_salary', 3_500_000)
        ->assertJsonPath('histories.1.base_salary_delta_percent', 16.67)
        ->assertJsonMissingPath('histories.1.hourly_salary_rate');
});

test('hourly salary history displays the salary as an hourly rate', function () {
    $superAdmin = User::factory()->create(['role' => 7]);
    $employee = Karyawan::factory()->create([
        'nip' => 880002,
        'nama' => 'Hourly History Employee',
        'metode_penggajian' => PayrollMethod::Hourly->value,
        'tanggal_bergabung' => '2025-02-01',
        'gaji_pokok' => 45_000,
        'gaji_overtime' => 30_000,
    ]);
    app(SalaryAdjustmentHistoryService::class)->recordInitialSalary($employee, $superAdmin);

    $this->actingAs($superAdmin)
        ->getJson(route('admin.employees.salary-adjustments.history', $employee))
        ->assertOk()
        ->assertJsonPath('employee.payroll_method', 'hourly')
        ->assertJsonPath('employee.base_salary_label', 'Gaji per jam')
        ->assertJsonPath('employee.current_base_salary', 45_000)
        ->assertJsonPath('employee.current_overtime_rate', 30_000);
});

test('salary history keeps the admin name snapshot after the user is deleted', function () {
    $actor = User::factory()->create([
        'role' => 6,
        'name' => 'Admin Perubahan Gaji',
    ]);
    $viewer = User::factory()->create(['role' => 6]);
    $employee = Karyawan::factory()->create([
        'gaji_pokok' => 3_000_000,
        'gaji_overtime' => 20_000,
    ]);
    $before = [
        'gaji_pokok' => 3_000_000,
        'gaji_overtime' => 20_000,
        'thr_amount' => null,
        'thr_period' => null,
    ];
    $employee->update(['gaji_pokok' => 3_500_000]);
    $history = app(SalaryAdjustmentHistoryService::class)->recordEmployeeEdit(
        $employee->refresh(),
        $before,
        $actor,
    );

    expect($history->created_by_name)->toBe('Admin Perubahan Gaji');

    $actor->delete();

    expect($history->refresh()->created_by)
        ->toBeNull()
        ->and($history->created_by_name)->toBe('Admin Perubahan Gaji');

    $this->actingAs($viewer)
        ->getJson(route('admin.employees.salary-adjustments.history', $employee))
        ->assertOk()
        ->assertJsonPath('histories.0.created_by', 'Admin Perubahan Gaji');
});

test('legacy payroll history import creates a chronological idempotent ledger', function () {
    $monthly = Karyawan::factory()->create([
        'nip' => 880003,
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);
    $hourly = Karyawan::factory()->create([
        'nip' => 880004,
        'metode_penggajian' => PayrollMethod::Hourly->value,
    ]);
    $developer = User::factory()->create(['role' => 8]);
    $snapshots = [
        (int) $monthly->nip => [
            legacySalarySnapshot($monthly->nip, 1, '2025-01-31', 'Perbulan', 3_000_000, 20_000),
            legacySalarySnapshot($monthly->nip, 2, '2025-02-28', 'Perbulan', 3_000_000, 20_000),
            legacySalarySnapshot($monthly->nip, 3, '2025-04-30', 'Perbulan', 3_500_000, 25_000),
        ],
        (int) $hourly->nip => [
            legacySalarySnapshot($hourly->nip, 4, '2025-01-31', 'Perjam', 45_000, 30_000),
            legacySalarySnapshot($hourly->nip, 5, '2025-02-28', 'Perjam', 50_000, 32_000),
        ],
    ];
    $employees = Karyawan::query()
        ->whereIn('id', [$monthly->id, $hourly->id])
        ->get(['id', 'nip', 'nama', 'metode_penggajian']);

    $service = app(LegacySalaryHistoryImportService::class);
    $preview = $service->previewSnapshots(
        $snapshots,
        $employees,
        'payroll_test',
        ['payrolls'],
        5,
    );

    expect($preview['history_rows'])->toBe(4)
        ->and(SalaryAdjustmentHistory::query()->count())->toBe(0);

    $firstImport = $service->importSnapshots(
        $snapshots,
        $employees,
        $developer,
        'payroll_test',
        ['payrolls'],
        5,
    );
    $secondImport = $service->importSnapshots(
        $snapshots,
        $employees,
        $developer,
        'payroll_test',
        ['payrolls'],
        5,
    );
    $monthlyHistories = SalaryAdjustmentHistory::query()
        ->where('karyawan_id', $monthly->id)
        ->orderBy('effective_on')
        ->get();

    expect($firstImport['created'])->toBe(4)
        ->and($secondImport['unchanged'])->toBe(4)
        ->and($monthlyHistories)->toHaveCount(2)
        ->and($monthlyHistories[0]->new_base_salary)->toBe(3_000_000)
        ->and($monthlyHistories[1]->new_base_salary)->toBe(3_500_000)
        ->and($monthlyHistories[1]->payroll_method)->toBe('monthly')
        ->and(SalaryAdjustmentHistory::query()
            ->where('karyawan_id', $hourly->id)
            ->orderBy('effective_on')
            ->pluck('new_base_salary')
            ->all())->toBe([45_000, 50_000]);
});

test('legacy payroll import removes payrolls_1 history in the same transaction', function () {
    $employee = Karyawan::factory()->create([
        'nip' => 880009,
        'metode_penggajian' => PayrollMethod::Monthly->value,
    ]);
    $developer = User::factory()->create(['role' => 8]);
    SalaryAdjustmentHistory::query()->create([
        'karyawan_id' => $employee->id,
        'source' => 'legacy_payroll',
        'period_month' => '2024-12',
        'payroll_method' => 'monthly',
        'effective_on' => '2024-12-31',
        'new_base_salary' => 2_500_000,
        'new_overtime_salary' => 10_000,
        'legacy_source_table' => 'payrolls_1',
        'legacy_payroll_id' => 901,
    ]);
    $snapshots = [
        (int) $employee->nip => [
            legacySalarySnapshot($employee->nip, 101, '2025-01-31', 'Perbulan', 3_000_000, 20_000),
        ],
    ];
    $employees = Karyawan::query()
        ->whereKey($employee->id)
        ->get(['id', 'nip', 'nama', 'metode_penggajian']);
    $result = app(LegacySalaryHistoryImportService::class)->importSnapshots(
        $snapshots,
        $employees,
        $developer,
        'payroll_test',
        ['payrolls'],
        1,
    );

    expect($result['removed_obsolete'])->toBe(1)
        ->and($result['created'])->toBe(1)
        ->and(SalaryAdjustmentHistory::query()
            ->where('legacy_source_table', 'payrolls_1')
            ->exists())->toBeFalse()
        ->and(SalaryAdjustmentHistory::query()
            ->where('legacy_source_table', 'payrolls')
            ->where('legacy_payroll_id', 101)
            ->exists())->toBeTrue();
});

/**
 * @return array<string, mixed>
 */
function legacySalarySnapshot(
    int $nip,
    int $id,
    string $date,
    string $method,
    int $baseSalary,
    int $overtimeSalary,
    string $sourceTable = 'payrolls',
): array {
    return [
        'id' => $id,
        'nip' => $nip,
        'date' => $date,
        'period_month' => substr($date, 0, 7),
        'metode_penggajian' => $method,
        'gaji_pokok' => $baseSalary,
        'gaji_lembur' => $overtimeSalary,
        'status_karyawan' => 'PKWT',
        'source_table' => $sourceTable,
    ];
}

test('all active employees table includes employees with and without salary changes', function () {
    $seniorAdmin = User::factory()->create(['role' => 6]);
    $changed = Karyawan::factory()->create([
        'nip' => 880005,
        'nama' => 'Changed Salary Employee',
        'status_karyawan' => 'PKWT',
        'metode_penggajian' => PayrollMethod::Monthly->value,
        'gaji_pokok' => 3_500_000,
    ]);
    $unchanged = Karyawan::factory()->create([
        'nip' => 880006,
        'nama' => 'Unchanged Salary Employee',
        'status_karyawan' => 'PKWTT',
        'metode_penggajian' => PayrollMethod::Hourly->value,
        'gaji_pokok' => 45_000,
    ]);
    Karyawan::factory()->create([
        'nip' => 880007,
        'nama' => 'Resigned Employee',
        'status_karyawan' => 'Resigned',
    ]);
    SalaryAdjustmentHistory::query()->create([
        'karyawan_id' => $changed->id,
        'source' => 'employee_created',
        'period_month' => '2025-01',
        'payroll_method' => 'monthly',
        'effective_on' => '2025-01-15',
        'new_base_salary' => 3_000_000,
        'new_overtime_salary' => 20_000,
    ]);
    SalaryAdjustmentHistory::query()->create([
        'karyawan_id' => $changed->id,
        'source' => 'employee_edit',
        'period_month' => '2025-07',
        'payroll_method' => 'monthly',
        'effective_on' => '2025-07-01',
        'old_base_salary' => 3_000_000,
        'new_base_salary' => 3_500_000,
        'base_salary_delta' => 500_000,
        'old_overtime_salary' => 20_000,
        'new_overtime_salary' => 20_000,
        'overtime_salary_delta' => 0,
    ]);

    $this->actingAs($seniorAdmin)
        ->get(route('admin.employees.salary-adjustments.index', ['tab' => 'employees']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('EmployeeSalaryAdjustmentIndex')
            ->where('employeeSummaries.total', 2)
            ->has('employeeSummaries.data', 2)
            ->where('employeeSummaries.data.0.name', 'Changed Salary Employee')
            ->where('employeeSummaries.data.0.change_status', 'changed')
            ->where('employeeSummaries.data.0.change_count', 1)
            ->where('employeeSummaries.data.0.total_increase', 500_000)
            ->where('employeeSummaries.data.1.name', 'Unchanged Salary Employee')
            ->where('employeeSummaries.data.1.change_status', 'unchanged')
            ->where('employeeSummaries.data.1.monthly_salary', null)
            ->where('employeeSummaries.data.1.hourly_salary', 45_000));
});

test('salary history excel contains employee summary and detail worksheets', function () {
    $superAdmin = User::factory()->create(['role' => 7]);
    $employee = Karyawan::factory()->create([
        'nip' => 880008,
        'nama' => 'Excel Salary Employee',
        'status_karyawan' => 'PKWT',
        'metode_penggajian' => PayrollMethod::Monthly->value,
        'gaji_pokok' => 3_500_000,
        'gaji_overtime' => 25_000,
    ]);
    SalaryAdjustmentHistory::query()->create([
        'karyawan_id' => $employee->id,
        'source' => 'legacy_payroll',
        'period_month' => '2025-01',
        'payroll_method' => 'monthly',
        'effective_on' => '2025-01-31',
        'new_base_salary' => 3_000_000,
        'new_overtime_salary' => 20_000,
        'legacy_source_table' => 'payrolls',
        'legacy_payroll_id' => 9001,
    ]);
    SalaryAdjustmentHistory::query()->create([
        'karyawan_id' => $employee->id,
        'source' => 'legacy_payroll',
        'period_month' => '2025-07',
        'payroll_method' => 'monthly',
        'effective_on' => '2025-07-31',
        'old_base_salary' => 3_000_000,
        'new_base_salary' => 3_500_000,
        'base_salary_delta' => 500_000,
        'old_overtime_salary' => 20_000,
        'new_overtime_salary' => 25_000,
        'overtime_salary_delta' => 5_000,
        'reason' => 'Perubahan gaji dari payroll lama',
        'legacy_source_table' => 'payrolls',
        'legacy_payroll_id' => 9002,
    ]);

    $response = $this->actingAs($superAdmin)
        ->get(route('admin.employees.salary-adjustments.history.export'))
        ->assertOk()
        ->assertDownload();
    $path = $response->baseResponse->getFile()->getPathname();
    $archive = new ZipArchive;

    expect($archive->open($path))->toBeTrue();
    $workbook = $archive->getFromName('xl/workbook.xml');
    $summary = $archive->getFromName('xl/worksheets/sheet1.xml');
    $detail = $archive->getFromName('xl/worksheets/sheet2.xml');
    $archive->close();

    expect($workbook)->toContain('Ringkasan Karyawan', 'Detail Perubahan')
        ->and($summary)->toContain('Excel Salary Employee', 'Gaji Bulanan', 'Ada perubahan')
        ->and($detail)->toContain('Gaji Lama', 'Perubahan gaji dari payroll lama');
});
