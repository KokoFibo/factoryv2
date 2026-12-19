<?php

namespace App\Support;

use App\Enums\KaryawanStatus;
use App\Models\AttendanceRecord;
use App\Models\CalendarOverride;
use App\Models\Karyawan;
use App\Models\NationalHoliday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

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
     *     birthday_distribution: array{
     *         total: int,
     *         months: list<array{month: int, label: string, total: int, percentage: float}>
     *     },
     *     birthdays: list<array<string, mixed>>,
     *     new_employees: list<array<string, mixed>>,
     *     resigned_employees: list<array<string, mixed>>,
     *     blacklisted_employees: list<array<string, mixed>>,
     *     absent_over_three_days: list<array<string, mixed>>
     * }
     */
    public function employeeHighlights(CarbonImmutable $month): array
    {
        return [
            'birthday_distribution' => $this->birthdayDistribution(),
            'birthdays' => $this->birthdaysForMonth($month),
            'new_employees' => $this->newEmployeesForMonth($month),
            'resigned_employees' => $this->resignedEmployeesForMonth($month),
            'blacklisted_employees' => $this->blacklistedEmployeesForMonth($month),
            'absent_over_three_days' => $this->absentEmployeesOverThreeDays(),
        ];
    }

    /**
     * @return array{
     *     birthdays: list<array<string, mixed>>,
     *     new_employees: list<array<string, mixed>>,
     *     resigned_employees: list<array<string, mixed>>,
     *     blacklisted_employees: list<array<string, mixed>>
     * }
     */
    public function monthlyEmployeeHighlights(CarbonImmutable $month): array
    {
        return [
            'birthdays' => $this->birthdaysForMonth($month),
            'new_employees' => $this->newEmployeesForMonth($month),
            'resigned_employees' => $this->resignedEmployeesForMonth($month),
            'blacklisted_employees' => $this->blacklistedEmployeesForMonth($month),
        ];
    }

    /**
     * @return array{
     *     total: int,
     *     months: list<array{month: int, label: string, total: int, percentage: float}>
     * }
     */
    public function birthdayDistribution(): array
    {
        $employees = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->whereNotNull('tanggal_lahir')
            ->get(['id', 'tanggal_lahir']);
        $counts = array_fill(1, 12, 0);

        foreach ($employees as $employee) {
            $counts[$employee->tanggal_lahir->month]++;
        }

        $total = $employees->count();
        $months = collect(range(1, 12))
            ->map(function (int $month) use ($counts, $total): array {
                $count = $counts[$month];

                return [
                    'month' => $month,
                    'label' => CarbonImmutable::create(2024, $month, 1)
                        ->locale('id')
                        ->translatedFormat('F'),
                    'total' => $count,
                    'percentage' => $total > 0
                        ? round(($count / $total) * 100, 1)
                        : 0.0,
                ];
            })
            ->all();

        return compact('total', 'months');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function birthdaysForMonth(CarbonImmutable $month): array
    {
        return Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->whereNotNull('tanggal_lahir')
            ->whereMonth('tanggal_lahir', $month->month)
            ->with([
                'company:id,name',
                'department:id,name',
            ])
            ->get([
                'id',
                'uuid',
                'nip',
                'nama',
                'status_karyawan',
                'tanggal_lahir',
                'company_id',
                'department_id',
            ])
            ->sortBy(fn (Karyawan $employee): array => [
                $employee->tanggal_lahir->day,
                $employee->nama,
            ])
            ->values()
            ->map(fn (Karyawan $employee): array => [
                ...$this->employeeHighlightRow($employee),
                'tanggal_lahir' => $employee->tanggal_lahir->toDateString(),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function newEmployeesForMonth(CarbonImmutable $month): array
    {
        return Karyawan::query()
            ->whereBetween('tanggal_bergabung', [
                $month->startOfMonth()->toDateString(),
                $month->endOfMonth()->toDateString(),
            ])
            ->with([
                'company:id,name',
                'department:id,name',
            ])
            ->orderByDesc('tanggal_bergabung')
            ->orderBy('nama')
            ->get([
                'id',
                'uuid',
                'nip',
                'nama',
                'status_karyawan',
                'tanggal_bergabung',
                'company_id',
                'department_id',
            ])
            ->map(fn (Karyawan $employee): array => [
                ...$this->employeeHighlightRow($employee),
                'tanggal_bergabung' => $employee->tanggal_bergabung->toDateString(),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resignedEmployeesForMonth(CarbonImmutable $month): array
    {
        return Karyawan::query()
            ->where('status_karyawan', KaryawanStatus::Resigned->value)
            ->whereBetween('tanggal_resigned', [
                $month->startOfMonth()->toDateString(),
                $month->endOfMonth()->toDateString(),
            ])
            ->with([
                'company:id,name',
                'department:id,name',
            ])
            ->orderByDesc('tanggal_resigned')
            ->orderBy('nama')
            ->get([
                'id',
                'uuid',
                'nip',
                'nama',
                'status_karyawan',
                'tanggal_resigned',
                'company_id',
                'department_id',
            ])
            ->map(fn (Karyawan $employee): array => [
                ...$this->employeeHighlightRow($employee),
                'tanggal_resigned' => $employee->tanggal_resigned->toDateString(),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function blacklistedEmployeesForMonth(CarbonImmutable $month): array
    {
        return Karyawan::query()
            ->where('status_karyawan', KaryawanStatus::Blacklist->value)
            ->whereBetween('tanggal_blacklist', [
                $month->startOfMonth()->toDateString(),
                $month->endOfMonth()->toDateString(),
            ])
            ->with([
                'company:id,name',
                'department:id,name',
            ])
            ->orderByDesc('tanggal_blacklist')
            ->orderBy('nama')
            ->get([
                'id',
                'uuid',
                'nip',
                'nama',
                'status_karyawan',
                'tanggal_blacklist',
                'company_id',
                'department_id',
            ])
            ->map(fn (Karyawan $employee): array => [
                ...$this->employeeHighlightRow($employee),
                'tanggal_blacklist' => $employee->tanggal_blacklist->toDateString(),
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function absenceRisk(): array
    {
        $today = CarbonImmutable::today();
        $windowStart = $today->subDays(59);
        $employees = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->where(function ($query) use ($today): void {
                $query->whereNull('tanggal_bergabung')
                    ->orWhereDate('tanggal_bergabung', '<', $today->toDateString());
            })
            ->with([
                'company:id,name',
                'department:id,name',
            ])
            ->orderBy('nama')
            ->get([
                'id',
                'uuid',
                'nip',
                'nama',
                'hp',
                'status_karyawan',
                'tanggal_bergabung',
                'company_id',
                'directorate_id',
                'department_id',
            ]);

        if ($employees->isEmpty()) {
            return [];
        }

        $records = AttendanceRecord::query()
            ->whereIn('karyawan_id', $employees->pluck('id'))
            ->whereBetween('attendance_date', [
                $windowStart->toDateString(),
                $today->toDateString(),
            ])
            ->get(['karyawan_id', 'attendance_date', 'status'])
            ->groupBy('karyawan_id')
            ->map(fn (Collection $rows): Collection => $rows->keyBy(
                fn (AttendanceRecord $record): string => $record->attendance_date->toDateString(),
            ));
        $lastAttendance = AttendanceRecord::query()
            ->whereIn('karyawan_id', $employees->pluck('id'))
            ->whereIn('status', ['present', 'late', 'remote'])
            ->selectRaw('karyawan_id, MAX(attendance_date) as last_attendance_date')
            ->groupBy('karyawan_id')
            ->pluck('last_attendance_date', 'karyawan_id');
        $calendar = $this->workingCalendar($employees, $windowStart, $today);

        return $employees
            ->map(function (Karyawan $employee) use (
                $calendar,
                $lastAttendance,
                $records,
                $today,
                $windowStart,
            ): ?array {
                $employeeRecords = $records->get($employee->id, collect());
                $cursor = $today->subDay();
                $consecutiveAbsences = 0;
                $joinedOn = $employee->tanggal_bergabung?->toImmutable();

                while ($cursor->greaterThanOrEqualTo($windowStart)) {
                    if ($joinedOn !== null && $cursor->lessThan($joinedOn)) {
                        break;
                    }

                    if (! $this->isWorkingDay($employee, $cursor, $calendar)) {
                        $cursor = $cursor->subDay();

                        continue;
                    }

                    $record = $employeeRecords->get($cursor->toDateString());

                    if (
                        $record !== null
                        && $record->status !== 'absent'
                    ) {
                        break;
                    }

                    $consecutiveAbsences++;
                    $cursor = $cursor->subDay();
                }

                if ($consecutiveAbsences <= 3) {
                    return null;
                }

                return [
                    ...$this->employeeHighlightRow($employee),
                    'hp' => $employee->hp,
                    'absent_working_days' => $consecutiveAbsences,
                    'last_attendance_date' => $lastAttendance->get($employee->id),
                ];
            })
            ->filter()
            ->sortByDesc('absent_working_days')
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function absentEmployeesOverThreeDays(): array
    {
        return $this->absenceRisk();
    }

    /**
     * @param  Collection<int, Karyawan>  $employees
     * @return array{
     *     holiday_dates: array<string, true>,
     *     overrides: Collection<string, Collection<int, CalendarOverride>>
     * }
     */
    private function workingCalendar(
        Collection $employees,
        CarbonImmutable $start,
        CarbonImmutable $end,
    ): array {
        $holidayDates = [];
        $holidays = NationalHoliday::query()
            ->where('country_code', 'ID')
            ->where('is_active', true)
            ->whereDate('starts_on', '<=', $end->toDateString())
            ->where(function ($query) use ($start): void {
                $query->whereNull('ends_on')
                    ->orWhereDate('ends_on', '>=', $start->toDateString());
            })
            ->get(['starts_on', 'ends_on']);

        foreach ($holidays as $holiday) {
            $cursor = $holiday->starts_on->toImmutable();
            $holidayEnd = ($holiday->ends_on ?? $holiday->starts_on)->toImmutable();

            if ($cursor->lessThan($start)) {
                $cursor = $start;
            }

            if ($holidayEnd->greaterThan($end)) {
                $holidayEnd = $end;
            }

            while ($cursor->lessThanOrEqualTo($holidayEnd)) {
                $holidayDates[$cursor->toDateString()] = true;
                $cursor = $cursor->addDay();
            }
        }

        $companyIds = $employees->pluck('company_id')->filter()->unique()->values();
        $overrides = $companyIds->isEmpty()
            ? collect()
            : CalendarOverride::query()
                ->whereIn('company_id', $companyIds)
                ->whereBetween('calendar_date', [
                    $start->toDateString(),
                    $end->toDateString(),
                ])
                ->get()
                ->groupBy(
                    fn (CalendarOverride $override): string => $override->company_id
                        .'|'
                        .$override->calendar_date->toDateString(),
                );

        return [
            'holiday_dates' => $holidayDates,
            'overrides' => $overrides,
        ];
    }

    /**
     * @param  array{
     *     holiday_dates: array<string, true>,
     *     overrides: Collection<string, Collection<int, CalendarOverride>>
     * }  $calendar
     */
    private function isWorkingDay(
        Karyawan $employee,
        CarbonImmutable $date,
        array $calendar,
    ): bool {
        if ($employee->company_id !== null) {
            $override = $calendar['overrides']
                ->get($employee->company_id.'|'.$date->toDateString(), collect())
                ->filter(fn (CalendarOverride $candidate): bool => (
                    $candidate->directorate_id === null
                    || $candidate->directorate_id === $employee->directorate_id
                ) && (
                    $candidate->department_id === null
                    || $candidate->department_id === $employee->department_id
                ))
                ->sortByDesc(fn (CalendarOverride $candidate): array => [
                    ($candidate->directorate_id !== null ? 1 : 0)
                        + ($candidate->department_id !== null ? 2 : 0),
                    $candidate->id,
                ])
                ->first();

            if ($override !== null) {
                return ! $override->is_holiday_pay;
            }
        }

        if (isset($calendar['holiday_dates'][$date->toDateString()])) {
            return false;
        }

        return ! $date->isSunday();
    }

    /**
     * @return array<string, mixed>
     */
    private function employeeHighlightRow(Karyawan $employee): array
    {
        return [
            'id' => $employee->id,
            'uuid' => $employee->uuid,
            'nip' => $employee->nip,
            'nama' => $employee->nama,
            'status' => $employee->status_karyawan?->value,
            'status_label' => $employee->status_karyawan?->displayLabel(),
            'company_name' => $employee->company?->name ?? 'Tanpa Company',
            'department_name' => $employee->department?->name,
        ];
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
