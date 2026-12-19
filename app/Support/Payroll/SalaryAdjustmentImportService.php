<?php

namespace App\Support\Payroll;

use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\PayrollAdjustment;
use App\Models\PayrollItem;
use App\Models\PayrollVariable;
use App\Models\SalaryAdjustmentBatch;
use App\Models\SalaryAdjustmentHistory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SalaryAdjustmentImportService
{
    public function __construct(
        private readonly XlsxWorksheetReader $reader,
    ) {}

    /**
     * @return array{batch: SalaryAdjustmentBatch, changed_rows: int, bonus_adjustments: int}
     */
    public function import(UploadedFile $file, string $periodMonth, User $actor): array
    {
        $checksum = hash_file('sha256', $file->getRealPath());

        if ($checksum === false) {
            throw ValidationException::withMessages([
                'file' => 'File Excel tidak dapat dibaca.',
            ]);
        }

        if (SalaryAdjustmentBatch::query()->where('file_checksum', $checksum)->exists()) {
            throw ValidationException::withMessages([
                'file' => 'File Excel ini sudah pernah diterapkan.',
            ]);
        }

        $periodStart = CarbonImmutable::createFromFormat('!Y-m', $periodMonth)->startOfMonth();
        $periodEnd = $periodStart->endOfMonth();
        $rows = $this->readRows($file, $periodStart, $periodEnd);
        $changedRows = collect($rows)->filter(fn (array $row): bool => $row['has_changes']);

        if ($changedRows->isEmpty()) {
            throw ValidationException::withMessages([
                'file' => 'Tidak ada perubahan gaji, lembur, atau bonus pada file.',
            ]);
        }

        $bonusAdjustments = $changedRows->filter(
            fn (array $row): bool => (int) ($row['bonus_amount'] ?? 0) > 0,
        )->count();

        $batch = DB::transaction(function () use (
            $file,
            $checksum,
            $periodMonth,
            $periodStart,
            $periodEnd,
            $rows,
            $actor,
        ): SalaryAdjustmentBatch {
            $batch = SalaryAdjustmentBatch::query()->create([
                'original_filename' => $file->getClientOriginalName(),
                'file_checksum' => $checksum,
                'period_month' => $periodMonth,
                'total_rows' => count($rows),
                'changed_rows' => 0,
                'bonus_adjustments' => 0,
                'created_by' => $actor->id,
                'applied_at' => now(),
            ]);
            $changedRows = 0;
            $bonusAdjustments = 0;

            foreach ($rows as $row) {
                if (! $row['has_changes']) {
                    continue;
                }

                /** @var Karyawan $employee */
                $employee = $row['employee'];
                $before = [
                    'gaji_pokok' => (int) ($employee->gaji_pokok ?? 0),
                    'gaji_overtime' => (int) ($employee->gaji_overtime ?? 0),
                ];
                $updates = [];

                if ($row['new_base_salary'] !== null) {
                    $updates['gaji_pokok'] = $row['new_base_salary'];
                }

                if ($row['new_overtime_salary'] !== null) {
                    $updates['gaji_overtime'] = $row['new_overtime_salary'];
                }

                if ($updates !== []) {
                    $employee->update([
                        ...$updates,
                        'tanggal_update' => $periodStart->toDateString(),
                    ]);
                }

                $payrollAdjustment = null;

                if ((int) ($row['bonus_amount'] ?? 0) > 0) {
                    $variable = PayrollVariable::query()->firstOrCreate([
                        'type' => 'bonus',
                        'name' => 'bonus',
                    ]);
                    $payrollAdjustment = PayrollAdjustment::query()->create([
                        'karyawan_id' => $employee->id,
                        'payroll_variable_id' => $variable->id,
                        'type' => 'bonus',
                        'name' => 'bonus',
                        'amount' => $row['bonus_amount'],
                        'schedule_type' => 'one_time',
                        'start_date' => $periodStart->toDateString(),
                        'end_date' => $periodEnd->toDateString(),
                        'is_active' => true,
                        'notes' => trim(
                            "Bulk {$file->getClientOriginalName()} baris {$row['row_number']}. {$row['reason']}",
                        ),
                        'created_by' => $actor->id,
                        'updated_by' => $actor->id,
                    ]);
                    $bonusAdjustments++;
                }

                SalaryAdjustmentHistory::query()->create([
                    'salary_adjustment_batch_id' => $batch->id,
                    'karyawan_id' => $employee->id,
                    'payroll_adjustment_id' => $payrollAdjustment?->id,
                    'source' => 'bulk_import',
                    'period_month' => $periodMonth,
                    'payroll_method' => $employee->metode_penggajian?->value,
                    'effective_on' => $periodStart->toDateString(),
                    'old_base_salary' => $row['new_base_salary'] === null ? null : $before['gaji_pokok'],
                    'new_base_salary' => $row['new_base_salary'],
                    'base_salary_delta' => $row['new_base_salary'] === null
                        ? null
                        : $row['new_base_salary'] - $before['gaji_pokok'],
                    'old_overtime_salary' => $row['new_overtime_salary'] === null
                        ? null
                        : $before['gaji_overtime'],
                    'new_overtime_salary' => $row['new_overtime_salary'],
                    'overtime_salary_delta' => $row['new_overtime_salary'] === null
                        ? null
                        : $row['new_overtime_salary'] - $before['gaji_overtime'],
                    'bonus_amount' => $row['bonus_amount'],
                    'reason' => $row['reason'],
                    'raw_data' => $row['raw_data'],
                    'created_by' => $actor->id,
                    'created_by_name' => $actor->name,
                ]);
                $changedRows++;
            }

            $batch->update([
                'changed_rows' => $changedRows,
                'bonus_adjustments' => $bonusAdjustments,
            ]);

            return $batch;
        });

        return [
            'batch' => $batch,
            'changed_rows' => $batch->changed_rows,
            'bonus_adjustments' => $batch->bonus_adjustments,
        ];
    }

    /**
     * @return list<array{
     *     employee: Karyawan,
     *     row_number: int,
     *     new_base_salary: int|null,
     *     new_overtime_salary: int|null,
     *     bonus_amount: int|null,
     *     reason: string,
     *     has_changes: bool,
     *     raw_data: array<string, mixed>
     * }>
     */
    private function readRows(
        UploadedFile $file,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
    ): array {
        try {
            $sheetRows = $this->reader->rows($file->getRealPath());
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'file' => 'Workbook Excel tidak dapat dibaca.',
            ]);
        }

        $highestRow = min((int) (array_key_last($sheetRows) ?: 0), 5000);
        $headers = [];
        $headerRow = null;

        for ($rowNumber = 1; $rowNumber <= min(10, $highestRow); $rowNumber++) {
            $candidate = array_map(
                fn (mixed $value): string => $this->normalizeHeader($value),
                $sheetRows[$rowNumber] ?? [],
            );

            if (in_array('nip', $candidate, true) && in_array('gaji sesudah', $candidate, true)) {
                $headers = $candidate;
                $headerRow = $rowNumber;
                break;
            }
        }

        if ($headerRow === null) {
            throw ValidationException::withMessages([
                'file' => 'Header template Department/Directorate tidak ditemukan.',
            ]);
        }

        $columns = [
            'nip' => ['nip', 'id employee', 'id karyawan', 'id'],
            'name' => ['nama', 'nama karyawan'],
            'new_base_salary' => ['gaji sesudah'],
            'new_overtime_salary' => ['perubahan lemburan', 'lembur baru', 'gaji lembur baru'],
            'bonus' => ['bonus'],
            'reason' => ['alasan'],
        ];
        $indexes = [];

        foreach ($columns as $key => $aliases) {
            $index = null;

            foreach ($aliases as $alias) {
                $found = array_search($alias, $headers, true);

                if ($found !== false) {
                    $index = $found;
                    break;
                }
            }

            if ($index === null) {
                throw ValidationException::withMessages([
                    'file' => "Kolom {$key} tidak ditemukan pada template Excel.",
                ]);
            }

            $indexes[$key] = $index;
        }

        $rows = [];
        $seenNips = [];
        $employees = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->get()
            ->keyBy('nip');
        $lockedEmployeeIds = PayrollItem::query()
            ->whereIn('karyawan_id', $employees->pluck('id'))
            ->whereHas('period', function ($query) use ($periodStart, $periodEnd): void {
                $query->whereIn('status', ['processed', 'paid'])
                    ->whereDate('start_date', '<=', $periodEnd->toDateString())
                    ->whereDate('end_date', '>=', $periodStart->toDateString());
            })
            ->pluck('karyawan_id')
            ->all();

        for ($rowNumber = $headerRow + 1; $rowNumber <= $highestRow; $rowNumber++) {
            $cells = $sheetRows[$rowNumber] ?? [];
            $nip = (int) ($cells[$indexes['nip']] ?? 0);
            $name = trim((string) ($cells[$indexes['name']] ?? ''));
            $newBaseSalary = $this->optionalMoney($cells[$indexes['new_base_salary']] ?? null);
            $newOvertimeSalary = $this->optionalMoney($cells[$indexes['new_overtime_salary']] ?? null);
            $bonusAmount = $this->optionalMoney($cells[$indexes['bonus']] ?? null);

            if ($nip === 0 && $name === '' && $newBaseSalary === null && $newOvertimeSalary === null && $bonusAmount === null) {
                continue;
            }

            if ($nip <= 0) {
                $this->throwRowError($rowNumber, 'NIP wajib diisi.');
            }

            if (isset($seenNips[$nip])) {
                $this->throwRowError($rowNumber, "NIP {$nip} duplikat di dalam file.");
            }
            $seenNips[$nip] = true;

            /** @var Karyawan|null $employee */
            $employee = $employees->get($nip);

            if ($employee === null) {
                $this->throwRowError($rowNumber, "NIP {$nip} tidak ditemukan atau tidak aktif.");
            }

            if (mb_strtolower(trim((string) $employee->nama)) !== mb_strtolower($name)) {
                $this->throwRowError($rowNumber, "Nama tidak cocok untuk NIP {$nip}.");
            }

            if (in_array($employee->id, $lockedEmployeeIds, true)) {
                $this->throwRowError($rowNumber, 'Payroll periode terkait sudah diproses atau dibayar.');
            }

            if ($newBaseSalary !== null && $newBaseSalary < 0) {
                $this->throwRowError($rowNumber, 'Gaji sesudah tidak boleh negatif.');
            }

            if ($newOvertimeSalary !== null && $newOvertimeSalary < 0) {
                $this->throwRowError($rowNumber, 'Gaji lembur tidak boleh negatif.');
            }

            if ($bonusAmount !== null && $bonusAmount < 0) {
                $this->throwRowError($rowNumber, 'Bonus tidak boleh negatif.');
            }

            if ($newBaseSalary === null && $newOvertimeSalary === null && $bonusAmount === null) {
                $this->throwRowError($rowNumber, 'Isi minimal gaji, lembur, atau bonus.');
            }

            $baseChanged = $newBaseSalary !== null
                && (int) ($employee->gaji_pokok ?? 0) !== $newBaseSalary;
            $overtimeChanged = $newOvertimeSalary !== null
                && (int) ($employee->gaji_overtime ?? 0) !== $newOvertimeSalary;
            $bonusChanged = (int) ($bonusAmount ?? 0) > 0;

            if (! $baseChanged && ! $overtimeChanged && ! $bonusChanged) {
                continue;
            }

            $rows[] = [
                'employee' => $employee,
                'row_number' => $rowNumber,
                'new_base_salary' => $baseChanged ? $newBaseSalary : null,
                'new_overtime_salary' => $overtimeChanged ? $newOvertimeSalary : null,
                'bonus_amount' => $bonusChanged ? $bonusAmount : null,
                'reason' => trim((string) ($cells[$indexes['reason']] ?? '')) ?: 'Penyesuaian gaji',
                'has_changes' => true,
                'raw_data' => $cells,
            ];
        }

        return $rows;
    }

    private function optionalMoney(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (int) round($value);
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        if (preg_match('/^-?[\d.,\s]+$/', $text) !== 1) {
            throw ValidationException::withMessages([
                'file' => "Nilai '{$text}' bukan nominal yang valid.",
            ]);
        }

        return karyawan_money_to_int($text);
    }

    private function normalizeHeader(mixed $value): string
    {
        return mb_strtolower(trim((string) $value));
    }

    private function throwRowError(int $rowNumber, string $message): never
    {
        throw ValidationException::withMessages([
            'file' => "Baris {$rowNumber}: {$message}",
        ]);
    }
}
