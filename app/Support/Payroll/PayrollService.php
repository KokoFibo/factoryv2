<?php

namespace App\Support\Payroll;

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Models\AttendanceRecord;
use App\Models\Karyawan;
use App\Models\NationalHoliday;
use App\Models\PayrollAdjustmentApplication;
use App\Models\PayrollAttendanceExemption;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\Setting;
use App\Models\TaxTerRate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollService
{
    public function __construct(
        private readonly PayrollAdjustmentService $adjustments,
    ) {}

    /**
     * @param  array{name: string, start_date: string, end_date: string, pay_date: string, notes?: string|null}  $data
     */
    public function createPeriod(array $data, User $actor): PayrollPeriod
    {
        $overlapExists = PayrollPeriod::query()
            ->whereDate('start_date', '<=', $data['end_date'])
            ->whereDate('end_date', '>=', $data['start_date'])
            ->exists();

        if ($overlapExists) {
            throw ValidationException::withMessages([
                'start_date' => 'Rentang periode payroll bertabrakan dengan periode lain.',
            ]);
        }

        $activeEmployees = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->count();

        if ($activeEmployees === 0) {
            throw ValidationException::withMessages([
                'name' => 'Belum ada karyawan aktif. Lengkapi atau import data karyawan terlebih dahulu.',
            ]);
        }

        return DB::transaction(function () use ($data): PayrollPeriod {
            $period = PayrollPeriod::query()->create([
                ...$data,
                'period_month' => $data['period_month']
                    ?? substr($data['start_date'], 0, 7),
                'status' => 'draft',
                'processed_by' => null,
                'processed_at' => null,
            ]);

            $this->generateItems($period);

            return $period->refresh()->load('items.karyawan');
        });
    }

    public function markProcessed(PayrollPeriod $period, User $actor): PayrollPeriod
    {
        if ($period->status !== 'draft') {
            throw ValidationException::withMessages([
                'status' => 'Hanya periode draft yang dapat diproses.',
            ]);
        }

        $period->update([
            'status' => 'processed',
            'processed_by' => $actor->id,
            'processed_at' => now(),
        ]);

        return $period->refresh();
    }

    public function markPaid(PayrollPeriod $period): PayrollPeriod
    {
        if ($period->status !== 'processed') {
            throw ValidationException::withMessages([
                'status' => 'Periode harus diproses sebelum ditandai dibayar.',
            ]);
        }

        $period->update(['status' => 'paid']);

        return $period->refresh();
    }

    private function generateItems(PayrollPeriod $period): void
    {
        $totalGross = 0;
        $totalDeductions = 0;
        $totalNet = 0;
        $totalEmployerCost = 0;
        $totalCompanyCost = 0;
        $settings = $this->payrollSettings();
        $periodMonth = $period->period_month ?: $period->start_date->format('Y-m');
        $workDays = $this->standardWorkDays($period);
        $holidayDates = $this->holidayDates($period);

        Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->with([
                'company:id,name',
                'directorate:id,name',
                'department:id,name',
                'jabatan:id,name',
                'etnis:id,name',
            ])
            ->orderBy('nip')
            ->chunkById(500, function ($employees) use (
                $period,
                $periodMonth,
                $settings,
                $workDays,
                $holidayDates,
                &$totalGross,
                &$totalDeductions,
                &$totalNet,
                &$totalEmployerCost,
                &$totalCompanyCost,
            ): void {
                $employeeIds = $employees->pluck('id')->all();
                $adjustmentsByEmployee = $this->adjustments
                    ->eligibleForPeriod($employeeIds, $period);
                $attendanceByEmployee = AttendanceRecord::query()
                    ->whereIn('karyawan_id', $employeeIds)
                    ->whereBetween('attendance_date', [
                        $period->start_date->toDateString(),
                        $period->end_date->toDateString(),
                    ])
                    ->orderBy('attendance_date')
                    ->orderBy('id')
                    ->get()
                    ->groupBy('karyawan_id');
                $exemptionsByEmployee = PayrollAttendanceExemption::query()
                    ->whereIn('karyawan_id', $employeeIds)
                    ->coveringPeriod(
                        $period->start_date->toDateString(),
                        $period->end_date->toDateString(),
                    )
                    ->get()
                    ->keyBy('karyawan_id');
                $applications = [];
                $items = $employees->map(function (Karyawan $karyawan) use (
                    $period,
                    $periodMonth,
                    $settings,
                    $workDays,
                    $holidayDates,
                    $adjustmentsByEmployee,
                    $attendanceByEmployee,
                    $exemptionsByEmployee,
                    &$totalGross,
                    &$totalDeductions,
                    &$totalNet,
                    &$totalEmployerCost,
                    &$totalCompanyCost,
                    &$applications,
                ): array {
                    $employeeAdjustments = $adjustmentsByEmployee->get($karyawan->id, collect());
                    $scheduledBonus = $employeeAdjustments
                        ->where('type', 'bonus')
                        ->reject(fn ($adjustment): bool => mb_strtolower($adjustment->name) === 'thr')
                        ->sum('amount');
                    $scheduledDeduction = $employeeAdjustments
                        ->where('type', 'deduction')
                        ->sum('amount');
                    $scheduledThr = $employeeAdjustments
                        ->where('type', 'bonus')
                        ->filter(fn ($adjustment): bool => mb_strtolower($adjustment->name) === 'thr')
                        ->sum('amount');
                    $legacyThr = $employeeAdjustments
                        ->where('type', 'bonus')
                        ->contains(fn ($adjustment): bool => mb_strtolower($adjustment->name) === 'thr')
                        ? 0
                        : ($karyawan->thr_period === $periodMonth ? (int) ($karyawan->thr_amount ?? 0) : 0);
                    $item = $this->calculateItem(
                        $karyawan,
                        $period,
                        $attendanceByEmployee->get($karyawan->id, collect()),
                        $exemptionsByEmployee->get($karyawan->id),
                        $settings,
                        $workDays,
                        $holidayDates,
                        (int) $scheduledBonus,
                        (int) $scheduledThr + $legacyThr,
                        (int) $scheduledDeduction,
                    );
                    $totalGross += $item['gross_salary'];
                    $totalDeductions += $item['total_deductions'];
                    $totalNet += $item['net_salary'];
                    $totalEmployerCost += $item['employer_cost_total'];
                    $totalCompanyCost += $item['total_company_cost'];

                    foreach ($employeeAdjustments as $adjustment) {
                        $applications[] = [
                            'payroll_adjustment_id' => $adjustment->id,
                            'payroll_period_id' => $period->id,
                            'karyawan_id' => $karyawan->id,
                            'period_month' => $this->adjustments->periodMonth($period),
                            'application_key' => $this->adjustments->applicationKey($adjustment, $period),
                            'type' => $adjustment->type,
                            'name' => $adjustment->name,
                            'amount' => $adjustment->amount,
                            'applied_at' => now(),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }

                    return [
                        'payroll_period_id' => $period->id,
                        'karyawan_id' => $karyawan->id,
                        ...$item,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                });

                PayrollItem::query()->insert($items->all());

                if ($applications !== []) {
                    PayrollAdjustmentApplication::query()->insert($applications);
                }
            });

        $period->update([
            'total_gross' => $totalGross,
            'total_deductions' => $totalDeductions,
            'total_net' => $totalNet,
            'total_employer_cost' => $totalEmployerCost,
            'total_company_cost' => $totalCompanyCost,
        ]);
    }

    /**
     * @param  Collection<int, AttendanceRecord>  $attendance
     * @param  array<string, int|float>  $settings
     * @param  array<string, true>  $holidayDates
     * @return array<string, mixed>
     */
    private function calculateItem(
        Karyawan $karyawan,
        PayrollPeriod $period,
        $attendance,
        ?PayrollAttendanceExemption $attendanceExemption,
        array $settings,
        int $standardWorkDays,
        array $holidayDates,
        int $scheduledBonus,
        int $scheduledThr,
        int $scheduledDeduction,
    ): array {
        if ($attendanceExemption !== null) {
            $attendance = collect();
        }

        $baseSalary = (int) ($karyawan->gaji_pokok ?? 0);
        $fixedSalary = (int) ($karyawan->gaji_tetap ?? 0);
        $overtimeRate = (int) ($karyawan->gaji_overtime ?? 0);
        $nightShiftRate = (int) (
            (int) $karyawan->jabatan_id === 17
                ? ($karyawan->gaji_shift_malam_satpam ?? 0)
                : ($karyawan->gaji_overtime ?? 0)
        );
        $positionAllowance = (int) ($karyawan->tunjangan_jabatan ?? 0);
        $languageAllowance = (int) ($karyawan->tunjangan_bahasa ?? 0);
        $skillAllowance = (int) ($karyawan->tunjangan_skill ?? 0);
        $saturdayOvertimeAllowance = (int) ($karyawan->tunjangan_lembur_sabtu ?? 0);
        $tenureAllowance = (int) ($karyawan->tunjangan_lama_kerja ?? 0);
        $housingAllowance = (int) ($karyawan->tunjangan_housing ?? 0);
        $allowances = $positionAllowance + $languageAllowance + $skillAllowance
            + $saturdayOvertimeAllowance + $tenureAllowance + $housingAllowance;
        $bonus = $scheduledBonus;
        $thrSalary = $scheduledThr;

        $workedDays = round((float) $attendance->sum('worked_days'), 1);
        $paidLeaveDays = $attendance
            ->filter(fn (AttendanceRecord $record): bool => $record->leave_request_id !== null
                ? $record->is_paid_absence
                : $record->status === 'leave')
            ->count();
        $unpaidLeaveDays = $attendance
            ->filter(fn (AttendanceRecord $record): bool => (
                $record->leave_request_id !== null
                    ? in_array($record->status, ['leave', 'sick', 'permission'], true)
                        && ! $record->is_paid_absence
                    : in_array($record->status, ['sick', 'permission', 'absent'], true)
            ))
            ->count();
        $annualLeaveDays = $attendance
            ->filter(fn (AttendanceRecord $record): bool => $record->leave_request_id !== null
                && $record->is_paid_absence)
            ->count();
        $workedHours = round((float) $attendance->sum('worked_hours'), 1);
        $overtimeHours = round((float) $attendance->sum('overtime_hours'), 1);
        $holidayWorkedHours = round((float) $attendance->sum('holiday_worked_hours'), 1);
        $holidayOvertimeHours = round((float) $attendance->sum('holiday_overtime_hours'), 1);
        $nightShiftUnits = round((float) $attendance->sum('night_shift_allowance'), 1);
        $latePenaltyHours = (int) $attendance->sum(
            fn (AttendanceRecord $record): int => (int) ($record->late_penalty_hours ?? 0),
        );
        $missingPunchCount = $attendance->filter(
            fn (AttendanceRecord $record): bool => (bool) $record->has_missing_punch,
        )->count();

        $dailySalaryRate = $standardWorkDays > 0
            ? $baseSalary / $standardWorkDays
            : 0.0;
        $hourlySalaryRate = $baseSalary / (int) $settings['hourly_salary_divisor'];
        $paidHolidayDays = $this->paidHolidayDays($karyawan, $period, $holidayDates);
        $isChina = mb_strtolower((string) ($karyawan->etnis?->name ?? '')) === 'china';
        $isMonthly = $karyawan->metode_penggajian === PayrollMethod::Monthly;

        if ($isMonthly) {
            $regularWorkDays = $attendance
                ->filter(fn (AttendanceRecord $record): bool => (
                    in_array($record->status, ['present', 'late', 'remote'], true)
                    && ! $record->is_holiday_pay
                    && ! $record->attendance_date->isSunday()
                ))
                ->sum('worked_days');
            $payableDays = $isChina || $attendance->isEmpty()
                ? $standardWorkDays
                : min($standardWorkDays, $regularWorkDays + $paidLeaveDays + $paidHolidayDays);
            $regularWorkSalary = (int) round($dailySalaryRate * $payableDays);
        } else {
            $regularWorkSalary = (int) round($hourlySalaryRate * $workedHours);
        }

        $holidayWorkSalary = (int) round($hourlySalaryRate * $holidayWorkedHours);
        $overtimeSalary = (int) round($overtimeRate * $overtimeHours);
        $holidayOvertimeSalary = (int) round($overtimeRate * $holidayOvertimeHours);
        $nightShiftSalary = (int) round($nightShiftRate * $nightShiftUnits);
        $grossSalary = $regularWorkSalary + $holidayWorkSalary + $overtimeSalary
            + $holidayOvertimeSalary + $nightShiftSalary + $fixedSalary
            + $allowances + $bonus + $thrSalary;

        $bpjsBase = (int) ($karyawan->gaji_bpjs ?? 0);
        $employeeJht = $karyawan->potongan_jht
            ? (int) round($bpjsBase * 0.02)
            : 0;
        $employeeJp = $karyawan->potongan_jp
            ? (int) round(min($bpjsBase, (int) $settings['jp_salary_cap']) * 0.01)
            : 0;
        $employeeHealth = $karyawan->potongan_kesehatan
            ? (int) round(min($bpjsBase, (int) $settings['health_salary_cap']) * 0.01)
            : 0;
        $dependentHealth = (int) ($karyawan->tanggungan ?? 0) > 0
            ? (int) round(
                (int) $karyawan->tanggungan
                * min($bpjsBase, (int) $settings['health_salary_cap'])
                * 0.01,
            )
            : 0;
        $bpjsEmployee = $employeeJht + $employeeJp + $employeeHealth;

        $companyJht = $karyawan->potongan_jht
            ? (int) round($bpjsBase * 0.037)
            : 0;
        $companyJp = $karyawan->potongan_jp
            ? (int) round(min($bpjsBase, (int) $settings['jp_salary_cap']) * 0.02)
            : 0;
        $companyJkk = $karyawan->potongan_jkk
            ? (int) round($bpjsBase * ((float) $settings['jkk_company_rate'] / 100))
            : 0;
        $companyJkm = $karyawan->potongan_jkm
            ? (int) round($bpjsBase * 0.003)
            : 0;
        $companyHealth = $karyawan->potongan_kesehatan
            ? (int) round(min($bpjsBase, (int) $settings['health_salary_cap']) * 0.04)
            : 0;
        $employerCostTotal = $companyJht + $companyJp + $companyJkk
            + $companyJkm + $companyHealth;

        $bpjsAdjustment = $baseSalary > 0
            ? (int) round(
                (
                    $bpjsBase
                    + $positionAllowance
                    + $languageAllowance
                    + $housingAllowance
                ) * $regularWorkSalary / $baseSalary,
            )
            : 0;
        $taxableIncome = $bpjsAdjustment + $companyJkk + $companyJkm
            + $companyHealth + $overtimeSalary + $holidayOvertimeSalary
            + $holidayWorkSalary + $nightShiftSalary + $bonus + $thrSalary;
        [$terCategory, $terRate, $pph21, $taxStatus] = $this->incomeTax(
            $karyawan,
            $taxableIncome,
        );

        $otherDeduction = $scheduledDeduction;
        $missingPunchPenalty = $missingPunchCount > 3
            ? (int) round(($missingPunchCount - 3) * $hourlySalaryRate)
            : 0;
        $bpjsDeduction = $bpjsEmployee;
        $totalDeductions = $bpjsDeduction + $dependentHealth
            + $otherDeduction + $missingPunchPenalty
            + $pph21;
        $netSalary = max(0, $grossSalary - $totalDeductions);
        $prfSalary = $nightShiftSalary + $overtimeSalary + $holidayOvertimeSalary
            + $holidayWorkSalary + $bonus + $thrSalary + $bpjsAdjustment;
        $prfOtherDeduction = $otherDeduction + $missingPunchPenalty + $dependentHealth;
        $prf = max(0, $prfSalary - $prfOtherDeduction - $bpjsEmployee - $pph21);
        $coreCash = max(0, $regularWorkSalary - $bpjsAdjustment);
        $totalCompanyCost = $netSalary + $employerCostTotal;

        return [
            'employee_nip' => (int) $karyawan->nip,
            'employee_name' => $karyawan->nama,
            'employment_status' => $karyawan->status_karyawan?->value,
            'payroll_method' => $karyawan->metode_penggajian?->value,
            'outsource_type' => $karyawan->outsource?->value,
            'bank_name' => $karyawan->nama_bank,
            'bank_account' => $karyawan->nomor_rekening,
            'company_name' => $karyawan->company?->name,
            'directorate_name' => $karyawan->directorate?->name,
            'department_name' => $karyawan->department?->name,
            'position_name' => $karyawan->jabatan?->name,
            'base_salary' => $baseSalary,
            'fixed_salary' => $fixedSalary,
            'work_days' => $workedDays,
            'paid_leave_days' => $paidLeaveDays,
            'unpaid_leave_days' => $unpaidLeaveDays,
            'annual_leave_days' => round((float) $annualLeaveDays, 1),
            'worked_hours' => $workedHours,
            'overtime_hours' => $overtimeHours,
            'holiday_worked_hours' => $holidayWorkedHours,
            'holiday_overtime_hours' => $holidayOvertimeHours,
            'night_shift_units' => $nightShiftUnits,
            'late_penalty_hours' => $latePenaltyHours,
            'missing_punch_count' => $missingPunchCount,
            'daily_salary_rate' => round($dailySalaryRate, 2),
            'hourly_salary_rate' => round($hourlySalaryRate, 2),
            'overtime_rate' => $overtimeRate,
            'night_shift_rate' => $nightShiftRate,
            'regular_work_salary' => $regularWorkSalary,
            'holiday_work_salary' => $holidayWorkSalary,
            'holiday_overtime_salary' => $holidayOvertimeSalary,
            'overtime_salary' => $overtimeSalary,
            'night_shift_salary' => $nightShiftSalary,
            'allowances' => $allowances,
            'position_allowance' => $positionAllowance,
            'language_allowance' => $languageAllowance,
            'skill_allowance' => $skillAllowance,
            'saturday_overtime_allowance' => $saturdayOvertimeAllowance,
            'tenure_allowance' => $tenureAllowance,
            'housing_allowance' => $housingAllowance,
            'bonus' => $bonus,
            'thr_salary' => $thrSalary,
            'gross_salary' => $grossSalary,
            'employee_jht' => $employeeJht,
            'employee_jp' => $employeeJp,
            'employee_health' => $employeeHealth,
            'dependent_health' => $dependentHealth,
            'bpjs_employee' => $bpjsEmployee,
            'bpjs_adjustment' => $bpjsAdjustment,
            'company_jht' => $companyJht,
            'company_jp' => $companyJp,
            'company_jkk' => $companyJkk,
            'company_jkm' => $companyJkm,
            'company_health' => $companyHealth,
            'employer_cost_total' => $employerCostTotal,
            'taxable_income' => $taxableIncome,
            'ptkp_code' => $karyawan->ptkp,
            'ter_category' => $terCategory,
            'ter_rate' => $terRate,
            'pph21' => $pph21,
            'tax_status' => $taxStatus,
            'bpjs_deduction' => $bpjsDeduction,
            'other_deduction' => $otherDeduction,
            'missing_punch_penalty' => $missingPunchPenalty,
            'total_deductions' => $totalDeductions,
            'net_salary' => $netSalary,
            'prf_salary' => $prfSalary,
            'core_cash' => $coreCash,
            'total_company_cost' => $totalCompanyCost,
            'calculation_breakdown' => json_encode([
                'period_month' => $period->period_month ?: $period->start_date->format('Y-m'),
                'standard_work_days' => $standardWorkDays,
                'paid_holiday_days' => $paidHolidayDays,
                'jp_salary_cap' => (int) $settings['jp_salary_cap'],
                'jkk_company_rate' => (float) $settings['jkk_company_rate'],
                'paid_leave_statuses' => ['leave'],
                'unpaid_leave_statuses' => ['sick', 'permission', 'absent'],
                'attendance_exempt' => $attendanceExemption !== null,
            ], JSON_THROW_ON_ERROR),
            'attendance_exempt' => $attendanceExemption !== null,
            'attendance_exemption_id' => $attendanceExemption?->id,
            'attendance_exempt_reason' => $attendanceExemption?->reason,
        ];
    }

    /**
     * @return array{hourly_salary_divisor: int, jp_salary_cap: int, health_salary_cap: int, jkk_company_rate: float}
     */
    private function payrollSettings(): array
    {
        $values = Setting::values('payroll');
        $defaults = config('payroll.settings.payroll', []);

        return [
            'hourly_salary_divisor' => 198,
            'jp_salary_cap' => (int) (
                $values['jp_salary_cap']
                ?? ($defaults['jp_salary_cap']['value'] ?? 11_086_300)
            ),
            'health_salary_cap' => 12_000_000,
            'jkk_company_rate' => (float) (
                $values['jkk_company_rate']
                ?? ($defaults['jkk_company_rate']['value'] ?? 0.89)
            ),
        ];
    }

    private function standardWorkDays(PayrollPeriod $period): int
    {
        $days = 0;

        for (
            $date = $period->start_date->toImmutable();
            $date->lessThanOrEqualTo($period->end_date->toImmutable());
            $date = $date->addDay()
        ) {
            if (! $date->isSunday()) {
                $days++;
            }
        }

        return $days;
    }

    /**
     * @return array<string, true>
     */
    private function holidayDates(PayrollPeriod $period): array
    {
        $dates = [];
        $holidays = NationalHoliday::query()
            ->where('country_code', 'ID')
            ->where('is_active', true)
            ->whereDate('starts_on', '<=', $period->end_date)
            ->where(function ($query) use ($period): void {
                $query->whereNull('ends_on')
                    ->orWhereDate('ends_on', '>=', $period->start_date);
            })
            ->get(['starts_on', 'ends_on']);

        foreach ($holidays as $holiday) {
            $end = $holiday->ends_on ?? $holiday->starts_on;

            for (
                $date = $holiday->starts_on->toImmutable()->max($period->start_date->toImmutable());
                $date->lessThanOrEqualTo($end->toImmutable()->min($period->end_date->toImmutable()));
                $date = $date->addDay()
            ) {
                if (! $date->isSunday()) {
                    $dates[$date->toDateString()] = true;
                }
            }
        }

        return $dates;
    }

    /**
     * @param  array<string, true>  $holidayDates
     */
    private function paidHolidayDays(
        Karyawan $karyawan,
        PayrollPeriod $period,
        array $holidayDates,
    ): int {
        $joinedOn = $karyawan->tanggal_bergabung;
        $resignedOn = $karyawan->tanggal_resigned;

        return collect(array_keys($holidayDates))
            ->map(fn (string $date): CarbonImmutable => CarbonImmutable::parse($date))
            ->filter(function (CarbonImmutable $date) use ($period, $joinedOn, $resignedOn): bool {
                if ($date->lessThan($period->start_date) || $date->greaterThan($period->end_date)) {
                    return false;
                }

                if ($joinedOn !== null && $date->lessThan($joinedOn)) {
                    return false;
                }

                return $resignedOn === null || $date->lessThanOrEqualTo($resignedOn);
            })
            ->count();
    }

    /**
     * @return array{0: string|null, 1: float, 2: int, 3: string}
     */
    private function incomeTax(Karyawan $karyawan, int $taxableIncome): array
    {
        if ($karyawan->outsource !== OutsourceType::NonOs) {
            return [null, 0.0, 0, 'not_applicable_outsourced'];
        }

        $category = match (strtoupper(trim((string) $karyawan->ptkp))) {
            'TK0', 'TK1', 'K0' => 'A',
            'TK2', 'TK3', 'K1', 'K2' => 'B',
            'K3' => 'C',
            default => null,
        };

        if ($category === null || $taxableIncome <= 0) {
            return [$category, 0.0, 0, 'ter_not_configured'];
        }

        $rateRow = TaxTerRate::query()
            ->where('ter_category', $category)
            ->where('upper_bound', '>=', $taxableIncome)
            ->orderBy('upper_bound')
            ->first();

        if ($rateRow === null) {
            return [$category, 0.0, 0, 'ter_not_configured'];
        }

        $rate = (float) $rateRow->rate;

        return [
            $category,
            $rate,
            (int) round($taxableIncome * $rate / 100),
            'calculated',
        ];
    }

    public function regenerateDraftPeriod(PayrollPeriod $period): PayrollPeriod
    {
        return DB::transaction(function () use ($period): PayrollPeriod {
            $lockedPeriod = PayrollPeriod::query()
                ->lockForUpdate()
                ->findOrFail($period->id);

            if ($lockedPeriod->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Hanya periode payroll draft yang dapat dihitung ulang.',
                ]);
            }

            PayrollAdjustmentApplication::query()
                ->where('payroll_period_id', $lockedPeriod->id)
                ->delete();
            PayrollItem::query()
                ->where('payroll_period_id', $lockedPeriod->id)
                ->delete();
            $this->generateItems($lockedPeriod);

            return $lockedPeriod->refresh()->load('items.karyawan');
        });
    }

    public function refreshDraftPeriods(): int
    {
        $periodIds = PayrollPeriod::query()
            ->where('status', 'draft')
            ->orderBy('id')
            ->pluck('id');

        foreach ($periodIds as $periodId) {
            $period = PayrollPeriod::query()->find($periodId);

            if ($period !== null) {
                $this->regenerateDraftPeriod($period);
            }
        }

        return $periodIds->count();
    }
}
