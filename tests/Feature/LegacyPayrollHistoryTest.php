<?php

use App\Jobs\ImportLegacyPayrollGroupJob;
use App\Models\LegacyPayrollBatch;
use App\Models\LegacyPayrollImportGroup;
use App\Models\LegacyPayrollRecord;
use App\Models\User;
use App\Support\Payroll\LegacyPayrollColumnCatalog;
use App\Support\Payroll\LegacyPayrollExcelParser;
use App\Support\Payroll\LegacyPayrollImportService;
use App\Support\Payroll\XlsxWorksheetReader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function legacyPayrollRow(array $overrides = []): array
{
    $columns = LegacyPayrollColumnCatalog::columns();
    $row = array_fill_keys(array_column($columns, 'key'), 0);

    foreach ($columns as $column) {
        if (in_array($column['type'], ['text', 'boolean'], true)) {
            $row[$column['key']] = '';
        }
    }

    return [
        ...$row,
        'legacy_employee_id' => '36',
        'employee_name' => 'Dediy Sudianto',
        'bank_name' => 'BRI',
        'bank_account_number' => "'044001009733503",
        'position_name' => 'Manager',
        'company_name' => 'YAM',
        'directorate_name' => 'Asset Management Services Center',
        'department_name' => 'GA',
        'payroll_method' => 'Perbulan',
        'work_days' => 25,
        'worked_hours' => 176,
        'overtime_hours' => 17.5,
        'base_salary' => 9_000_000,
        'overtime_rate' => 15_000,
        'holiday_salary' => 0,
        'bonus_meal' => 250_000,
        'late_absence_penalty' => 50_000,
        'water_fee' => 50_000,
        'locker_fee' => 15_000,
        'employment_status' => 'PKWT',
        'bpjs_salary' => 9_000_000,
        'employee_jht' => 180_000,
        'employee_jp' => 90_000,
        'employee_jkk_enabled' => true,
        'employee_jkm_enabled' => true,
        'employee_health' => 90_000,
        'company_jht' => 333_000,
        'company_jp' => 180_000,
        'company_jkk' => 21_600,
        'company_jkm' => 27_000,
        'company_health' => 360_000,
        'taxable_income' => 16_408_600,
        'ptkp' => 'K0',
        'ter' => 'A',
        'rate_percent' => 7,
        'source_pph21' => 1_148_602,
        'net_total' => 14_491_398,
        ...$overrides,
    ];
}

function legacyPayrollXlsxPath(
    array $rows,
    string $title = 'Perincian Payroll November 2026',
    string $filename = 'payroll.xlsx',
): string {
    Storage::disk('local')->makeDirectory('testing');
    $path = Storage::disk('local')->path('testing/'.$filename);
    $columns = LegacyPayrollColumnCatalog::columns();
    $sheetRows = '';
    $sheetRows .= legacyPayrollXmlRow(1, ['A' => $title]);
    $sheetRows .= legacyPayrollXmlRow(2, ['AE' => 'Karyawan', 'AJ' => 'Company']);
    $headers = [];

    foreach ($columns as $column) {
        $headers[$column['letter']] = $column['source_header'];
    }

    $sheetRows .= legacyPayrollXmlRow(3, $headers);

    foreach (array_values($rows) as $index => $row) {
        $cells = [];

        foreach ($columns as $column) {
            $value = $row[$column['key']] ?? null;

            if ($value === null || $value === '' || $value === false) {
                continue;
            }

            $cells[$column['letter']] = $column['type'] === 'boolean' && $value === true
                ? 'Yes'
                : $value;
        }

        $sheetRows .= legacyPayrollXmlRow(4 + $index, $cells);
    }

    $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<sheetData>'.$sheetRows.'</sheetData></worksheet>';
    $archive = new ZipArchive;

    expect($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $archive->addFromString('[Content_Types].xml', legacyPayrollContentTypesXml());
    $archive->addFromString('_rels/.rels', legacyPayrollRootRelsXml());
    $archive->addFromString('xl/workbook.xml', legacyPayrollWorkbookXml());
    $archive->addFromString('xl/_rels/workbook.xml.rels', legacyPayrollWorkbookRelsXml());
    $archive->addFromString('xl/worksheets/sheet1.xml', $worksheet);
    $archive->close();

    return $path;
}

function legacyPayrollUploadedFile(
    array $rows,
    string $title = 'Perincian Payroll November 2026',
    string $filename = 'payroll.xlsx',
): UploadedFile {
    $path = legacyPayrollXlsxPath($rows, $title, $filename);

    return new UploadedFile(
        $path,
        $filename,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        null,
        true,
    );
}

/**
 * @param  array<string, mixed>  $cells
 */
function legacyPayrollXmlRow(int $rowNumber, array $cells): string
{
    $xml = '<row r="'.$rowNumber.'">';

    foreach ($cells as $column => $value) {
        $reference = $column.$rowNumber;

        if (is_int($value) || is_float($value)) {
            $xml .= '<c r="'.$reference.'"><v>'.$value.'</v></c>';
        } else {
            $xml .= '<c r="'.$reference.'" t="inlineStr"><is><t xml:space="preserve">'
                .htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                .'</t></is></c>';
        }
    }

    return $xml.'</row>';
}

function legacyPayrollContentTypesXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        .'<Default Extension="xml" ContentType="application/xml"/>'
        .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        .'</Types>';
}

function legacyPayrollRootRelsXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        .'</Relationships>';
}

function legacyPayrollWorkbookXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        .'<sheets>'
        .'<sheet name="Payroll Excel View" sheetId="1" r:id="rId1"/>'
        .'</sheets></workbook>';
}

function legacyPayrollWorkbookRelsXml(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        .'</Relationships>';
}

function legacyPayrollImportBatch(
    string $path,
    User $actor,
    string $filename = 'payroll.xlsx',
    ?LegacyPayrollImportGroup $group = null,
): LegacyPayrollBatch
{
    return LegacyPayrollBatch::factory()->create([
        'legacy_payroll_import_group_id' => $group?->id,
        'stored_path' => 'testing/'.basename($path),
        'file_checksum' => hash_file('sha256', $path),
        'original_filename' => $filename,
        'imported_by' => $actor->id,
    ]);
}

test('parser reads Payroll Excel View and preserves employee and company BPJS values', function () {
    Storage::fake('local');
    $path = legacyPayrollXlsxPath([
        legacyPayrollRow(),
        legacyPayrollRow([
            'legacy_employee_id' => '37',
            'employee_name' => 'Second Employee',
            'company_name' => 'YIG',
            'source_pph21' => 0,
            'rate_percent' => 0,
            'taxable_income' => 5_000_000,
        ]),
    ]);

    $parsed = app(LegacyPayrollExcelParser::class)->parse($path);
    $first = $parsed['records'][0];

    expect($parsed['period_month'])->toBe('2026-11')
        ->and($parsed['period_label'])->toBe('November 2026')
        ->and($parsed['row_count'])->toBe(2)
        ->and($parsed['employee_count'])->toBe(2)
        ->and($parsed['total_salary'])->toBe(28_982_796)
        ->and($parsed['pph21_total'])->toBe(1_148_602)
        ->and($first['payload']['employee_jht'])->toBe(180_000)
        ->and($first['payload']['employee_jp'])->toBe(90_000)
        ->and($first['payload']['employee_health'])->toBe(90_000)
        ->and($first['payload']['employee_jkk_enabled'])->toBeTrue()
        ->and($first['payload']['employee_jkm_enabled'])->toBeTrue()
        ->and($first['payload']['company_jht'])->toBe(333_000)
        ->and($first['payload']['company_jp'])->toBe(180_000)
        ->and($first['payload']['company_jkk'])->toBe(21_600)
        ->and($first['payload']['company_jkm'])->toBe(27_000)
        ->and($first['payload']['company_health'])->toBe(360_000)
        ->and($first['calculated_pph21'])->toBe(1_148_602)
        ->and($first['pph21_difference'])->toBe(0)
        ->and($first['bank_account_number'])->toBe('044001009733503')
        ->and($first['payload']['water_fee'])->toBe(50_000)
        ->and($first['payload']['locker_fee'])->toBe(15_000)
        ->and($first['payload']['bonus_meal'])->toBe(250_000)
        ->and($first['payload']['late_absence_penalty'])->toBe(50_000)
        ->and($first['payload'])->not->toHaveKey('bank_account_number');
});

test('bulk queue job imports workbook, updates progress, encrypts fields, and marks paid', function () {
    Storage::fake('local');
    $actor = User::factory()->create(['role' => 6]);
    $path = legacyPayrollXlsxPath([legacyPayrollRow()]);
    $group = LegacyPayrollImportGroup::factory()->create([
        'imported_by' => $actor->id,
        'total_files' => 1,
    ]);
    $batch = legacyPayrollImportBatch($path, $actor, group: $group);

    (new ImportLegacyPayrollGroupJob($group->id))->handle(app(LegacyPayrollImportService::class));
    $batch->refresh();
    $group->refresh();
    $record = LegacyPayrollRecord::query()->firstOrFail();

    expect($batch->status)->toBe(LegacyPayrollBatch::STATUS_COMPLETED)
        ->and($batch->is_paid)->toBeTrue()
        ->and($batch->paid_at)->not->toBeNull()
        ->and($batch->period_month)->toBe('2026-11')
        ->and($batch->row_count)->toBe(1)
        ->and($batch->employee_count)->toBe(1)
        ->and((float) $batch->total_salary)->toBe(14_491_398.0)
        ->and($batch->progress_percent)->toBe(100)
        ->and($batch->pph21_total)->toBe(1_148_602)
        ->and($group->status)->toBe(LegacyPayrollImportGroup::STATUS_COMPLETED)
        ->and($group->progress_percent)->toBe(100)
        ->and($group->completed_files)->toBe(1)
        ->and($record->legacy_employee_id)->toBe('36')
        ->and($record->bank_account_number)->toBe('044001009733503')
        ->and($record->nik)->toBeNull()
        ->and($record->npwp)->toBeNull()
        ->and($record->payload['company_jht'])->toBe(333_000)
        ->and($record->payload)->not->toHaveKey('bank_account_number')
        ->and(DB::table('legacy_payroll_records')->where('id', $record->id)->value('bank_account_number'))
        ->not->toBe('044001009733503');
});

test('newer completed batch overwrites previous period and pph21 export uses active paid periods', function () {
    Storage::fake('local');
    $senior = User::factory()->create(['role' => 6]);
    $oldPath = legacyPayrollXlsxPath([
        legacyPayrollRow([
            'legacy_employee_id' => '1',
            'employee_name' => 'Employee One',
            'taxable_income' => 1_000_000,
            'rate_percent' => 10,
            'source_pph21' => 100_000,
        ]),
        legacyPayrollRow([
            'legacy_employee_id' => '2',
            'employee_name' => 'Employee Two',
            'taxable_income' => 1_000_000,
            'rate_percent' => 5,
            'source_pph21' => 50_000,
        ]),
    ], 'Perincian Payroll November 2026', 'nov-old.xlsx');
    $activePath = legacyPayrollXlsxPath([
        legacyPayrollRow([
            'legacy_employee_id' => '1',
            'employee_name' => 'Employee One',
            'taxable_income' => 1_200_000,
            'rate_percent' => 10,
            'source_pph21' => 120_000,
        ]),
        legacyPayrollRow([
            'legacy_employee_id' => '2',
            'employee_name' => 'Employee Two',
            'taxable_income' => 1_000_000,
            'rate_percent' => 5,
            'source_pph21' => 50_000,
        ]),
    ], 'Perincian Payroll November 2026', 'nov-active.xlsx');
    $decemberPath = legacyPayrollXlsxPath([
        legacyPayrollRow([
            'legacy_employee_id' => '1',
            'employee_name' => 'Employee One',
            'taxable_income' => 800_000,
            'rate_percent' => 10,
            'source_pph21' => 80_000,
        ]),
    ], 'Perincian Payroll Desember 2026', 'dec.xlsx');
    $oldBatch = legacyPayrollImportBatch($oldPath, $senior, 'nov-old.xlsx');
    $activeBatch = legacyPayrollImportBatch($activePath, $senior, 'nov-active.xlsx');
    $decemberBatch = legacyPayrollImportBatch($decemberPath, $senior, 'dec.xlsx');
    $service = app(LegacyPayrollImportService::class);
    $service->process($oldBatch->id);
    $service->process($activeBatch->id);
    $service->process($decemberBatch->id);

    expect($oldBatch->fresh())->toBeNull()
        ->and($activeBatch->refresh()->status)->toBe(LegacyPayrollBatch::STATUS_COMPLETED)
        ->and((float) $activeBatch->total_salary)->toBe(14_491_398.0)
        ->and($activeBatch->records()->count())->toBe(2)
        ->and(LegacyPayrollRecord::query()->count())->toBe(3)
        ->and(Storage::disk('local')->exists('testing/nov-old.xlsx'))->toBeFalse();

    $response = $this->actingAs($senior)
        ->get(route('admin.payroll-history.export-pph21', [
            'start_month' => '2026-11',
            'end_month' => '2026-12',
        ]))
        ->assertOk()
        ->assertDownload('Rekap_PPh21_Dibayar_2026-11_2026-12.xlsx');
    $exportPath = $response->baseResponse->getFile()->getPathname();
    $reader = app(XlsxWorksheetReader::class);
    $summaryRows = $reader->rowsFromSheet($exportPath, 'Rekap PPh 21');
    $detailRows = $reader->rowsFromSheet($exportPath, 'Detail per Periode');
    $employeeOne = collect($summaryRows)
        ->first(fn (array $row): bool => (string) ($row[0] ?? '') === '1');

    expect($employeeOne[4] ?? null)->toBe(2)
        ->and((int) ($employeeOne[7] ?? 0))->toBe(200_000)
        ->and((int) ($employeeOne[9] ?? 0))->toBe(0)
        ->and($detailRows)->toHaveCount(6)
        ->and($detailRows[3][8] ?? null)->toBe('Total BPJS');

    $this->actingAs($senior)
        ->get(route('admin.payroll-history.export', $activeBatch))
        ->assertOk()
        ->assertDownload("Payroll_Lengkap_2026-11_{$activeBatch->id}.xlsx");
});

test('senior admin can upload multiple files and jobs are queued with current user', function () {
    Storage::fake('local');
    Queue::fake();
    $senior = User::factory()->create(['role' => 6]);
    $november = legacyPayrollUploadedFile(
        [legacyPayrollRow()],
        'Perincian Payroll November 2026',
        'november.xlsx',
    );
    $december = legacyPayrollUploadedFile(
        [legacyPayrollRow(['legacy_employee_id' => '38'])],
        'Perincian Payroll Desember 2026',
        'desember.xlsx',
    );

    $this->actingAs($senior)
        ->post(route('admin.payroll-history.import'), [
            'files' => [$november, $december],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $group = LegacyPayrollImportGroup::query()->firstOrFail();
    $batches = $group->batches()->orderBy('id')->get();

    expect($group->total_files)->toBe(2)
        ->and($group->status)->toBe(LegacyPayrollImportGroup::STATUS_QUEUED)
        ->and($batches)->toHaveCount(2)
        ->and($batches->pluck('status')->unique()->all())->toBe([LegacyPayrollBatch::STATUS_QUEUED])
        ->and($batches->pluck('imported_by')->unique()->all())->toBe([$senior->id]);
    Queue::assertPushed(
        ImportLegacyPayrollGroupJob::class,
        fn (ImportLegacyPayrollGroupJob $job): bool => $job->importGroupId === $group->id,
    );

    app(LegacyPayrollImportService::class)->processGroup($group->id);
    $group->refresh();

    expect($group->status)->toBe(LegacyPayrollImportGroup::STATUS_COMPLETED)
        ->and($group->progress_percent)->toBe(100)
        ->and($group->completed_files)->toBe(2)
        ->and((float) $group->batches()->sum('total_salary'))->toBe(28_982_796.0);
});

test('failed import keeps previous active batch and records validation error', function () {
    Storage::fake('local');
    $senior = User::factory()->create(['role' => 6]);
    $validPath = legacyPayrollXlsxPath([legacyPayrollRow()], filename: 'valid.xlsx');
    $validBatch = legacyPayrollImportBatch($validPath, $senior, 'valid.xlsx');
    $service = app(LegacyPayrollImportService::class);
    $service->process($validBatch->id);
    $invalidPath = Storage::disk('local')->path('testing/invalid.xlsx');
    file_put_contents($invalidPath, 'bukan xlsx');
    $invalidBatch = LegacyPayrollBatch::factory()->create([
        'stored_path' => 'testing/invalid.xlsx',
        'file_checksum' => hash_file('sha256', $invalidPath),
        'original_filename' => 'invalid.xlsx',
        'imported_by' => $senior->id,
    ]);

    expect(fn () => $service->process($invalidBatch->id))->toThrow(RuntimeException::class);

    expect($invalidBatch->refresh()->status)->toBe(LegacyPayrollBatch::STATUS_FAILED)
        ->and($invalidBatch->error_message)->toContain('workbook XLSX')
        ->and($validBatch->refresh()->status)->toBe(LegacyPayrollBatch::STATUS_COMPLETED);
});

test('senior admin can view historical payroll and lower roles are forbidden', function () {
    Storage::fake('local');
    $senior = User::factory()->create(['role' => 6]);
    $admin = User::factory()->create(['role' => 5]);
    $path = legacyPayrollXlsxPath([legacyPayrollRow()]);
    $batch = legacyPayrollImportBatch($path, $senior);
    app(LegacyPayrollImportService::class)->process($batch->id);

    $this->actingAs($admin)
        ->get(route('admin.payroll-history.index'))
        ->assertForbidden();
    $this->actingAs($admin)
        ->get(route('admin.payroll-history.show', $batch))
        ->assertForbidden();
    $this->actingAs($senior)
        ->get(route('admin.payroll-history.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('PayrollHistory/Index')
            ->where('auth.can.accessPayrollHistory', true)
            ->where('stats.totalSalary', 14_491_398)
            ->missing('stats.totalPph21')
            ->has('activeGroups', 0)
            ->where('latestFinishedGroup', null)
            ->where('batches.data.0.total_salary', 14_491_398)
            ->has('batches.data', 1));
    $this->actingAs($senior)
        ->get(route('admin.payroll-history.show', $batch))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('PayrollHistory/Show')
            ->has('columns', 46)
            ->has('records.data', 1)
            ->where('records.data.0.values.employee_jht', 180_000)
            ->where('records.data.0.values.company_jht', 333_000)
            ->where('records.data.0.values.employee_jkk_enabled', true)
            ->where('records.data.0.values.bank_account_number', '044001009733503')
            ->where('records.data.0.values.water_fee', 50_000));
});

test('archive batches are ordered by newest payroll period', function () {
    $senior = User::factory()->create(['role' => 6]);
    $periods = ['2026-10', '2026-12', '2026-11'];

    foreach ($periods as $period) {
        LegacyPayrollBatch::factory()->completed()->create([
            'period_month' => $period,
            'imported_by' => $senior->id,
            'total_salary' => 100,
        ]);
    }

    $this->actingAs($senior)
        ->get(route('admin.payroll-history.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('batches.data.0.period_month', '2026-12')
            ->where('batches.data.1.period_month', '2026-11')
            ->where('batches.data.2.period_month', '2026-10'));
});

test('purge command removes archive database rows and only related storage files', function () {
    Storage::fake('local');
    $developer = User::factory()->create(['role' => 8]);
    $group = LegacyPayrollImportGroup::factory()->create([
        'imported_by' => $developer->id,
        'status' => LegacyPayrollImportGroup::STATUS_COMPLETED,
        'total_files' => 1,
        'completed_files' => 1,
        'processed_files' => 1,
        'progress_percent' => 100,
    ]);
    $batch = LegacyPayrollBatch::factory()->completed()->create([
        'legacy_payroll_import_group_id' => $group->id,
        'imported_by' => $developer->id,
    ]);
    LegacyPayrollRecord::factory()->create([
        'legacy_payroll_batch_id' => $batch->id,
    ]);
    Storage::disk('local')->put('legacy-payroll-imports/source.xlsx', 'source');
    Storage::disk('local')->put('exports/rekap-pph21-dibayar-2026-11.xlsx', 'pph');
    Storage::disk('local')->put('exports/other-export.xlsx', 'other');

    $this->artisan('payroll-history:purge', ['--force' => true])
        ->assertExitCode(0);

    expect(LegacyPayrollRecord::query()->count())->toBe(0)
        ->and(LegacyPayrollBatch::query()->count())->toBe(0)
        ->and(LegacyPayrollImportGroup::query()->count())->toBe(0)
        ->and(Storage::disk('local')->exists('legacy-payroll-imports/source.xlsx'))->toBeFalse()
        ->and(Storage::disk('local')->exists('exports/rekap-pph21-dibayar-2026-11.xlsx'))->toBeFalse()
        ->and(Storage::disk('local')->exists('exports/other-export.xlsx'))->toBeTrue();
});
