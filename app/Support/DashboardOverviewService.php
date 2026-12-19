<?php

namespace App\Support;

use App\Enums\KaryawanStatus;
use App\Models\AttendanceRecord;
use App\Models\Karyawan;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardOverviewService
{
    public function __construct(
        private readonly DashboardMetricsService $metrics,
        private readonly DashboardPeriods $periods,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @return array{
     *     stats: array<string, int>,
     *     educationStats: array{total: int, items: list<array<string, mixed>>},
     *     employeeHighlights: array<string, mixed>,
     *     dashboardMonth: array{value: string, label: string},
     *     today: string
     * }
     */
    public function overview(Request $request): array
    {
        $month = $this->periods->selectedMonth($request);
        $employeeContext = $this->periods->employeeMonth($request);
        $canManagePayroll = $request->user()->can('manage-payroll');
        $scope = $this->scope();
        $stats = $canManagePayroll
            ? Cache::remember(
                "dashboard:overview:stats:{$scope}:".today()->toDateString(),
                now()->addSeconds(45),
                fn (): array => $this->stats(),
            )
            : $this->emptyStats();
        $education = $canManagePayroll
            ? Cache::remember(
                "dashboard:overview:education:{$scope}",
                now()->addMinutes(5),
                fn (): array => $this->metrics->educationDistribution(),
            )
            : ['total' => 0, 'items' => []];

        return [
            'stats' => $stats,
            'educationStats' => $education,
            'employeeHighlights' => $canManagePayroll
                ? $this->monthlyEmployeesForContext($employeeContext)
                : $this->emptyMonthlyEmployees($employeeContext),
            'dashboardMonth' => [
                'value' => $month->format('Y-m'),
                'label' => $month->locale('id')->translatedFormat('F Y'),
            ],
            'today' => now()->locale('id')->translatedFormat('d M Y'),
        ];
    }

    /**
     * @param  array{month: CarbonImmutable, options: list<array{value: string, label: string}>}  $context
     * @return array<string, mixed>
     */
    private function emptyMonthlyEmployees(array $context): array
    {
        $month = $context['month'];

        return [
            'month' => [
                'value' => $month->format('Y-m'),
                'label' => $month->locale('id')->translatedFormat('F Y'),
            ],
            'month_options' => $context['options'],
            'birthdays' => [],
            'new_employees' => [],
            'resigned_employees' => [],
            'blacklisted_employees' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function monthlyEmployees(Request $request): array
    {
        return $this->monthlyEmployeesForContext($this->periods->employeeMonth($request));
    }

    /**
     * @param  array{month: CarbonImmutable, options: list<array{value: string, label: string}>}  $context
     * @return array<string, mixed>
     */
    private function monthlyEmployeesForContext(array $context): array
    {
        $month = $context['month'];
        $scope = $this->scope();
        $monthly = Cache::remember(
            "dashboard:overview:monthly:v2:{$scope}:{$month->format('Y-m')}",
            now()->addMinutes(2),
            fn (): array => $this->metrics->monthlyEmployeeHighlights($month),
        );

        return [
            'month' => [
                'value' => $month->format('Y-m'),
                'label' => $month->locale('id')->translatedFormat('F Y'),
            ],
            'month_options' => $context['options'],
            ...$monthly,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function stats(): array
    {
        $activeStatuses = KaryawanStatus::valuesForFilter('active');
        $employeeCounts = Karyawan::query()
            ->selectRaw(
                'COUNT(*) as employees, '
                .'SUM(CASE WHEN status_karyawan IN (?, ?) THEN 1 ELSE 0 END) as active_employees, '
                .'SUM(CASE WHEN status_karyawan = ? THEN 1 ELSE 0 END) as resigned_employees, '
                .'SUM(CASE WHEN status_karyawan = ? THEN 1 ELSE 0 END) as blacklisted_employees',
                [
                    $activeStatuses[0],
                    $activeStatuses[1],
                    KaryawanStatus::Resigned->value,
                    KaryawanStatus::Blacklist->value,
                ],
            )
            ->first();
        $attendanceCounts = AttendanceRecord::query()
            ->whereDate('attendance_date', today())
            ->selectRaw(
                "SUM(CASE WHEN status IN ('present', 'late', 'remote') THEN 1 ELSE 0 END) as attendance_today, "
                ."SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as late_today",
            )
            ->first();

        return [
            'employees' => (int) ($employeeCounts?->employees ?? 0),
            'activeEmployees' => (int) ($employeeCounts?->active_employees ?? 0),
            'resignedEmployees' => (int) ($employeeCounts?->resigned_employees ?? 0),
            'blacklistedEmployees' => (int) ($employeeCounts?->blacklisted_employees ?? 0),
            'attendanceToday' => (int) ($attendanceCounts?->attendance_today ?? 0),
            'attendanceLateToday' => (int) ($attendanceCounts?->late_today ?? 0),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function emptyStats(): array
    {
        return [
            'employees' => 0,
            'activeEmployees' => 0,
            'resignedEmployees' => 0,
            'blacklistedEmployees' => 0,
            'attendanceToday' => 0,
            'attendanceLateToday' => 0,
        ];
    }

    private function scope(): string
    {
        return $this->tenant->tenantCode() ?? 'all';
    }
}
