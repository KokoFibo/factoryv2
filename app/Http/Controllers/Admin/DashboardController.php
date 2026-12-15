<?php

namespace App\Http\Controllers\Admin;

use App\Enums\KaryawanStatus;
use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\Karyawan;
use App\Models\PayrollPeriod;
use App\Support\DashboardMetricsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        DashboardMetricsService $metrics,
    ): Response {
        $canManagePayroll = $request->user()->can('manage-payroll');
        $month = $this->selectedMonth($request);
        $turnoverPeriod = $this->selectedTurnoverPeriod($request, $month);

        $stats = [
            'employees' => 0,
            'activeEmployees' => 0,
            'departments' => 0,
            'directorates' => 0,
            'payrollTotal' => 0,
            'attendanceToday' => 0,
            'attendanceLateToday' => 0,
            'payrollPeriods' => 0,
            'latestPayrollNet' => 0,
            'halfDayEmployees' => 0,
            'halfDayRecords' => 0,
        ];
        $recentPayrollPeriods = [];
        $education = [
            'total' => 0,
            'items' => [],
        ];
        $turnover = [
            'items' => [],
            'totals' => [
                'opening' => 0,
                'joined' => 0,
                'left' => 0,
                'closing' => 0,
                'turnover_rate' => 0.0,
            ],
        ];
        $halfDayAttendance = [
            'record_count' => 0,
            'employee_count' => 0,
            'records' => [],
        ];
        if ($canManagePayroll) {
            $education = $metrics->educationDistribution();
            $turnover = $metrics->turnoverByCompany(
                $turnoverPeriod['start'],
                $turnoverPeriod['end'],
            );
            $halfDayAttendance = $metrics->halfDayAttendance($month);
            $stats = [
                'employees' => Karyawan::query()->count(),
                'activeEmployees' => Karyawan::query()
                    ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
                    ->count(),
                'departments' => Department::query()->count(),
                'directorates' => Directorate::query()->count(),
                'payrollTotal' => (int) Karyawan::query()
                    ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
                    ->sum('gaji_pokok'),
                'attendanceToday' => AttendanceRecord::query()
                    ->whereDate('attendance_date', today())
                    ->whereIn('status', ['present', 'late', 'remote'])
                    ->count(),
                'attendanceLateToday' => AttendanceRecord::query()
                    ->whereDate('attendance_date', today())
                    ->where('status', 'late')
                    ->count(),
                'payrollPeriods' => PayrollPeriod::query()->count(),
                'latestPayrollNet' => (int) (PayrollPeriod::query()
                    ->whereIn('status', ['processed', 'paid'])
                    ->latest('pay_date')
                    ->value('total_net') ?? 0),
                'halfDayEmployees' => $halfDayAttendance['employee_count'],
                'halfDayRecords' => $halfDayAttendance['record_count'],
            ];
            $recentPayrollPeriods = PayrollPeriod::query()
                ->latest('start_date')
                ->limit(5)
                ->get(['id', 'name', 'status', 'pay_date', 'total_net'])
                ->map(fn (PayrollPeriod $period): array => [
                    'id' => $period->id,
                    'name' => $period->name,
                    'status' => $period->status,
                    'pay_date' => $period->pay_date->format('d/m/Y'),
                    'total_net' => $period->total_net,
                ])
                ->all();
        }

        return Inertia::render('Dashboard', [
            'stats' => $stats,
            'recentPayrollPeriods' => $recentPayrollPeriods,
            'today' => now()->locale('id')->translatedFormat('d M Y'),
            'dashboardMonth' => [
                'value' => $month->format('Y-m'),
                'label' => $month->locale('id')->translatedFormat('F Y'),
            ],
            'turnoverPeriod' => [
                'mode' => $turnoverPeriod['mode'],
                'year' => $turnoverPeriod['year'],
                'month' => $turnoverPeriod['month'],
                'label' => $turnoverPeriod['label'],
            ],
            'educationStats' => $education,
            'turnoverByCompany' => $turnover,
            'halfDayAttendance' => $halfDayAttendance,
            'permissions' => [
                'superAdmin' => $request->user()->can('access-super-admin-dashboard'),
                'managePayroll' => $canManagePayroll,
                'developer' => $request->user()->can('access-developer-settings'),
            ],
        ]);
    }

    private function selectedMonth(Request $request): CarbonImmutable
    {
        $value = trim((string) $request->query('month', ''));

        if ($value !== '') {
            try {
                $month = CarbonImmutable::createFromFormat('!Y-m', $value);

                if ($month !== false && $month->format('Y-m') === $value) {
                    return $month->startOfMonth();
                }
            } catch (Throwable) {
                //
            }
        }

        return CarbonImmutable::now()->startOfMonth();
    }

    /**
     * @return array{
     *     mode: string,
     *     year: int,
     *     month: int|null,
     *     label: string,
     *     start: CarbonImmutable,
     *     end: CarbonImmutable
     * }
     */
    private function selectedTurnoverPeriod(
        Request $request,
        CarbonImmutable $selectedMonth,
    ): array {
        $mode = $request->query('turnover_period') === 'monthly'
            ? 'monthly'
            : 'yearly';
        $year = (int) $request->query('year', $selectedMonth->year);

        if ($year < 1900 || $year > 2200) {
            $year = $selectedMonth->year;
        }

        if ($mode === 'monthly') {
            $start = CarbonImmutable::create(
                $year,
                $selectedMonth->month,
                1,
            )->startOfMonth();
            $end = $start->endOfMonth();

            return [
                'mode' => $mode,
                'year' => $start->year,
                'month' => $start->month,
                'label' => $start->locale('id')->translatedFormat('F Y'),
                'start' => $start,
                'end' => $end,
            ];
        }

        $start = CarbonImmutable::create($year, 1, 1)->startOfYear();

        return [
            'mode' => 'yearly',
            'year' => $start->year,
            'month' => null,
            'label' => 'Tahun '.$start->year,
            'start' => $start,
            'end' => $start->endOfYear(),
        ];
    }
}
