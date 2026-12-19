<?php

use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\PayrollAdjustment;
use App\Models\SalaryAdjustmentBatch;
use App\Models\SalaryAdjustmentHistory;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;

function salaryAdjustmentWorkbook(array $rows): UploadedFile
{
    $headers = [
        'NIP', 'Nama', 'Departemen', 'Posisi Jabatan', 'Job Grade', 'Waktu Gabung',
        'Bulan Penyesuaian Sebelumnya', 'Alasan', 'Gaji Sebelum', 'Jumlah Penyesuaian',
        'Gaji Sesudah', 'Lemburan Awal', 'Perubahan Lemburan', 'Bonus',
    ];
    $allRows = [5 => $headers];

    foreach ($rows as $index => $row) {
        $allRows[6 + $index] = $row;
    }

    $sheetRows = '';

    foreach ($allRows as $rowNumber => $row) {
        $sheetRows .= '<row r="'.$rowNumber.'">';

        foreach (array_values($row) as $columnIndex => $value) {
            $reference = chr(65 + $columnIndex).$rowNumber;

            if ($value === null || $value === '') {
                continue;
            }

            if (is_int($value) || is_float($value)) {
                $sheetRows .= '<c r="'.$reference.'"><v>'.$value.'</v></c>';
            } else {
                $sheetRows .= '<c r="'.$reference.'" t="inlineStr"><is><t>'
                    .htmlspecialchars((string) $value, ENT_XML1)
                    .'</t></is></c>';
            }
        }

        $sheetRows .= '</row>';
    }

    $worksheet = '<?xml version="1.0" encoding="UTF-8"?>'
        .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<sheetData>'.$sheetRows.'</sheetData></worksheet>';
    $path = sys_get_temp_dir().'/salary-adjustment-'.uniqid().'.xlsx';
    $archive = new ZipArchive;
    $archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $archive->addFromString('xl/worksheets/sheet1.xml', $worksheet);
    $archive->close();

    return new UploadedFile(
        $path,
        'salary-adjustment.xlsx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        null,
        true,
    );
}

function salaryAdjustmentEmployee(array $overrides = []): Karyawan
{
    return Karyawan::factory()->create([
        'nip' => 970001,
        'nama' => 'Mass Salary Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        'gaji_overtime' => 500_000,
        ...$overrides,
    ]);
}

test('salary adjustment upload can update only bonus', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = salaryAdjustmentEmployee();

    $this->actingAs($admin)
        ->post(route('admin.employees.salary-adjustments.store'), [
            'period_month' => '2026-11',
            'file' => salaryAdjustmentWorkbook([
                [970001, 'Mass Salary Employee', 'Payroll', 'Staff', 'M5', '01-01-2025', '', 'Bonus akhir tahun', '', '', '', '', '', 750000],
            ]),
        ])
        ->assertRedirect(route('admin.employees.salary-adjustments.index'))
        ->assertSessionHasNoErrors();

    $employee->refresh();
    $history = SalaryAdjustmentHistory::query()->firstOrFail();
    $adjustment = PayrollAdjustment::query()->firstOrFail();

    expect($employee->gaji_pokok)->toBe(5_000_000)
        ->and($employee->gaji_overtime)->toBe(500_000)
        ->and($history)
        ->source->toBe('bulk_import')
        ->created_by_name->toBe($admin->name)
        ->bonus_amount->toBe(750_000)
        ->new_base_salary->toBeNull()
        ->new_overtime_salary->toBeNull()
        ->and($adjustment)
        ->type->toBe('bonus')
        ->name->toBe('bonus')
        ->amount->toBe(750_000)
        ->schedule_type->toBe('one_time')
        ->start_date->toDateString()->toBe('2026-11-01')
        ->end_date->toDateString()->toBe('2026-11-30');
});

test('salary adjustment upload updates salary and overtime independently', function () {
    $admin = User::factory()->create(['role' => 7]);
    salaryAdjustmentEmployee();

    $this->actingAs($admin)
        ->post(route('admin.employees.salary-adjustments.store'), [
            'period_month' => '2026-12',
            'file' => salaryAdjustmentWorkbook([
                [970001, 'Mass Salary Employee', 'Payroll', 'Staff', 'M5', '01-01-2025', '', 'Penyesuaian tahunan', 5000000, 500000, 6000000, 500000, 650000, ''],
            ]),
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $history = SalaryAdjustmentHistory::query()->firstOrFail();

    expect(Karyawan::query()->where('nip', 970001)->firstOrFail())
        ->gaji_pokok->toBe(6_000_000)
        ->gaji_overtime->toBe(650_000)
        ->and($history)
        ->old_base_salary->toBe(5_000_000)
        ->new_base_salary->toBe(6_000_000)
        ->base_salary_delta->toBe(1_000_000)
        ->old_overtime_salary->toBe(500_000)
        ->new_overtime_salary->toBe(650_000)
        ->overtime_salary_delta->toBe(150_000)
        ->payroll_method->toBe('monthly')
        ->effective_on->toDateString()->toBe('2026-12-01')
        ->bonus_amount->toBeNull()
        ->and(PayrollAdjustment::query()->count())->toBe(0);
});

test('salary adjustment upload is all or nothing when a row is invalid', function () {
    $admin = User::factory()->create(['role' => 8]);
    salaryAdjustmentEmployee();

    $this->actingAs($admin)
        ->post(route('admin.employees.salary-adjustments.store'), [
            'period_month' => '2026-11',
            'file' => salaryAdjustmentWorkbook([
                [970001, 'Mass Salary Employee', 'Payroll', 'Staff', 'M5', '', '', 'Valid', '', '', 5800000, '', '', 100000],
                [999999, 'Unknown Employee', 'Payroll', 'Staff', 'M5', '', '', 'Invalid', '', '', 7000000, '', '', 200000],
            ]),
        ])
        ->assertSessionHasErrors('file');

    expect(Karyawan::query()->where('nip', 970001)->value('gaji_pokok'))->toBe(5_000_000)
        ->and(SalaryAdjustmentBatch::query()->count())->toBe(0)
        ->and(SalaryAdjustmentHistory::query()->count())->toBe(0)
        ->and(PayrollAdjustment::query()->count())->toBe(0);
});

test('salary adjustment upload rejects zip archives for authorized users', function () {
    $admin = User::factory()->create(['role' => 6]);

    $this->actingAs($admin)
        ->post(route('admin.employees.salary-adjustments.store'), [
            'period_month' => '2026-11',
            'file' => UploadedFile::fake()->create('templates.zip', 100, 'application/zip'),
        ])
        ->assertSessionHasErrors('file');

    expect(SalaryAdjustmentBatch::query()->count())->toBe(0)
        ->and(SalaryAdjustmentHistory::query()->count())->toBe(0)
        ->and(PayrollAdjustment::query()->count())->toBe(0);
});

test('salary adjustment page and upload are forbidden for admin', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = salaryAdjustmentEmployee();

    $this->actingAs($admin)
        ->get(route('admin.employees.salary-adjustments.index'))
        ->assertForbidden();
    $this->actingAs($admin)
        ->getJson(route('admin.employees.salary-adjustments.history', $employee))
        ->assertForbidden();
    $this->actingAs($admin)
        ->get(route('admin.employees.salary-adjustments.history.export'))
        ->assertForbidden();

    $this->actingAs($admin)
        ->post(route('admin.employees.salary-adjustments.store'), [
            'period_month' => '2026-11',
            'file' => UploadedFile::fake()->create('templates.zip', 100, 'application/zip'),
        ])
        ->assertForbidden();
});

test('salary adjustment page exposes history for senior admin', function () {
    $admin = User::factory()->create(['role' => 6]);
    $this->withoutVite();

    $this->actingAs($admin)
        ->get(route('admin.employees.salary-adjustments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('EmployeeSalaryAdjustmentIndex')
            ->has('histories.data', 0)
            ->has('batches', 0));
});
