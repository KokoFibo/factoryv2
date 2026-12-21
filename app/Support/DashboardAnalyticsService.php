<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardAnalyticsService
{
    public function __construct(
        private readonly DashboardMetricsService $metrics,
        private readonly DashboardPeriods $periods,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @return array{turnoverByCompany: array<string, mixed>, turnoverPeriod: array<string, mixed>}
     */
    public function turnover(Request $request): array
    {
        $month = $this->periods->selectedMonth($request);
        $period = $this->periods->turnoverPeriod($request, $month);
        $scope = $this->scope();
        $turnover = Cache::remember(
            "dashboard:risk:turnover:{$scope}:{$period['start']->toDateString()}:{$period['end']->toDateString()}",
            now()->addMinutes(5),
            fn (): array => $this->metrics->turnoverByCompany($period['start'], $period['end']),
        );

        return [
            'turnoverByCompany' => $turnover,
            'turnoverPeriod' => [
                'mode' => $period['mode'],
                'year' => $period['year'],
                'month' => $period['month'],
                'label' => $period['label'],
            ],
        ];
    }

    /**
     * @return array{halfDayAttendance: array<string, mixed>, dashboardMonth: array{value: string, label: string}}
     */
    public function halfDay(Request $request): array
    {
        $month = $this->periods->selectedMonth($request);
        $scope = $this->scope();
        $attendance = Cache::remember(
            "dashboard:risk:half-day:{$scope}:{$month->format('Y-m')}",
            now()->addMinutes(5),
            fn (): array => $this->metrics->halfDayAttendance($month),
        );

        return [
            'halfDayAttendance' => $attendance,
            'dashboardMonth' => [
                'value' => $month->format('Y-m'),
                'label' => $month->locale('id')->translatedFormat('F Y'),
            ],
        ];
    }

    /**
     * @return array{absenceRisk: list<array<string, mixed>>}
     */
    public function absenceRisk(): array
    {
        return [
            'absenceRisk' => Cache::remember(
                $this->absenceRiskCacheKey(),
                now()->addMinutes(2),
                fn (): array => $this->metrics->absenceRisk(),
            ),
        ];
    }

    public function forgetAbsenceRisk(): void
    {
        Cache::forget($this->absenceRiskCacheKey());
    }

    /**
     * @return array{birthdayDistribution: array<string, mixed>}
     */
    public function birthdayDistribution(): array
    {
        $scope = $this->scope();

        return [
            'birthdayDistribution' => Cache::remember(
                "dashboard:risk:birthdays:{$scope}",
                now()->addMinutes(10),
                fn (): array => $this->metrics->birthdayDistribution(),
            ),
        ];
    }

    private function scope(): string
    {
        return $this->tenant->tenantCode() ?? 'all';
    }

    private function absenceRiskCacheKey(): string
    {
        return "dashboard:risk:absence:{$this->scope()}:".today()->toDateString();
    }
}
