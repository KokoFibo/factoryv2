<?php

namespace App\Support\Attendance;

use App\Models\CalendarOverride;
use App\Models\CalendarOverrideWorkSchedule;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\RegularWorkSchedule;
use App\Models\SpecialWorkSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class CalendarOverrideWorkSchedulePreview
{
    /**
     * @param  list<int>  $companyIds
     * @return list<array<string, mixed>>
     */
    public function for(
        array $companyIds,
        CarbonImmutable $calendarDate,
        string $dayType,
        ?CalendarOverride $calendarOverride = null,
        bool $global = false,
    ): array {
        $companyIds = array_values(array_unique(array_map('intval', $companyIds)));
        $companyNames = Company::query()
            ->whereIn('id', $companyIds)
            ->pluck('name', 'id');
        $schedules = RegularWorkSchedule::query()
            ->with('breaks')
            ->whereDate('starts_on', '<=', $calendarDate->toDateString())
            ->where(function ($query) use ($calendarDate): void {
                $query->whereNull('ends_on')
                    ->orWhereDate('ends_on', '>=', $calendarDate->toDateString());
            })
            ->where(function ($query) use ($companyIds): void {
                $query->whereNull('company_id')
                    ->orWhereIn('company_id', $companyIds);
            })
            ->where(function ($query) use ($dayType): void {
                $query->whereNull('day_type')
                    ->orWhere('day_type', $dayType);
            })
            ->where(function ($query): void {
                $query->whereNull('schedule_profile')
                    ->orWhereIn('schedule_profile', array_keys(SpecialWorkSchedule::PROFILES));
            })
            ->get();
        $directorateNames = Directorate::query()
            ->whereIn('id', $schedules->pluck('directorate_id')->filter()->unique())
            ->pluck('name', 'id');
        $departmentNames = Department::query()
            ->whereIn('id', $schedules->pluck('department_id')->filter()->unique())
            ->pluck('name', 'id');
        $rows = [];

        foreach ($companyIds as $companyId) {
            $companyName = (string) ($companyNames[$companyId] ?? 'Company');
            $companySchedules = $schedules->filter(
                fn (RegularWorkSchedule $schedule): bool => $schedule->company_id === null
                    || (int) $schedule->company_id === $companyId,
            );

            foreach (array_keys(SpecialWorkSchedule::PROFILES) as $profile) {
                $profileSchedules = $companySchedules->filter(
                    fn (RegularWorkSchedule $schedule): bool => $schedule->schedule_profile === null
                        || $schedule->schedule_profile === $profile,
                );
                $companyWide = $profileSchedules
                    ->whereNull('directorate_id')
                    ->whereNull('department_id');
                $this->appendScopeRows(
                    $rows,
                    $companyWide,
                    $profile,
                    $dayType,
                    $companyId,
                    $companyName,
                    'company',
                    'company',
                    $companyName,
                );

                $directorateIds = $profileSchedules
                    ->filter(
                        fn (RegularWorkSchedule $schedule): bool => $schedule->directorate_id !== null
                            && $schedule->department_id === null,
                    )
                    ->pluck('directorate_id')
                    ->unique();

                foreach ($directorateIds as $directorateId) {
                    $allowed = $profileSchedules->filter(
                        fn (RegularWorkSchedule $schedule): bool => $schedule->department_id === null
                            && (
                                $schedule->directorate_id === null
                                    || (int) $schedule->directorate_id === (int) $directorateId
                            ),
                    );
                    $winners = $this->winners(
                        $allowed,
                        $profile,
                        $dayType,
                    );

                    if (! $this->hasSpecificWinner($winners, 'directorate_id', (int) $directorateId)) {
                        continue;
                    }

                    $this->appendScopeRows(
                        $rows,
                        $allowed,
                        $profile,
                        $dayType,
                        $companyId,
                        $companyName,
                        'directorate',
                        'directorate:'.$directorateId,
                        (string) ($directorateNames[$directorateId] ?? 'Direktori'),
                        (int) $directorateId,
                    );
                }

                $departmentGroups = $profileSchedules
                    ->filter(fn (RegularWorkSchedule $schedule): bool => $schedule->department_id !== null)
                    ->groupBy('department_id');

                foreach ($departmentGroups as $departmentId => $departmentCandidates) {
                    $directorateId = $departmentCandidates
                        ->pluck('directorate_id')
                        ->filter()
                        ->first();
                    $allowed = $profileSchedules->filter(
                        fn (RegularWorkSchedule $schedule): bool => (
                            $schedule->directorate_id === null
                            || (int) $schedule->directorate_id === (int) $directorateId
                        ) && (
                            $schedule->department_id === null
                            || (int) $schedule->department_id === (int) $departmentId
                        ),
                    );
                    $winners = $this->winners(
                        $allowed,
                        $profile,
                        $dayType,
                    );

                    if (! $this->hasSpecificWinner($winners, 'department_id', (int) $departmentId)) {
                        continue;
                    }

                    $this->appendScopeRows(
                        $rows,
                        $allowed,
                        $profile,
                        $dayType,
                        $companyId,
                        $companyName,
                        'department',
                        'department:'.$departmentId,
                        (string) ($departmentNames[$departmentId] ?? 'Department'),
                        $directorateId !== null ? (int) $directorateId : null,
                        (int) $departmentId,
                    );
                }
            }
        }

        if ($global) {
            $rows = $this->consolidateGlobalCompanyRows($rows);
        }

        if ($calendarOverride !== null) {
            $rows = $this->overlaySavedOverride(
                $rows,
                $calendarOverride,
                $companyIds,
                $dayType,
                $companyNames->all(),
                $departmentNames->all(),
                $global,
            );
        }

        usort($rows, fn (array $left, array $right): int => [
            $left['company_id'],
            array_search($left['schedule_profile'], array_keys(SpecialWorkSchedule::PROFILES), true),
            $left['scope_type'] === 'department' ? 3 : ($left['scope_type'] === 'directorate' ? 2 : 1),
            $left['scope_key'],
            $left['shift'] === 'day' ? 0 : 1,
        ] <=> [
            $right['company_id'],
            array_search($right['schedule_profile'], array_keys(SpecialWorkSchedule::PROFILES), true),
            $right['scope_type'] === 'department' ? 3 : ($right['scope_type'] === 'directorate' ? 2 : 1),
            $right['scope_key'],
            $right['shift'] === 'day' ? 0 : 1,
        ]);

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function consolidateGlobalCompanyRows(array $rows): array
    {
        $groupedCompanyRows = collect($rows)
            ->where('scope_type', 'company')
            ->groupBy(
                fn (array $row): string => $row['schedule_profile'].'|'.$row['shift'],
            );
        $consolidated = [];

        foreach ($groupedCompanyRows as $companyRows) {
            $variations = $companyRows->values();
            $uniqueSchedules = $variations
                ->map(fn (array $row): string => json_encode(
                    $this->scheduleComparisonValues($row),
                ))
                ->unique()
                ->count();
            $representative = $variations->first();
            $representative['company_id'] = null;
            $representative['company_name'] = 'Semua company';
            $representative['scope_label'] = 'Semua company';
            $representative['has_company_variations'] = $uniqueSchedules > 1;
            $representative['company_variations'] = $uniqueSchedules > 1
                ? $variations->map(fn (array $row): array => [
                    'company_id' => $row['company_id'],
                    'company_name' => $row['company_name'],
                    ...$this->scheduleComparisonValues($row),
                ])->all()
                : [];
            $consolidated[] = $representative;
        }

        foreach ($rows as $row) {
            if ($row['scope_type'] === 'company') {
                continue;
            }

            $row['has_company_variations'] = false;
            $row['company_variations'] = [];
            $consolidated[] = $row;
        }

        return $consolidated;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function scheduleComparisonValues(array $row): array
    {
        return [
            'check_in' => $row['check_in'],
            'check_out' => $row['check_out'],
            'check_out_day_offset' => (int) $row['check_out_day_offset'],
            'standard_work_hours' => (float) $row['standard_work_hours'],
            'expected_punch_count' => (int) $row['expected_punch_count'],
            'overtime_starts_at' => $row['overtime_starts_at'],
            'overtime_ends_at' => $row['overtime_ends_at'],
            'notes' => $row['notes'],
            'breaks' => collect($row['breaks'])
                ->map(fn (array $break): array => [
                    'break_out' => $break['break_out'],
                    'break_in' => $break['break_in'],
                    'break_out_day_offset' => (int) $break['break_out_day_offset'],
                    'break_in_day_offset' => (int) $break['break_in_day_offset'],
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, RegularWorkSchedule>  $candidates
     */
    private function appendScopeRows(
        array &$rows,
        Collection $candidates,
        string $profile,
        string $dayType,
        int $companyId,
        string $companyName,
        string $scopeType,
        string $scopeKey,
        string $scopeLabel,
        ?int $directorateId = null,
        ?int $departmentId = null,
    ): void {
        foreach (['day', 'night'] as $shift) {
            $schedule = $this->bestSchedule(
                $candidates,
                $profile,
                $dayType,
                $shift,
            );

            if ($schedule === null) {
                $fallback = data_get(
                    config('attendance.profiles'),
                    "{$profile}.days.{$dayType}.{$shift}",
                );

                if (! is_array($fallback)) {
                    continue;
                }

                $base = [
                    'check_in' => $fallback['check_in'],
                    'check_out' => $fallback['check_out'],
                    'check_out_day_offset' => (int) ($fallback['check_out_day_offset'] ?? 0),
                    'standard_work_hours' => (float) ($fallback['standard_hours'] ?? 8),
                    'expected_punch_count' => (int) data_get(
                        config('attendance.profiles'),
                        "{$profile}.expected_punch_count",
                        4,
                    ),
                    'overtime_starts_at' => null,
                    'overtime_ends_at' => null,
                    'notes' => null,
                    'breaks' => collect($fallback['break_rules'] ?? [])
                        ->filter(fn (mixed $break): bool => is_array($break)
                            && isset($break['out'], $break['in']))
                        ->map(fn (array $break): array => [
                            'break_out' => $break['out'],
                            'break_in' => $break['in'],
                            'break_out_day_offset' => (int) ($break['out_day_offset'] ?? 0),
                            'break_in_day_offset' => (int) ($break['in_day_offset'] ?? 0),
                        ])
                        ->values()
                        ->all(),
                ];
            } else {
                $base = [
                    'check_in' => substr((string) $schedule->check_in, 0, 5),
                    'check_out' => substr((string) $schedule->check_out, 0, 5),
                    'check_out_day_offset' => $schedule->check_out_day_offset,
                    'standard_work_hours' => (float) $schedule->standard_work_hours,
                    'expected_punch_count' => $schedule->expected_punch_count,
                    'overtime_starts_at' => $schedule->overtime_starts_at
                        ? substr((string) $schedule->overtime_starts_at, 0, 5)
                        : null,
                    'overtime_ends_at' => $schedule->overtime_ends_at
                        ? substr((string) $schedule->overtime_ends_at, 0, 5)
                        : null,
                    'notes' => $schedule->notes,
                    'breaks' => $schedule->breaks->map(fn ($break): array => [
                        'break_out' => substr((string) $break->break_out, 0, 5),
                        'break_in' => substr((string) $break->break_in, 0, 5),
                        'break_out_day_offset' => $break->break_out_day_offset,
                        'break_in_day_offset' => $break->break_in_day_offset,
                    ])->values()->all(),
                ];
            }

            $rows[] = [
                'company_id' => $companyId,
                'company_name' => $companyName,
                'schedule_profile' => $profile,
                'schedule_profile_label' => SpecialWorkSchedule::PROFILES[$profile] ?? $profile,
                'scope_type' => $scopeType,
                'scope_key' => $scopeKey,
                'scope_label' => $scopeLabel,
                'directorate_id' => $scopeType === 'directorate' ? $directorateId : null,
                'department_id' => $scopeType === 'department' ? $departmentId : null,
                'shift' => $shift,
                'shift_label' => SpecialWorkSchedule::SHIFTS[$shift] ?? $shift,
                ...$base,
                'is_override' => false,
                'has_company_variations' => false,
                'company_variations' => [],
            ];
        }
    }

    /**
     * @param  Collection<int, RegularWorkSchedule>  $candidates
     */
    private function bestSchedule(
        Collection $candidates,
        string $profile,
        string $dayType,
        string $shift,
    ): ?RegularWorkSchedule {
        return $candidates
            ->filter(function (RegularWorkSchedule $schedule) use ($shift): bool {
                return $schedule->shift === null || $schedule->shift === $shift;
            })
            ->sort(function (RegularWorkSchedule $left, RegularWorkSchedule $right) use (
                $profile,
                $dayType,
                $shift,
            ): int {
                return $this->rank($right, $profile, $dayType, $shift)
                    <=> $this->rank($left, $profile, $dayType, $shift);
            })
            ->first();
    }

    /**
     * @param  Collection<int, RegularWorkSchedule>  $candidates
     * @return array<string, RegularWorkSchedule|null>
     */
    private function winners(
        Collection $candidates,
        string $profile,
        string $dayType,
    ): array {
        return collect(['day', 'night'])
            ->mapWithKeys(fn (string $shift): array => [
                $shift => $this->bestSchedule(
                    $candidates,
                    $profile,
                    $dayType,
                    $shift,
                ),
            ])
            ->all();
    }

    /**
     * @param  array<string, RegularWorkSchedule|null>  $winners
     */
    private function hasSpecificWinner(
        array $winners,
        string $column,
        int $value,
    ): bool {
        foreach ($winners as $winner) {
            if ($winner !== null && (int) $winner->{$column} === $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, int>
     */
    private function rank(
        RegularWorkSchedule $schedule,
        string $profile,
        string $dayType,
        string $shift,
    ): array {
        return [
            ($schedule->company_id !== null ? 1 : 0)
                + ($schedule->directorate_id !== null ? 1 : 0)
                + ($schedule->department_id !== null ? 1 : 0),
            $schedule->schedule_profile === $profile ? 1 : 0,
            $schedule->day_type === $dayType ? 1 : 0,
            $schedule->shift === $shift ? 1 : 0,
            $schedule->starts_on->getTimestamp(),
            $schedule->id,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<int>  $companyIds
     * @param  array<int, string>  $companyNames
     * @param  array<int, string>  $departmentNames
     * @return list<array<string, mixed>>
     */
    private function overlaySavedOverride(
        array $rows,
        CalendarOverride $calendarOverride,
        array $companyIds,
        string $dayType,
        array $companyNames,
        array $departmentNames,
        bool $global,
    ): array {
        if (
            (
                $global
                    ? $calendarOverride->company_id !== null
                    : ! in_array((int) $calendarOverride->company_id, $companyIds, true)
            )
            || $calendarOverride->schedule_day_type !== $dayType
        ) {
            return $rows;
        }

        $calendarOverride->loadMissing('workSchedules.breaks');
        $savedDirectorateNames = Directorate::query()
            ->whereIn(
                'id',
                $calendarOverride->workSchedules->pluck('directorate_id')->filter()->unique(),
            )
            ->pluck('name', 'id')
            ->all();
        $savedDepartmentNames = Department::query()
            ->whereIn(
                'id',
                $calendarOverride->workSchedules->pluck('department_id')->filter()->unique(),
            )
            ->pluck('name', 'id')
            ->all();
        $indexed = collect($rows)->keyBy(
            fn (array $row): string => $this->previewRowKey($row),
        );

        foreach ($calendarOverride->workSchedules as $workSchedule) {
            $rowCompanyId = $workSchedule->company_id !== null
                ? (int) $workSchedule->company_id
                : null;
            $companyName = $rowCompanyId === null
                ? 'Semua company'
                : (string) ($companyNames[$rowCompanyId] ?? 'Company');
            $scopeLabel = match ($workSchedule->scope_type) {
                'directorate' => (string) (
                    $savedDirectorateNames[$workSchedule->directorate_id] ?? 'Direktori'
                ),
                'department' => (string) (
                    $savedDepartmentNames[$workSchedule->department_id]
                        ?? $departmentNames[$workSchedule->department_id]
                        ?? 'Department'
                ),
                default => $rowCompanyId === null ? 'Semua company' : $companyName,
            };
            $row = $this->savedRow(
                $workSchedule,
                $rowCompanyId,
                $companyName,
                $scopeLabel,
            );
            $indexed->put(
                $this->previewRowKey($row),
                $row,
            );
        }

        return $indexed->values()->all();
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function previewRowKey(array $row): string
    {
        return implode(':', [
            $row['company_id'] ?? 'all',
            $row['schedule_profile'],
            $row['scope_key'],
            $row['shift'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function savedRow(
        CalendarOverrideWorkSchedule $workSchedule,
        ?int $companyId,
        string $companyName,
        string $scopeLabel,
    ): array {
        return [
            'company_id' => $companyId,
            'company_name' => $companyName,
            'schedule_profile' => $workSchedule->schedule_profile,
            'schedule_profile_label' => SpecialWorkSchedule::PROFILES[$workSchedule->schedule_profile]
                ?? $workSchedule->schedule_profile,
            'scope_type' => $workSchedule->scope_type,
            'scope_key' => $workSchedule->scope_key,
            'scope_label' => $scopeLabel,
            'directorate_id' => $workSchedule->directorate_id,
            'department_id' => $workSchedule->department_id,
            'shift' => $workSchedule->shift,
            'shift_label' => SpecialWorkSchedule::SHIFTS[$workSchedule->shift] ?? $workSchedule->shift,
            'check_in' => substr((string) $workSchedule->check_in, 0, 5),
            'check_out' => substr((string) $workSchedule->check_out, 0, 5),
            'check_out_day_offset' => $workSchedule->check_out_day_offset,
            'standard_work_hours' => (float) $workSchedule->standard_work_hours,
            'expected_punch_count' => $workSchedule->expected_punch_count,
            'overtime_starts_at' => $workSchedule->overtime_starts_at
                ? substr((string) $workSchedule->overtime_starts_at, 0, 5)
                : null,
            'overtime_ends_at' => $workSchedule->overtime_ends_at
                ? substr((string) $workSchedule->overtime_ends_at, 0, 5)
                : null,
            'notes' => $workSchedule->notes,
            'breaks' => $workSchedule->breaks->map(fn ($break): array => [
                'break_out' => substr((string) $break->break_out, 0, 5),
                'break_in' => substr((string) $break->break_in, 0, 5),
                'break_out_day_offset' => $break->break_out_day_offset,
                'break_in_day_offset' => $break->break_in_day_offset,
            ])->values()->all(),
            'is_override' => true,
            'has_company_variations' => false,
            'company_variations' => [],
        ];
    }
}
