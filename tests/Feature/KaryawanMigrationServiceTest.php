<?php

use App\Enums\PayrollMethod;
use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\PayrollAdjustment;
use App\Models\PayrollAdjustmentApplication;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\PayrollVariable;
use App\Support\Payroll\KaryawanMigrationService;

test('legacy employee id is mapped to nip during copy preview', function () {
    $service = new KaryawanMigrationService;

    $mappings = collect($service->buildFieldMappings(
        [['column_name' => 'id_karyawan', 'column_type' => 'int unsigned']],
        [['column_name' => 'nip', 'column_type' => 'bigint unsigned']],
    ));

    expect($mappings->firstWhere('source_field', 'id_karyawan'))
        ->toMatchArray([
            'target_field' => 'nip',
            'status' => 'renamed',
        ]);
});

test('iuran air is mapped to a recurring payroll adjustment during copy preview', function () {
    $service = new KaryawanMigrationService;

    $mappings = collect($service->buildFieldMappings(
        [['column_name' => 'iuran_air', 'column_type' => 'bigint unsigned']],
        [['column_name' => 'nip', 'column_type' => 'bigint unsigned']],
    ));
    $mapping = $mappings->firstWhere('source_field', 'iuran_air');

    expect($mapping)
        ->toMatchArray([
            'target_field' => 'payroll_adjustments (Iuran Air)',
            'target_type' => 'payroll_adjustment',
            'status' => 'transformed',
        ])
        ->and($mapping['note'])->toContain('potongan recurring tanpa batas waktu');
});

test('other legacy employee payroll fields are skipped during copy preview', function (
    string $sourceField,
    string $expectedNote,
) {
    $service = new KaryawanMigrationService;

    $mappings = collect($service->buildFieldMappings(
        [['column_name' => $sourceField, 'column_type' => 'bigint unsigned']],
        [['column_name' => 'nip', 'column_type' => 'bigint unsigned']],
    ));
    $mapping = $mappings->firstWhere('source_field', $sourceField);

    expect($mapping)
        ->toMatchArray([
            'target_field' => null,
            'status' => 'skipped',
        ])
        ->and($mapping['note'])->toContain($expectedNote);
})->with([
    'iuran locker' => ['iuran_locker', 'tidak dipindahkan'],
    'denda' => ['denda', 'tidak dipindahkan'],
    'bonus karyawan' => ['bonus', 'bonus Penyesuaian Gaji tetap terpisah'],
]);

test('legacy employee payroll fields are not copied into the employees table', function () {
    $service = new KaryawanMigrationService;

    $row = $service->mapSourceRow([
        'id_karyawan' => '42',
        'nama' => 'Budi Santoso',
        'status_karyawan' => 'PKWT',
        'iuran_air' => 10_000,
        'iuran_locker' => 5_000,
        'denda' => 20_000,
        'bonus' => 100_000,
    ], []);

    expect($row)
        ->not->toHaveKeys(['iuran_air', 'iuran_locker', 'denda', 'bonus']);
});

test('only iuran air becomes a recurring payroll adjustment row during copy', function () {
    $service = new KaryawanMigrationService;

    $rows = collect($service->legacyAdjustmentRows(
        [
            'status_karyawan' => 'PKWT',
            'iuran_air' => '10000',
            'iuran_locker' => '5000',
            'denda' => '20000',
            'bonus' => '300000',
        ],
        77,
        ['iuran_air' => 1],
        '2026-12-16',
    ))->keyBy('source_field');

    expect($rows)->toHaveCount(1)
        ->and($rows['iuran_air'])->toMatchArray([
            'karyawan_id' => 77,
            'payroll_variable_id' => 1,
            'type' => 'deduction',
            'name' => 'Iuran Air',
            'amount' => 10_000,
            'schedule_type' => 'recurring',
            'start_date' => '2026-12-16',
            'end_date' => null,
            'is_active' => true,
            'source_type' => 'legacy_employee_copy',
            'source_id' => 77,
            'source_field' => 'iuran_air',
        ]);
});

test('copy iuran air migration skips inactive employees and zero values', function () {
    $service = new KaryawanMigrationService;
    $variableIds = ['iuran_air' => 1];

    expect($service->legacyAdjustmentRows([
        'status_karyawan' => 'Resigned',
        'iuran_air' => 10_000,
    ], 77, $variableIds, '2026-12-16'))->toBe([])
        ->and($service->legacyAdjustmentRows(
            [
                'status_karyawan' => 'PKWT',
                'iuran_air' => 0,
                'iuran_locker' => null,
                'denda' => '',
                'bonus' => '0',
            ],
            77,
            $variableIds,
            '2026-12-16',
        ))->toBe([]);
});

test('legacy employee fields are mapped to renamed employee columns', function (
    string $legacyField,
    string $targetField,
    string $value,
) {
    $service = new KaryawanMigrationService;

    $mappings = collect($service->buildFieldMappings(
        [['column_name' => $legacyField, 'column_type' => 'varchar(255)']],
        [['column_name' => $targetField, 'column_type' => 'varchar(255)']],
    ));

    expect($mappings->firstWhere('source_field', $legacyField))
        ->toMatchArray([
            'target_field' => $targetField,
            'status' => 'renamed',
        ])
        ->and($service->mapSourceRow([$legacyField => $value], [])[$targetField])
        ->toBe($value);
})->with([
    'alamat tinggal' => ['alamat_tinggal', 'alamat_tinggal_sekarang', 'Jl. Baru'],
    'nama kontak darurat 1' => ['kontak_darurat', 'nama_contact_darurat', 'Ibu'],
    'nama kontak darurat 2' => ['kontak_darurat2', 'nama_contact_darurat_2', 'Saudara'],
    'contact darurat 1' => ['hp1', 'contact_darurat_1', '081111111111'],
    'contact darurat 2' => ['hp2', 'contact_darurat_2', '082222222222'],
    'hubungan 1' => ['hubungan1', 'hubungan_1', 'Orang tua'],
    'hubungan 2' => ['hubungan2', 'hubungan_2', 'Saudara'],
]);

test('source row maps legacy employee id to nip without a uuid id', function () {
    $service = new KaryawanMigrationService;

    $row = $service->mapSourceRow([
        'id' => 'legacy-uuid-value',
        'id_karyawan' => '42',
        'nama' => 'Budi Santoso',
        'status_karyawan' => 'PKWT',
        'outsource' => 1,
    ], []);

    expect($row)
        ->not->toHaveKey('id')
        ->toHaveKey('nip', 42)
        ->and($row['nama'])->toBe('Budi Santoso');
});

test('source row normalizes legacy payroll method values', function (string $legacyValue, PayrollMethod $method) {
    $service = new KaryawanMigrationService;

    $row = $service->mapSourceRow([
        'metode_penggajian' => $legacyValue,
    ], []);

    expect($row['metode_penggajian'])->toBe($method->value);
})->with([
    'legacy hourly compact' => ['Perjam', PayrollMethod::Hourly],
    'legacy hourly spaced' => ['Per Jam', PayrollMethod::Hourly],
    'legacy monthly compact' => ['Perbulan', PayrollMethod::Monthly],
    'legacy monthly label' => ['Bulanan', PayrollMethod::Monthly],
]);

test('employee email matching an application user is still mapped for copy', function () {
    $service = new KaryawanMigrationService;

    $row = $service->mapSourceRow([
        'id_karyawan' => 42,
        'email' => 'kokonacci@gmail.com',
    ], []);

    expect($row['nip'])->toBe(42)
        ->and($row['email'])->toBe('kokonacci@gmail.com');
});

test('legacy adjustment sync preserves manual bonus, deductions, and payroll history', function () {
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $waterVariable = PayrollVariable::factory()->create([
        'type' => 'deduction',
        'name' => 'Iuran Air',
    ]);
    $manualVariable = PayrollVariable::factory()->create([
        'type' => 'bonus',
        'name' => 'Bonus Manual',
    ]);
    $manualDeductionVariable = PayrollVariable::factory()->create([
        'type' => 'deduction',
        'name' => 'Potongan Manual',
    ]);
    $manualAdjustment = PayrollAdjustment::factory()->create([
        'karyawan_id' => $employee->id,
        'payroll_variable_id' => $manualVariable->id,
        'type' => 'bonus',
        'name' => 'Bonus Manual',
        'amount' => 125_000,
        'schedule_type' => 'one_time',
        'start_date' => '2026-11-01',
        'is_active' => true,
        'source_type' => null,
        'source_id' => null,
        'source_field' => null,
    ]);
    $manualDeduction = PayrollAdjustment::factory()->create([
        'karyawan_id' => $employee->id,
        'payroll_variable_id' => $manualDeductionVariable->id,
        'type' => 'deduction',
        'name' => 'Potongan Manual',
        'amount' => 45_000,
        'schedule_type' => 'one_time',
        'start_date' => '2026-11-01',
        'is_active' => true,
        'source_type' => null,
        'source_id' => null,
        'source_field' => null,
    ]);
    $autoAdjustment = PayrollAdjustment::factory()->create([
        'karyawan_id' => $employee->id,
        'payroll_variable_id' => $waterVariable->id,
        'type' => 'deduction',
        'name' => 'Iuran Air',
        'amount' => 50_000,
        'schedule_type' => 'recurring',
        'start_date' => '2026-01-01',
        'is_active' => true,
        'source_type' => 'legacy_employee_copy',
        'source_id' => $employee->id,
        'source_field' => 'iuran_air',
    ]);
    $period = PayrollPeriod::factory()->create(['period_month' => '2026-11']);
    $manualApplication = PayrollAdjustmentApplication::query()->create([
        'payroll_adjustment_id' => $manualAdjustment->id,
        'payroll_period_id' => $period->id,
        'karyawan_id' => $employee->id,
        'period_month' => '2026-11',
        'type' => 'bonus',
        'name' => 'Bonus Manual',
        'amount' => 125_000,
        'applied_at' => now(),
    ]);
    $manualDeductionApplication = PayrollAdjustmentApplication::query()->create([
        'payroll_adjustment_id' => $manualDeduction->id,
        'payroll_period_id' => $period->id,
        'karyawan_id' => $employee->id,
        'period_month' => '2026-11',
        'type' => 'deduction',
        'name' => 'Potongan Manual',
        'amount' => 45_000,
        'applied_at' => now(),
    ]);
    $autoApplication = PayrollAdjustmentApplication::query()->create([
        'payroll_adjustment_id' => $autoAdjustment->id,
        'payroll_period_id' => $period->id,
        'karyawan_id' => $employee->id,
        'period_month' => '2026-11',
        'type' => 'deduction',
        'name' => 'Iuran Air',
        'amount' => 50_000,
        'applied_at' => now(),
    ]);
    $payrollItem = PayrollItem::factory()->for($employee)->create([
        'payroll_period_id' => $period->id,
        'bonus' => 125_000,
    ]);
    $service = new KaryawanMigrationService;

    $updated = $service->synchronizeLegacyAdjustments(
        sourceRowsByNip: [
            $employee->nip => [
                'status_karyawan' => KaryawanStatus::Pkwt->value,
                'iuran_air' => '75000',
            ],
        ],
        targetIdsByNip: [$employee->nip => $employee->id],
        variableIds: ['iuran_air' => $waterVariable->id],
        effectiveDate: '2026-12-20',
    );
    $deactivated = $service->synchronizeLegacyAdjustments(
        sourceRowsByNip: [
            $employee->nip => [
                'status_karyawan' => KaryawanStatus::Pkwt->value,
                'iuran_air' => '0',
            ],
        ],
        targetIdsByNip: [$employee->nip => $employee->id],
        variableIds: ['iuran_air' => $waterVariable->id],
        effectiveDate: '2026-12-21',
    );
    $reactivated = $service->synchronizeLegacyAdjustments(
        sourceRowsByNip: [
            $employee->nip => [
                'status_karyawan' => KaryawanStatus::Pkwt->value,
                'iuran_air' => '80000',
            ],
        ],
        targetIdsByNip: [$employee->nip => $employee->id],
        variableIds: ['iuran_air' => $waterVariable->id],
        effectiveDate: '2026-12-22',
    );

    expect($updated)->toBe(['created' => 0, 'updated' => 1, 'deactivated' => 0])
        ->and($deactivated)->toBe(['created' => 0, 'updated' => 0, 'deactivated' => 1])
        ->and($reactivated)->toBe(['created' => 0, 'updated' => 1, 'deactivated' => 0])
        ->and($manualAdjustment->refresh())->toMatchArray([
            'amount' => 125_000,
            'is_active' => true,
        ])
        ->and($manualDeduction->refresh())->toMatchArray([
            'amount' => 45_000,
            'is_active' => true,
        ])
        ->and($autoAdjustment->refresh())->toMatchArray([
            'id' => $autoAdjustment->id,
            'amount' => 80_000,
            'is_active' => true,
            'start_date' => '2026-12-22',
        ])
        ->and($manualApplication->fresh())->not->toBeNull()
        ->and($manualDeductionApplication->fresh())->not->toBeNull()
        ->and($autoApplication->fresh())->not->toBeNull()
        ->and($payrollItem->fresh())->not->toBeNull()
        ->and(PayrollAdjustment::query()->where('karyawan_id', $employee->id)->count())->toBe(3);
});
