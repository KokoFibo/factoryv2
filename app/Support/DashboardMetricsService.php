<?php

namespace App\Support;

use App\Enums\KaryawanStatus;
use App\Models\AttendanceRecord;
use App\Models\Karyawan;
use Carbon\CarbonImmutable;

class DashboardMetricsService
{
    /**
     * @return array{
     *     total: int,
     *     items: list<array{level: string, total: int, percentage: float}>
     * }
     */
    public function educationDistribution(): array
    {
        $counts = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->selectRaw('pendidikan, count(*) as total')
            ->groupBy('pendidikan')
            ->pluck('total', 'pendidikan');
        $levels = [...KaryawanOptions::PENDIDIKAN, 'Belum diisi'];
        $total = (int) $counts->sum();
        $items = collect($levels)
            ->map(function (string $level) use ($counts, $total): array {
                $count = $level === 'Belum diisi'
                    ? (int) ($counts[null] ?? $counts[''] ?? 0)
                    : (int) ($counts[$level] ?? 0);

                return [
                    'level' => $level,
                    'total' => $count,
                    'percentage' => $total > 0
                        ? round(($count / $total) * 100, 1)
                        : 0.0,
                ];
            })
            ->filter(fn (array $item): bool => $item['total'] > 0 || $item['level'] === 'Belum diisi')
            ->values()
            ->all();

        return compact('total', 'items');
    }

    /**
     * @return array{
     *     items: list<array{
     *         company_id: int|null,
     *         company_name: string,
     *         opening: int,
     *         joined: int,
     *         left: int,
     *         closing: int,
     *         turnover_rate: float
     *     }>,
     *     totals: array{opening: int, joined: int, left: int, closing: int, turnover_rate: float}
     * }
     */
    public function turnoverByCompany(
        CarbonImmutable $start,
        CarbonImmutable $end,
    ): array {
        $startDate = $start->toDateString();
        $endDate = $end->toDateString();
        $rows = Karyawan::query()
            ->leftJoin('companies', 'companies.id', '=', 'karyawans.company_id')
            ->select('karyawans.company_id')
            ->selectRaw('COALESCE(companies.name, ?) as company_name', ['Tanpa Company'])
            ->selectRaw(
                'SUM(CASE WHEN karyawans.tanggal_bergabung < ? '
                .'AND (karyawans.tanggal_resigned IS NULL OR karyawans.tanggal_resigned >= ?) '
                .'AND (karyawans.tanggal_blacklist IS NULL OR karyawans.tanggal_blacklist >= ?) '
                .'THEN 1 ELSE 0 END) as opening_count',
                [$startDate, $startDate, $startDate],
            )
            ->selectRaw(
                'SUM(CASE WHEN karyawans.tanggal_bergabung BETWEEN ? AND ? '
                .'THEN 1 ELSE 0 END) as joined_count',
                [$startDate, $endDate],
            )
            ->selectRaw(
                'SUM(CASE WHEN karyawans.tanggal_resigned BETWEEN ? AND ? '
                .'OR karyawans.tanggal_blacklist BETWEEN ? AND ? '
                .'THEN 1 ELSE 0 END) as left_count',
                [$startDate, $endDate, $startDate, $endDate],
            )
            ->groupBy('karyawans.company_id', 'companies.name')
            ->orderBy('company_name')
            ->get()
            ->map(function ($row): array {
                $opening = (int) $row->opening_count;
                $joined = (int) $row->joined_count;
                $left = (int) $row->left_count;
                $closing = max(0, $opening + $joined - $left);
                $averageHeadcount = ($opening + $closing) / 2;

                return [
                    'company_id' => $row->company_id === null ? null : (int) $row->company_id,
                    'company_name' => (string) $row->company_name,
                    'opening' => $opening,
                    'joined' => $joined,
                    'left' => $left,
                    'closing' => $closing,
                    'turnover_rate' => $averageHeadcount > 0
                        ? round(($left / $averageHeadcount) * 100, 1)
                        : 0.0,
                ];
            })
            ->values();
        $opening = (int) $rows->sum('opening');
        $joined = (int) $rows->sum('joined');
        $left = (int) $rows->sum('left');
        $closing = (int) $rows->sum('closing');
        $averageHeadcount = ($opening + $closing) / 2;

        return [
            'items' => $rows->all(),
            'totals' => [
                'opening' => $opening,
                'joined' => $joined,
                'left' => $left,
                'closing' => $closing,
                'turnover_rate' => $averageHeadcount > 0
                    ? round(($left / $averageHeadcount) * 100, 1)
                    : 0.0,
            ],
        ];
    }

    /**
     * @return array{
     *     record_count: int,
     *     employee_count: int,
     *     records: list<array<string, mixed>>
     * }
     */
    public function halfDayAttendance(CarbonImmutable $month): array
    {
        $query = AttendanceRecord::query()
            ->whereBetween('attendance_date', [
                $month->startOfMonth()->toDateString(),
                $month->endOfMonth()->toDateString(),
            ])
            ->whereIn('status', ['present', 'late', 'remote'])
            ->whereHas('karyawan')
            ->whereRaw(
                '(CASE WHEN holiday_worked_hours > 0 THEN holiday_worked_hours / 2 ELSE worked_hours END) '
                .'+ COALESCE(late_penalty_hours, 0) > 0',
            )
            ->where('standard_work_hours', '>', 0)
            ->whereRaw(
                '(CASE WHEN holiday_worked_hours > 0 THEN holiday_worked_hours / 2 ELSE worked_hours END) '
                .'+ COALESCE(late_penalty_hours, 0) < (standard_work_hours / 2)',
            );
        $recordCount = (clone $query)->count();
        $employeeCount = (clone $query)->distinct()->count('karyawan_id');
        $records = (clone $query)
            ->with([
                'karyawan:id,nip,nama,company_id',
                'karyawan.company:id,name',
            ])
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(function (AttendanceRecord $record): array {
                $baseHours = $record->holiday_worked_hours > 0
                    ? ((float) $record->holiday_worked_hours / 2)
                    : (float) $record->worked_hours;

                return [
                    'id' => $record->id,
                    'employee_name' => $record->karyawan?->nama,
                    'employee_nip' => $record->karyawan?->nip,
                    'company_name' => $record->karyawan?->company?->name ?? 'Tanpa Company',
                    'attendance_date' => $record->attendance_date->toDateString(),
                    'status' => $record->status,
                    'worked_hours' => (float) $record->worked_hours,
                    'standard_work_hours' => (float) $record->standard_work_hours,
                    'half_day_threshold_hours' => round((float) $record->standard_work_hours / 2, 1),
                    'late_penalty_hours' => (int) ($record->late_penalty_hours ?? 0),
                    'base_hours_before_penalty' => round(
                        $baseHours + (int) ($record->late_penalty_hours ?? 0),
                        1,
                    ),
                ];
            })
            ->all();

        return [
            'record_count' => $recordCount,
            'employee_count' => $employeeCount,
            'records' => $records,
        ];
    }

    /**
     * @return array{
     *     missing_count: int,
     *     duplicate_employee_count: int,
     *     invalid_bri_count: int,
     *     affected_employee_count: int,
     *     employees: list<array<string, mixed>>
     * }
     */
    public function bankAccountAudit(): array
    {
        $employees = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->with('company:id,name')
            ->orderBy('nama')
            ->get([
                'id',
                'nip',
                'nama',
                'company_id',
                'nama_bank',
                'nomor_rekening',
            ]);
        $accountGroups = $employees
            ->filter(fn (Karyawan $employee): bool => trim((string) $employee->nomor_rekening) !== '')
            ->groupBy(fn (Karyawan $employee): string => mb_strtolower(trim((string) $employee->nomor_rekening)));
        $duplicateAccounts = $accountGroups
            ->filter(fn ($group): bool => $group->count() > 1)
            ->keys()
            ->flip();
        $missingCount = $employees
            ->filter(fn (Karyawan $employee): bool => trim((string) $employee->nomor_rekening) === '')
            ->count();
        $duplicateEmployeeCount = 0;
        $invalidBriCount = 0;
        $rows = $employees
            ->map(function (Karyawan $employee) use (
                $duplicateAccounts,
                &$duplicateEmployeeCount,
                &$invalidBriCount,
            ): ?array {
                $account = trim((string) $employee->nomor_rekening);
                $accountKey = mb_strtolower($account);
                $issues = [];

                if ($account === '') {
                    $issues[] = [
                        'code' => 'missing',
                        'label' => 'Belum punya nomor rekening',
                    ];
                } else {
                    if ($duplicateAccounts->has($accountKey)) {
                        $issues[] = [
                            'code' => 'duplicate',
                            'label' => 'Nomor rekening duplikat',
                        ];
                        $duplicateEmployeeCount++;
                    }

                    if (
                        $employee->nama_bank === 'BRI'
                        && preg_match('/^\d{15}$/', $account) !== 1
                    ) {
                        $issues[] = [
                            'code' => 'invalid_bri',
                            'label' => 'Rekening BRI bukan 15 digit',
                        ];
                        $invalidBriCount++;
                    }
                }

                if ($issues === []) {
                    return null;
                }

                return [
                    'id' => $employee->id,
                    'nip' => $employee->nip,
                    'employee_name' => $employee->nama,
                    'company_name' => $employee->company?->name ?? 'Tanpa Company',
                    'bank_name' => $employee->nama_bank,
                    'account_number' => $account === '' ? null : $account,
                    'issues' => $issues,
                ];
            })
            ->filter()
            ->values();

        return [
            'missing_count' => $missingCount,
            'duplicate_employee_count' => $duplicateEmployeeCount,
            'invalid_bri_count' => $invalidBriCount,
            'affected_employee_count' => $rows->count(),
            'employees' => $rows->all(),
        ];
    }
}
