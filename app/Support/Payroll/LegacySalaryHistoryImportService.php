<?php

namespace App\Support\Payroll;

use App\Enums\PayrollMethod;
use App\Models\Karyawan;
use App\Models\SalaryAdjustmentHistory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class LegacySalaryHistoryImportService
{
    private const SourceTables = ['payrolls'];

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        return $this->plan();
    }

    /**
     * @return array<string, mixed>
     */
    public function import(User $actor): array
    {
        $plan = $this->plan();

        return $this->persistPlan($plan, $actor);
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $snapshots
     * @param  Collection<int, Karyawan>  $employees
     * @param  list<string>  $sourceTables
     * @return array<string, mixed>
     */
    public function previewSnapshots(
        array $snapshots,
        Collection $employees,
        string $sourceDatabase = 'test',
        array $sourceTables = ['test'],
        int $sourceRows = 0,
    ): array {
        return $this->buildPlan(
            $snapshots,
            $employees,
            $sourceDatabase,
            $sourceTables,
            $sourceRows,
        );
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $snapshots
     * @param  Collection<int, Karyawan>  $employees
     * @param  list<string>  $sourceTables
     * @return array<string, mixed>
     */
    public function importSnapshots(
        array $snapshots,
        Collection $employees,
        User $actor,
        string $sourceDatabase = 'test',
        array $sourceTables = ['test'],
        int $sourceRows = 0,
    ): array {
        return $this->persistPlan(
            $this->buildPlan(
                $snapshots,
                $employees,
                $sourceDatabase,
                $sourceTables,
                $sourceRows,
            ),
            $actor,
        );
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function persistPlan(array $plan, User $actor): array
    {
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $removedObsolete = 0;

        DB::transaction(function () use (
            $plan,
            $actor,
            &$created,
            &$updated,
            &$unchanged,
            &$removedObsolete,
        ): void {
            $removedObsolete = SalaryAdjustmentHistory::query()
                ->where('legacy_source_table', 'payrolls_1')
                ->delete();

            foreach ($plan['rows'] as $row) {
                $history = SalaryAdjustmentHistory::query()->firstOrNew([
                    'legacy_source_table' => $row['attributes']['legacy_source_table'],
                    'legacy_payroll_id' => $row['attributes']['legacy_payroll_id'],
                ]);

                if ($history->exists && $this->matchesImportRow($history, $row['attributes'])) {
                    $unchanged++;

                    continue;
                }

                $attributes = [
                    ...$row['attributes'],
                    'raw_data' => [
                        ...$row['attributes']['raw_data'],
                        'imported_by' => $actor->id,
                        'imported_at' => $history->raw_data['imported_at'] ?? now()->toIso8601String(),
                    ],
                ];

                if (! $history->exists) {
                    $history->fill($attributes)->save();
                    $created++;

                    continue;
                }

                $history->fill($attributes)->save();
                $updated++;
            }
        });

        return [
            ...$this->summary($plan),
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'removed_obsolete' => $removedObsolete,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(): array
    {
        $sourceDatabase = $this->sourceDatabase();
        [$snapshots, $tables, $sourceRows] = $this->sourceSnapshots($sourceDatabase);
        $employees = Karyawan::query()
            ->get(['id', 'nip', 'nama', 'metode_penggajian']);

        return $this->buildPlan($snapshots, $employees, $sourceDatabase, $tables, $sourceRows);
    }

    /**
     * @param  array<int, list<array<string, mixed>>>  $snapshots
     * @param  Collection<int, Karyawan>  $employees
     * @param  list<string>  $sourceTables
     * @return array<string, mixed>
     */
    private function buildPlan(
        array $snapshots,
        Collection $employees,
        string $sourceDatabase,
        array $sourceTables,
        int $sourceRows,
    ): array {
        $employeesByNip = $employees->keyBy(
            fn (Karyawan $employee): int => (int) $employee->nip,
        );
        $rows = [];
        $matchedRows = 0;
        $unmatchedRows = 0;
        $matchedEmployees = [];
        $unmatchedNips = [];

        foreach ($snapshots as $nip => $employeePeriods) {
            /** @var Karyawan|null $employee */
            $employee = $employeesByNip->get((int) $nip);

            if (! $employee instanceof Karyawan) {
                $unmatchedRows += count($employeePeriods);
                $unmatchedNips[] = (int) $nip;

                continue;
            }

            $matchedRows += count($employeePeriods);
            $matchedEmployees[$employee->id] = true;
            $previousBase = null;
            $previousOvertime = null;

            foreach ($employeePeriods as $snapshot) {
                $baseSalary = (int) ($snapshot['gaji_pokok'] ?? 0);

                if ($baseSalary <= 0) {
                    continue;
                }

                $overtimeSalary = (int) ($snapshot['gaji_lembur'] ?? 0);
                $isOpeningRecord = $previousBase === null;

                if (! $isOpeningRecord && $baseSalary === $previousBase && $overtimeSalary === $previousOvertime) {
                    continue;
                }

                $effectiveOn = CarbonImmutable::parse($snapshot['date'])->startOfDay();
                $method = PayrollMethod::fromLegacy($snapshot['metode_penggajian'])
                    ?? $employee->metode_penggajian;
                $rows[] = [
                    'employee_nip' => (int) $employee->nip,
                    'employee_name' => $employee->nama,
                    'period_month' => $effectiveOn->format('Y-m'),
                    'payroll_method' => $method?->value,
                    'old_base_salary' => $previousBase,
                    'new_base_salary' => $baseSalary,
                    'old_overtime_salary' => $previousOvertime,
                    'new_overtime_salary' => $overtimeSalary,
                    'attributes' => [
                        'karyawan_id' => $employee->id,
                        'source' => 'legacy_payroll',
                        'period_month' => $effectiveOn->format('Y-m'),
                        'payroll_method' => $method?->value,
                        'effective_on' => $effectiveOn->toDateString(),
                        'old_base_salary' => $previousBase,
                        'new_base_salary' => $baseSalary,
                        'base_salary_delta' => $previousBase === null
                            ? null
                            : $baseSalary - $previousBase,
                        'old_overtime_salary' => $previousOvertime,
                        'new_overtime_salary' => $overtimeSalary,
                        'overtime_salary_delta' => $previousOvertime === null
                            ? null
                            : $overtimeSalary - $previousOvertime,
                        'reason' => $isOpeningRecord
                            ? 'Gaji awal tercatat dari payroll lama'
                            : 'Perubahan gaji dari payroll lama',
                        'raw_data' => [
                            'legacy_source_table' => $snapshot['source_table'],
                            'legacy_payroll_id' => (int) $snapshot['id'],
                            'legacy_status_karyawan' => $snapshot['status_karyawan'],
                        ],
                        'legacy_source_table' => $snapshot['source_table'],
                        'legacy_payroll_id' => (int) $snapshot['id'],
                    ],
                ];
                $previousBase = $baseSalary;
                $previousOvertime = $overtimeSalary;
            }
        }

        return [
            'source_database' => $sourceDatabase,
            'source_tables' => $sourceTables,
            'source_rows' => $sourceRows,
            'matched_rows' => $matchedRows,
            'unmatched_rows' => $unmatchedRows,
            'matched_employees' => count($matchedEmployees),
            'unmatched_nips' => array_values(array_unique($unmatchedNips)),
            'history_rows' => count($rows),
            'rows' => $rows,
        ];
    }

    /**
     * @return array{0: array<int, array<string, array<string, mixed>>>, 1: list<string>, 2: int}
     */
    private function sourceSnapshots(string $sourceDatabase): array
    {
        $snapshots = [];
        $loadedTables = [];
        $sourceRows = 0;

        foreach (self::SourceTables as $table) {
            if (! $this->sourceTableExists($sourceDatabase, $table)) {
                continue;
            }

            $loadedTables[] = $table;
            $tableRows = DB::table($sourceDatabase.'.'.$table)
                ->select([
                    'id',
                    'id_karyawan',
                    'date',
                    'metode_penggajian',
                    'gaji_pokok',
                    'gaji_lembur',
                    'status_karyawan',
                ])
                ->whereNotNull('id_karyawan')
                ->whereNotNull('date')
                ->orderBy('id_karyawan')
                ->orderBy('date')
                ->orderBy('id')
                ->cursor();

            foreach ($tableRows as $row) {
                $sourceRows++;
                $nip = (int) $row->id_karyawan;

                try {
                    $period = CarbonImmutable::parse($row->date)->format('Y-m');
                } catch (Throwable) {
                    continue;
                }

                $key = $nip.'|'.$period;

                $snapshots[$key] = [
                    'id' => (int) $row->id,
                    'nip' => $nip,
                    'date' => $row->date,
                    'period_month' => $period,
                    'metode_penggajian' => $row->metode_penggajian,
                    'gaji_pokok' => $row->gaji_pokok,
                    'gaji_lembur' => $row->gaji_lembur,
                    'status_karyawan' => $row->status_karyawan,
                    'source_table' => $table,
                ];
            }
        }

        if ($loadedTables === []) {
            throw new RuntimeException(
                "Tabel payrolls tidak ditemukan di database {$sourceDatabase}.",
            );
        }

        $grouped = [];

        foreach ($snapshots as $snapshot) {
            $grouped[(int) $snapshot['nip']][$snapshot['period_month']] = $snapshot;
        }

        foreach ($grouped as &$employeePeriods) {
            ksort($employeePeriods);
            $employeePeriods = array_values($employeePeriods);
        }
        unset($employeePeriods);

        return [$grouped, $loadedTables, $sourceRows];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function summary(array $plan): array
    {
        return [
            'source_database' => $plan['source_database'],
            'source_tables' => $plan['source_tables'],
            'source_rows' => $plan['source_rows'],
            'matched_rows' => $plan['matched_rows'],
            'unmatched_rows' => $plan['unmatched_rows'],
            'matched_employees' => $plan['matched_employees'],
            'unmatched_nips' => array_slice($plan['unmatched_nips'], 0, 20),
            'history_rows' => $plan['history_rows'],
            'sample' => array_slice($plan['rows'], 0, 10),
        ];
    }

    private function sourceDatabase(): string
    {
        $database = trim((string) config('database.source_database'));

        if ($database === '') {
            throw new RuntimeException('DB_SOURCE_DATABASE belum dikonfigurasi.');
        }

        return $database;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function matchesImportRow(SalaryAdjustmentHistory $history, array $attributes): bool
    {
        return (int) $history->karyawan_id === (int) $attributes['karyawan_id']
            && (string) $history->period_month === (string) $attributes['period_month']
            && (string) $history->payroll_method === (string) $attributes['payroll_method']
            && $history->effective_on?->toDateString() === $attributes['effective_on']
            && $history->old_base_salary === $attributes['old_base_salary']
            && $history->new_base_salary === $attributes['new_base_salary']
            && $history->old_overtime_salary === $attributes['old_overtime_salary']
            && $history->new_overtime_salary === $attributes['new_overtime_salary'];
    }

    private function sourceTableExists(string $database, string $table): bool
    {
        return DB::table('information_schema.TABLES')
            ->where('TABLE_SCHEMA', $database)
            ->where('TABLE_NAME', $table)
            ->exists();
    }
}
