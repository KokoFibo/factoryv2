<?php

namespace App\Support\CalendarSync;

use App\Models\CalendarOverride;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Support\Attendance\AttendanceCalendarRecalculator;
use App\Support\Attendance\CalendarOverrideWorkScheduleSynchronizer;
use App\Support\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class CalendarOverrideSyncService
{
    public function __construct(
        private readonly CalendarTenantConnectionRegistry $tenants,
        private readonly CalendarOverrideWorkScheduleSynchronizer $workScheduleSynchronizer,
        private readonly AttendanceCalendarRecalculator $calendarRecalculator,
    ) {}

    /**
     * @param  list<string>  $targetTenants
     * @return list<array<string, mixed>>
     */
    public function sync(
        CalendarOverride $sourceOverride,
        array $targetTenants,
        int $recordedBy,
    ): array {
        $sourceOverride->loadMissing([
            'company',
            'directorate',
            'department',
            'workSchedules.breaks',
        ]);
        $sourceCompanyNames = $this->sourceCompanyNames($sourceOverride);
        $sourceDirectorateNames = Directorate::query()
            ->whereIn(
                'id',
                $sourceOverride->workSchedules->pluck('directorate_id')->filter()->unique(),
            )
            ->pluck('name', 'id')
            ->all();
        $sourceDepartmentNames = Department::query()
            ->whereIn(
                'id',
                $sourceOverride->workSchedules->pluck('department_id')->filter()->unique(),
            )
            ->pluck('name', 'id')
            ->all();
        $syncUuid = $sourceOverride->sync_uuid ?: (string) Str::uuid();
        $preparedTargets = [];
        $highestRevision = (int) $sourceOverride->sync_revision;

        foreach (array_values(array_unique($targetTenants)) as $targetTenant) {
            $connection = $this->tenants->connection($targetTenant);
            $connectionName = $this->tenants->connectionName($targetTenant);
            $targetRevision = (int) $connection
                ->table('calendar_overrides')
                ->where('sync_uuid', $syncUuid)
                ->max('sync_revision');
            $highestRevision = max($highestRevision, $targetRevision);
            $preparedTargets[] = [
                'tenant' => $targetTenant,
                'connection' => $connection,
                'connection_name' => $connectionName,
            ];
        }

        $newRevision = $highestRevision + 1;
        $sourceOverride->forceFill([
            'sync_uuid' => $syncUuid,
            'sync_revision' => $newRevision,
            'synced_from_tenant' => $this->tenants->currentTenantCode(),
            'last_synced_at' => now(),
        ])->save();

        $results = [];

        foreach ($preparedTargets as $target) {
            try {
                $targetOverride = $this->applyToTarget(
                    $sourceOverride,
                    $target['connection'],
                    $target['connection_name'],
                    $target['tenant'],
                    $syncUuid,
                    $newRevision,
                    $recordedBy,
                    $sourceCompanyNames,
                    $sourceDirectorateNames,
                    $sourceDepartmentNames,
                );
                $results[] = [
                    'tenant' => $target['tenant'],
                    'label' => (string) config(
                        "employee_migrations.destinations.{$target['tenant']}.label",
                        $target['tenant'],
                    ),
                    'status' => 'synced',
                    'revision' => $newRevision,
                    'target_calendar_override_id' => $targetOverride->id,
                    'message' => null,
                ];
            } catch (Throwable $exception) {
                report($exception);
                $results[] = [
                    'tenant' => $target['tenant'],
                    'label' => (string) config(
                        "employee_migrations.destinations.{$target['tenant']}.label",
                        $target['tenant'],
                    ),
                    'status' => 'failed',
                    'revision' => $newRevision,
                    'target_calendar_override_id' => null,
                    'message' => $exception->getMessage(),
                ];
            }
        }

        return $results;
    }

    private function applyToTarget(
        CalendarOverride $sourceOverride,
        Connection $targetConnection,
        string $targetConnectionName,
        string $targetTenant,
        string $syncUuid,
        int $revision,
        int $recordedBy,
        array $sourceCompanyNames,
        array $sourceDirectorateNames,
        array $sourceDepartmentNames,
    ): CalendarOverride {
        return $targetConnection->transaction(function () use (
            $sourceOverride,
            $targetConnection,
            $targetConnectionName,
            $targetTenant,
            $syncUuid,
            $revision,
            $recordedBy,
            $sourceCompanyNames,
            $sourceDirectorateNames,
            $sourceDepartmentNames,
        ): CalendarOverride {
            $previousConnection = DB::getDefaultConnection();
            $previousTenantCode = config('payroll.tenant_code');
            $previousTenantContext = app(TenantContext::class);
            DB::setDefaultConnection($targetConnectionName);
            config()->set('payroll.tenant_code', $targetTenant);
            app()->instance(TenantContext::class, new TenantContext);

            try {
                $targetCompanyId = $this->mapCompanyId(
                    $targetConnection,
                    $sourceOverride->company_id,
                    $sourceCompanyNames,
                );
                $targetDirectorateId = $this->mapNamedScopeId(
                    $targetConnection,
                    'directorates',
                    $sourceOverride->directorate?->name,
                    'Directorate',
                );
                $targetDepartmentId = $this->mapNamedScopeId(
                    $targetConnection,
                    'departments',
                    $sourceOverride->department?->name,
                    'Department',
                );
                $calendarDate = $sourceOverride->calendar_date->toDateString();
                $targetOverride = CalendarOverride::query()
                    ->where('sync_uuid', $syncUuid)
                    ->first();

                if ($targetOverride === null) {
                    $targetOverride = CalendarOverride::query()
                        ->where('company_id', $targetCompanyId)
                        ->where('directorate_id', $targetDirectorateId)
                        ->where('department_id', $targetDepartmentId)
                        ->whereDate('calendar_date', $calendarDate)
                        ->first();
                }

                if ($targetOverride === null) {
                    $targetOverride = new CalendarOverride;
                }

                $targetOverride->fill([
                    'company_id' => $targetCompanyId,
                    'directorate_id' => $targetDirectorateId,
                    'department_id' => $targetDepartmentId,
                    'calendar_date' => $calendarDate,
                    'name' => $sourceOverride->name,
                    'is_holiday_pay' => $sourceOverride->is_holiday_pay,
                    'schedule_day_type' => $sourceOverride->schedule_day_type,
                    'notes' => $sourceOverride->notes,
                    'sync_uuid' => $syncUuid,
                    'sync_revision' => $revision,
                    'synced_from_tenant' => $this->tenants->currentTenantCode(),
                    'last_synced_at' => now(),
                ]);
                $targetOverride->save();
                $this->workScheduleSynchronizer->sync(
                    $targetOverride,
                    $this->mappedWorkSchedules(
                        $sourceOverride,
                        $targetConnection,
                        $sourceCompanyNames,
                        $sourceDirectorateNames,
                        $sourceDepartmentNames,
                    ),
                );
                $this->calendarRecalculator->recalculateDateRange(
                    CarbonImmutable::parse($calendarDate),
                    CarbonImmutable::parse($calendarDate),
                    $targetOverride->company_id === null
                        ? null
                        : [(int) $targetOverride->company_id],
                    $recordedBy,
                );

                return $targetOverride;
            } finally {
                DB::setDefaultConnection($previousConnection);
                config()->set('payroll.tenant_code', $previousTenantCode);
                app()->instance(TenantContext::class, $previousTenantContext);
            }
        }, 1);
    }

    /**
     * @return array<int, string>
     */
    private function sourceCompanyNames(CalendarOverride $sourceOverride): array
    {
        $companyIds = collect([$sourceOverride->company_id])
            ->merge($sourceOverride->workSchedules->pluck('company_id'))
            ->filter()
            ->unique()
            ->values();

        return Company::query()
            ->whereIn('id', $companyIds)
            ->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int|string $id): array => [(int) $id => $name])
            ->all();
    }

    /**
     * @param  array<int, string>  $sourceCompanyNames
     */
    private function mapCompanyId(
        Connection $targetConnection,
        ?int $sourceCompanyId,
        array $sourceCompanyNames,
    ): ?int {
        if ($sourceCompanyId === null) {
            return null;
        }

        $companyName = $sourceCompanyNames[(int) $sourceCompanyId] ?? null;

        if ($companyName === null) {
            throw new RuntimeException('Company sumber tidak memiliki nama untuk dipetakan.');
        }

        $targetId = $targetConnection
            ->table('companies')
            ->where('name', $companyName)
            ->orderBy('id')
            ->value('id');

        if ($targetId === null) {
            throw new RuntimeException("Company tujuan dengan nama {$companyName} tidak ditemukan.");
        }

        return (int) $targetId;
    }

    private function mapNamedScopeId(
        Connection $targetConnection,
        string $table,
        ?string $name,
        string $label,
    ): ?int {
        if ($name === null || trim($name) === '') {
            return null;
        }

        $targetId = $targetConnection
            ->table($table)
            ->where('name', $name)
            ->orderBy('id')
            ->value('id');

        if ($targetId === null) {
            throw new RuntimeException("{$label} tujuan dengan nama {$name} tidak ditemukan.");
        }

        return (int) $targetId;
    }

    /**
     * @param  array<int, string>  $sourceCompanyNames
     * @return list<array<string, mixed>>
     */
    private function mappedWorkSchedules(
        CalendarOverride $sourceOverride,
        Connection $targetConnection,
        array $sourceCompanyNames,
        array $sourceDirectorateNames,
        array $sourceDepartmentNames,
    ): array {
        return $sourceOverride->workSchedules->map(function ($schedule) use (
            $sourceOverride,
            $targetConnection,
            $sourceCompanyNames,
            $sourceDirectorateNames,
            $sourceDepartmentNames,
        ): array {
            $targetCompanyId = $sourceOverride->company_id !== null
                ? $this->mapCompanyId(
                    $targetConnection,
                    $sourceOverride->company_id,
                    $sourceCompanyNames,
                )
                : ($schedule->company_id === null
                    ? null
                    : $this->mapCompanyId(
                        $targetConnection,
                        $schedule->company_id,
                        $sourceCompanyNames,
                    ));
            $targetDirectorateId = $schedule->directorate_id === null
                ? null
                : $this->mapNamedScopeId(
                    $targetConnection,
                    'directorates',
                    $sourceDirectorateNames[$schedule->directorate_id] ?? null,
                    'Directorate',
                );
            $targetDepartmentId = $schedule->department_id === null
                ? null
                : $this->mapNamedScopeId(
                    $targetConnection,
                    'departments',
                    $sourceDepartmentNames[$schedule->department_id] ?? null,
                    'Department',
                );

            return [
                'company_id' => $targetCompanyId,
                'schedule_profile' => $schedule->schedule_profile,
                'scope_type' => $schedule->scope_type,
                'directorate_id' => $targetDirectorateId,
                'department_id' => $targetDepartmentId,
                'shift' => $schedule->shift,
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
        })->values()->all();
    }
}
