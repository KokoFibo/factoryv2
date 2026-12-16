<?php

namespace App\Support\Attendance;

use App\Models\Karyawan;
use Carbon\CarbonImmutable;

class AttendanceTimeCalculator
{
    private const SaturdayNightDoubleOvertimeMultiplier = 2.0;

    private const SaturdayNightSingleOvertimeMultiplier = 1.0;

    public function __construct(
        private ?AttendancePolicySettings $policySettings = null,
        private ?AttendanceBreakRuleMatcher $breakRuleMatcher = null,
    ) {}

    /**
     * @param  list<array{raw_value: string, punched_at: CarbonImmutable, is_next_day: bool, sequence: int}>  $punches
     * @return array{
     *     worked_hours: float,
     *     overtime_hours: float,
     *     holiday_worked_hours: float,
     *     holiday_overtime_hours: float,
     *     night_shift_allowance: float,
     *     requires_review: bool,
     *     is_half_day: bool,
     *     is_two_punch_break_exit: bool,
     *     notes: list<string>
     * }
     */
    public function calculate(
        AttendanceSchedule $schedule,
        array $punches,
        ?Karyawan $employee = null,
    ): array {
        $firstIn = $punches[0]['punched_at'] ?? null;
        $firstOut = $punches[1]['punched_at'] ?? null;
        $secondIn = $punches[2]['punched_at'] ?? null;
        $secondOut = $punches[3]['punched_at'] ?? null;
        $overtimeIn = $punches[4]['punched_at'] ?? null;
        $overtimeOut = $punches[5]['punched_at'] ?? null;
        $notes = [];
        $requiresReview = false;

        if (
            $employee !== null
            && ! in_array($schedule->profile, ['security', 'qc_aging'], true)
        ) {
            return $this->scheduledEmployeeHours($schedule, $punches, $employee);
        }

        if ($firstIn === null) {
            return $this->emptyResult();
        }

        $completenessIssues = $this->punchCompletenessIssues($punches, $schedule->profile);
        $requiresReview = $completenessIssues !== [];

        if (
            $schedule->profile !== 'security'
            && $firstIn !== null
            && $firstOut !== null
            && $secondIn === null
            && $secondOut === null
            && $overtimeIn === null
            && $overtimeOut === null
        ) {
            $workedHours = (float) floor(
                $this->hoursBetween($firstIn, $firstOut),
            );
            $notes = [
                ...$notes,
                ...$completenessIssues,
                'Punch berhenti pada jam istirahat; jam kerja dibulatkan ke bawah ke jam penuh tanpa keterlambatan dan record masuk review.',
            ];

            if ($schedule->isHolidayPay) {
                return [
                    'worked_hours' => 0.0,
                    'overtime_hours' => 0.0,
                    'holiday_worked_hours' => (float) ($workedHours * 2),
                    'holiday_overtime_hours' => 0.0,
                    'night_shift_allowance' => 0.0,
                    'requires_review' => true,
                    'is_half_day' => false,
                    'is_two_punch_break_exit' => true,
                    'notes' => $notes,
                ];
            }

            return [
                'worked_hours' => $workedHours,
                'overtime_hours' => 0.0,
                'holiday_worked_hours' => 0.0,
                'holiday_overtime_hours' => 0.0,
                'night_shift_allowance' => 0.0,
                'requires_review' => true,
                'is_half_day' => false,
                'is_two_punch_break_exit' => true,
                'notes' => $notes,
            ];
        }

        if (
            $schedule->profile !== 'security'
            && ! isset($punches[3])
            && ! isset($punches[5])
        ) {
            return $this->emptyResult(
                $requiresReview,
                $completenessIssues,
            );
        }

        $notes = [...$notes, ...$completenessIssues];
        $isHalfDay = $this->isHalfDay(
            $schedule,
            $firstIn,
            $firstOut,
            $secondIn,
            $secondOut,
            $overtimeIn,
            $overtimeOut,
        );

        if ($isHalfDay) {
            $actualHours = $this->hoursBetween($firstIn, $secondOut);
            $workedHours = min(
                $schedule->standardWorkHours / 2,
                max(0.0, $actualHours),
            );
            $overtimeHours = 0.0;
            $notes[] = 'Kerja setengah hari: jam kerja dihitung dari selisih punch masuk dan keluar, maksimal setengah jam kerja reguler, tanpa potongan keterlambatan.';
        } elseif ($schedule->profile === 'security') {
            [$workedHours, $overtimeHours] = $this->securityHours(
                $schedule,
                $firstIn,
                $firstOut,
                $secondOut,
                $overtimeOut,
                $notes,
                $requiresReview,
            );
        } elseif ($schedule->profile === 'qc_aging') {
            [$workedHours, $overtimeHours] = $this->qcAgingHours(
                $schedule,
                $firstIn,
                $secondOut,
                $overtimeIn,
                $overtimeOut,
                $notes,
                $requiresReview,
            );
        } else {
            if ($firstOut === null || $secondIn === null) {
                $notes[] = 'Punch istirahat tidak ditemukan; jam kerja memakai batas maksimal dan record masuk review.';
            }

            $workedHours = $schedule->standardWorkHours;
            $notes[] = 'Jam kerja reguler memakai batas maksimal '
                .$schedule->standardWorkHours
                .' jam sebelum potongan keterlambatan atau pulang awal.';

            $overtimeHours = $this->overtimeHours(
                $schedule,
                $secondOut,
                $overtimeIn,
                $overtimeOut,
                $notes,
                $requiresReview,
            );
        }

        $workedHours = $this->floorRegularHours($schedule, $workedHours);
        $nightShiftAllowance = $this->nightShiftAllowance(
            $schedule,
            $firstOut,
            $secondOut,
            $overtimeOut,
            $workedHours,
            $notes,
        );

        if ($nightShiftAllowance > 0) {
            $notes[] = 'Shift malam: tambahan allowance 1 jam lembur.';
        }

        if ($schedule->isHolidayPay) {
            $notes[] = $schedule->holidayName
                ? "Kerja pada libur {$schedule->holidayName}; jam kerja dan lembur dikali 2."
                : 'Kerja pada hari Minggu; jam kerja dan lembur dikali 2.';

            return [
                'worked_hours' => 0.0,
                'overtime_hours' => 0.0,
                'holiday_worked_hours' => (float) ($workedHours * 2),
                'holiday_overtime_hours' => (float) ($overtimeHours * 2),
                'night_shift_allowance' => $nightShiftAllowance,
                'requires_review' => $requiresReview,
                'is_half_day' => $isHalfDay,
                'is_two_punch_break_exit' => false,
                'notes' => $notes,
            ];
        }

        return [
            'worked_hours' => $workedHours,
            'overtime_hours' => $overtimeHours,
            'holiday_worked_hours' => 0.0,
            'holiday_overtime_hours' => 0.0,
            'night_shift_allowance' => $nightShiftAllowance,
            'requires_review' => $requiresReview,
            'is_half_day' => $isHalfDay,
            'is_two_punch_break_exit' => false,
            'notes' => $notes,
        ];
    }

    private function isHalfDay(
        AttendanceSchedule $schedule,
        CarbonImmutable $firstIn,
        ?CarbonImmutable $firstOut,
        ?CarbonImmutable $secondIn,
        ?CarbonImmutable $secondOut,
        ?CarbonImmutable $overtimeIn,
        ?CarbonImmutable $overtimeOut,
    ): bool {
        if (
            $schedule->profile !== 'general'
            || $firstOut !== null
            || $secondIn !== null
            || $secondOut === null
            || $overtimeIn !== null
            || $overtimeOut !== null
        ) {
            return false;
        }

        $halfDayCutoff = $schedule->expectedCheckIn->addHours(
            ($schedule->standardWorkHours / 2) + $schedule->breakHours,
        );

        return $secondOut->lessThanOrEqualTo($halfDayCutoff)
            && $secondOut->greaterThan($firstIn);
    }

    /**
     * @param  array<int, array{raw_value: string, punched_at: CarbonImmutable, is_next_day: bool, sequence: int}|null>  $punches
     */
    public function hasCompleteEntryAndExit(
        array $punches,
        ?string $profile = null,
        ?int $requiredPunchCount = null,
    ): bool {
        return $this->punchCompletenessIssues($punches, $profile, $requiredPunchCount) === [];
    }

    /**
     * @param  array<int, array{raw_value: string, punched_at: CarbonImmutable, is_next_day: bool, sequence: int}|null>  $punches
     * @return list<string>
     */
    public function punchCompletenessIssues(
        array $punches,
        ?string $profile = null,
        ?int $requiredPunchCount = null,
    ): array {
        $issues = [];
        $overtimeInMissing = ! isset($punches[4]);
        $overtimeOutMissing = ! isset($punches[5]);

        if (! isset($punches[0])) {
            $issues[] = 'Punch masuk belum tersedia.';
        }

        if ($profile !== 'security' && $requiredPunchCount === 2) {
            if (count(array_filter(array_slice($punches, 0, 4))) === 3) {
                $issues[] = 'Tiga punch tidak dapat diproses sebagai pasangan kerja.';
            }

            if (! isset($punches[3])) {
                $issues[] = 'Punch keluar reguler (second out) belum tersedia.';
            }

            if ($overtimeInMissing !== $overtimeOutMissing) {
                $issues[] = 'Pasangan masuk dan keluar lembur tidak lengkap.';
            }

            return $issues;
        }

        if ($profile === 'security') {
            if (
                ! isset($punches[1])
                && ! isset($punches[3])
                && ! isset($punches[5])
            ) {
                $issues[] = 'Punch keluar Security belum tersedia.';
            }
        } else {
            if (! isset($punches[1])) {
                $issues[] = 'Punch keluar istirahat (first out) belum tersedia.';
            }

            if (! isset($punches[2])) {
                $issues[] = 'Punch masuk istirahat (second in) belum tersedia.';
            }

            if (! isset($punches[3])) {
                $issues[] = 'Punch keluar reguler (second out) belum tersedia.';
            }
        }

        if ($overtimeInMissing !== $overtimeOutMissing) {
            $issues[] = 'Pasangan masuk dan keluar lembur tidak lengkap.';
        }

        return $issues;
    }

    /**
     * @param  list<array{raw_value: string, punched_at: CarbonImmutable, is_next_day: bool, sequence: int}|null>  $punches
     * @return array{
     *     worked_hours: float,
     *     overtime_hours: float,
     *     holiday_worked_hours: float,
     *     holiday_overtime_hours: float,
     *     night_shift_allowance: float,
     *     requires_review: bool,
     *     is_half_day: bool,
     *     is_two_punch_break_exit: bool,
     *     notes: list<string>
     * }
     */
    private function scheduledEmployeeHours(
        AttendanceSchedule $schedule,
        array $punches,
        Karyawan $employee,
    ): array {
        $policySettings = $this->policySettings ??= new AttendancePolicySettings;
        $requiredPunchCount = $policySettings->minimumPunchCount($employee, $schedule);
        $isMonthlyEmployee = $policySettings->isMonthlyEmployee($employee);
        $regularPunchCount = count(array_filter(array_slice($punches, 0, 4)));

        if ($regularPunchCount === 0) {
            return $this->emptyResult();
        }

        if ($isMonthlyEmployee && $regularPunchCount === 3) {
            return $this->emptyResult(true, [
                'Karyawan bulanan dengan tiga punch wajib review; jam kerja tidak dihitung.',
            ]);
        }

        if (
            ! $isMonthlyEmployee
            && $regularPunchCount === 2
            && isset($punches[0], $punches[3])
        ) {
            $secondOut = $punches[3]['punched_at'];
            $overtimeIn = $punches[4]['punched_at'] ?? null;
            $overtimeOut = $punches[5]['punched_at'] ?? null;
            $notes = [
                'Karyawan per jam dengan dua punch first in dan second out dihitung memakai maksimum jam kerja reguler serta wajib review.',
            ];
            $requiresReview = true;
            $workedHours = $this->floorRegularHours(
                $schedule,
                $schedule->standardWorkHours,
            );
            $overtimeHours = $this->overtimeHours(
                $schedule,
                $secondOut,
                $overtimeIn,
                $overtimeOut,
                $notes,
                $requiresReview,
            );
            $nightShiftAllowance = $this->nightShiftAllowance(
                $schedule,
                null,
                $secondOut,
                $overtimeOut,
                $workedHours,
                $notes,
            );

            return $this->employeeResult(
                schedule: $schedule,
                workedHours: $workedHours,
                overtimeHours: $overtimeHours,
                nightShiftAllowance: $nightShiftAllowance,
                requiresReview: $requiresReview,
                notes: $notes,
            );
        }

        $issues = $this->punchCompletenessIssues(
            $punches,
            $schedule->profile,
            $requiredPunchCount,
        );
        $regularIssues = array_values(array_filter(
            $issues,
            fn (string $issue): bool => $issue !== 'Pasangan masuk dan keluar lembur tidak lengkap.',
        ));
        $hasPartialWorkPair = $regularPunchCount === 2
            && (
                (isset($punches[0], $punches[1]))
                || (isset($punches[2], $punches[3]))
            );

        if (! $isMonthlyEmployee && $regularIssues !== [] && ! $hasPartialWorkPair) {
            return $this->emptyResult(true, $issues);
        }

        $firstIn = $punches[0]['punched_at'] ?? null;
        $firstOut = $punches[1]['punched_at'] ?? null;
        $secondIn = $punches[2]['punched_at'] ?? null;
        $secondOut = $punches[3]['punched_at'] ?? null;
        $overtimeIn = $punches[4]['punched_at'] ?? null;
        $overtimeOut = $punches[5]['punched_at'] ?? null;
        $toleranceMinutes = $policySettings->toleranceMinutes();
        $notes = $issues;
        $requiresReview = $issues !== [];
        $regularEnd = $schedule->expectedCheckOut;
        $workedHours = 0.0;
        $overtimeReference = $secondOut;

        if ($regularPunchCount === 2) {
            $requiresReview = true;

            if ($firstIn !== null && $secondOut !== null) {
                $creditedFirstStart = $this->creditedStart(
                    $schedule->expectedCheckIn,
                    $firstIn,
                    $toleranceMinutes,
                    'first in',
                    $notes,
                );
                $regularLastOut = $this->minimum($secondOut, $regularEnd);
                $grossHours = $this->hoursBetween($creditedFirstStart, $regularLastOut);
                $workedHours = max(
                    0.0,
                    $grossHours - $this->unpaidBreakHours(
                        $schedule,
                        $creditedFirstStart,
                        $regularLastOut,
                        $grossHours,
                    ),
                );
                $requiresReview = false;
                $notes[] = 'Dua punch karyawan dihitung sebagai first in sampai second out dengan istirahat sesuai jadwal.';
            } elseif ($firstIn !== null && $firstOut !== null) {
                $creditedFirstStart = $this->creditedStart(
                    $schedule->expectedCheckIn,
                    $firstIn,
                    $toleranceMinutes,
                    'first in',
                    $notes,
                );
                $workedHours = $this->hoursBetween(
                    $creditedFirstStart,
                    $this->minimum($firstOut, $regularEnd),
                );
                $overtimeReference = $firstOut;
                $notes[] = 'Dua punch hanya membentuk segmen pagi; jam kerja dan lembur dihitung tetapi wajib review.';
            } elseif ($secondIn !== null && $secondOut !== null) {
                $expectedBreakReturn = $this->scheduledBreakReturnTime($schedule) ?? $secondIn;
                $creditedSecondStart = $this->creditedStart(
                    $expectedBreakReturn,
                    $secondIn,
                    $toleranceMinutes,
                    'second in',
                    $notes,
                );
                $workedHours = $this->hoursBetween(
                    $creditedSecondStart,
                    $this->minimum($secondOut, $regularEnd),
                );
                $notes[] = 'Dua punch hanya membentuk segmen setelah istirahat; jam kerja dan lembur dihitung tetapi wajib review.';
            } else {
                return $this->emptyResult(true, [
                    ...$issues,
                    'Dua punch tidak membentuk pasangan kerja yang dapat dihitung; wajib review.',
                ]);
            }
        } elseif ($firstIn === null || $secondOut === null) {
            return $this->emptyResult(true, [
                ...$issues,
                'Pasangan punch reguler belum lengkap; jam kerja tidak dihitung.',
            ]);
        } elseif ($firstOut !== null && $secondIn !== null) {
            $creditedFirstStart = $this->creditedStart(
                $schedule->expectedCheckIn,
                $firstIn,
                $toleranceMinutes,
                'first in',
                $notes,
            );
            $matchedBreak = $this->matchingBreakRule($schedule, $firstOut, $secondIn);
            $expectedBreakReturn = $matchedBreak['in']
                ?? $this->expectedBreakReturnTime($schedule, $firstOut);
            $creditedSecondStart = $secondIn;

            if ($expectedBreakReturn !== null) {
                $creditedSecondStart = $this->creditedStart(
                    $expectedBreakReturn,
                    $secondIn,
                    $toleranceMinutes,
                    'second in',
                    $notes,
                );
            }

            $morningHours = $this->hoursBetween(
                $creditedFirstStart,
                $this->minimum($firstOut, $regularEnd),
            );
            $afternoonHours = $this->hoursBetween(
                $creditedSecondStart,
                $this->minimum($secondOut, $regularEnd),
            );
            $workedHours = $morningHours + $afternoonHours;
        } else {
            $creditedFirstStart = $this->creditedStart(
                $schedule->expectedCheckIn,
                $firstIn,
                $toleranceMinutes,
                'first in',
                $notes,
            );
            $regularLastOut = $this->minimum($secondOut, $regularEnd);
            $grossHours = $this->hoursBetween($creditedFirstStart, $regularLastOut);
            $workedHours = max(
                0.0,
                $grossHours - $this->unpaidBreakHours(
                    $schedule,
                    $creditedFirstStart,
                    $regularLastOut,
                    $grossHours,
                ),
            );
        }

        $workedHours = $this->floorRegularHours(
            $schedule,
            min($schedule->standardWorkHours, $workedHours),
        );
        $notes[] = 'Perhitungan aktual: jam reguler dihitung dari segmen kerja sesuai jadwal tanpa menghitung istirahat lalu dibulatkan ke bawah.';
        $overtimeHours = $this->overtimeHours(
            $schedule,
            $overtimeReference,
            $overtimeIn,
            $overtimeOut,
            $notes,
            $requiresReview,
        );
        $nightShiftAllowance = $this->nightShiftAllowance(
            $schedule,
            $firstOut,
            $secondOut,
            $overtimeOut,
            $workedHours,
            $notes,
        );

        return $this->employeeResult(
            schedule: $schedule,
            workedHours: $workedHours,
            overtimeHours: $overtimeHours,
            nightShiftAllowance: $nightShiftAllowance,
            requiresReview: $requiresReview,
            notes: $notes,
        );
    }

    /**
     * @param  list<string>  $notes
     */
    private function creditedStart(
        CarbonImmutable $expected,
        CarbonImmutable $actual,
        int $toleranceMinutes,
        string $slotLabel,
        array &$notes,
    ): CarbonImmutable {
        if ($actual->lessThanOrEqualTo($expected->addMinutes($toleranceMinutes))) {
            return $expected;
        }

        $rounded = $actual->startOfHour();

        if ($rounded->lessThan($actual)) {
            $rounded = $rounded->addHour();
        }

        $notes[] = "Terlambat {$slotLabel}; jam mulai diakui {$rounded->format('H:i')}.";

        return $rounded;
    }

    private function unpaidBreakHours(
        AttendanceSchedule $schedule,
        CarbonImmutable $start,
        CarbonImmutable $end,
        float $grossHours,
    ): float {
        $rule = $schedule->breakRules[0] ?? null;

        if (is_array($rule) && isset($rule['out'], $rule['in'])) {
            $breakOut = $this->expectedBreakOut($schedule, $rule);
            $breakIn = $this->expectedBreakIn($rule, $breakOut);

            return $this->hoursBetween(
                $this->maximum($start, $breakOut),
                $this->minimum($end, $breakIn),
            );
        }

        return min($schedule->breakHours, $grossHours);
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function expectedBreakOut(
        AttendanceSchedule $schedule,
        array $rule,
    ): CarbonImmutable {
        $baseDate = $schedule->expectedCheckIn->startOfDay();
        $breakOut = $baseDate
            ->addDays((int) ($rule['out_day_offset'] ?? 0))
            ->setTimeFromTimeString((string) $rule['out']);

        return $breakOut->lessThan($schedule->expectedCheckIn)
            ? $breakOut->addDay()
            : $breakOut;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function expectedBreakIn(
        array $rule,
        CarbonImmutable $breakOut,
    ): CarbonImmutable {
        $breakIn = $breakOut->startOfDay()
            ->addDays((int) ($rule['in_day_offset'] ?? 0))
            ->setTimeFromTimeString((string) $rule['in']);

        return $breakIn->lessThanOrEqualTo($breakOut)
            ? $breakIn->addDay()
            : $breakIn;
    }

    /**
     * @param  list<string>  $notes
     * @return array{
     *     worked_hours: float,
     *     overtime_hours: float,
     *     holiday_worked_hours: float,
     *     holiday_overtime_hours: float,
     *     night_shift_allowance: float,
     *     requires_review: bool,
     *     is_half_day: bool,
     *     is_two_punch_break_exit: bool,
     *     notes: list<string>
     * }
     */
    private function employeeResult(
        AttendanceSchedule $schedule,
        float $workedHours,
        float $overtimeHours,
        float $nightShiftAllowance,
        bool $requiresReview,
        array $notes,
    ): array {
        if ($nightShiftAllowance > 0) {
            $notes[] = 'Shift malam: tambahan allowance 1 jam lembur.';
        }

        if ($schedule->isHolidayPay) {
            $notes[] = $schedule->holidayName
                ? "Kerja pada libur {$schedule->holidayName}; jam kerja dan lembur dikali 2."
                : 'Kerja pada hari Minggu; jam kerja dan lembur dikali 2.';

            return [
                'worked_hours' => 0.0,
                'overtime_hours' => 0.0,
                'holiday_worked_hours' => (float) ($workedHours * 2),
                'holiday_overtime_hours' => (float) ($overtimeHours * 2),
                'night_shift_allowance' => $nightShiftAllowance,
                'requires_review' => $requiresReview,
                'is_half_day' => false,
                'is_two_punch_break_exit' => false,
                'notes' => $notes,
            ];
        }

        return [
            'worked_hours' => $workedHours,
            'overtime_hours' => $overtimeHours,
            'holiday_worked_hours' => 0.0,
            'holiday_overtime_hours' => 0.0,
            'night_shift_allowance' => $nightShiftAllowance,
            'requires_review' => $requiresReview,
            'is_half_day' => false,
            'is_two_punch_break_exit' => false,
            'notes' => $notes,
        ];
    }

    public function expectedBreakReturnTime(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $firstOut,
    ): ?CarbonImmutable {
        if ($firstOut === null) {
            return null;
        }

        $matchedBreak = $this->matchingBreakRule($schedule, $firstOut);

        if ($matchedBreak !== null) {
            return $matchedBreak['in'];
        }

        if ($schedule->breakWindowEnd === null) {
            return null;
        }

        $returnTime = $firstOut->startOfDay()
            ->setTimeFromTimeString($schedule->breakWindowEnd);

        return $returnTime->lessThanOrEqualTo($firstOut)
            ? $returnTime->addDay()
            : $returnTime;
    }

    private function scheduledBreakReturnTime(AttendanceSchedule $schedule): ?CarbonImmutable
    {
        if ($schedule->breakWindowEnd === null) {
            return null;
        }

        $returnTime = $schedule->expectedCheckIn->startOfDay()
            ->setTimeFromTimeString($schedule->breakWindowEnd);

        return $returnTime->lessThanOrEqualTo($schedule->expectedCheckIn)
            ? $returnTime->addDay()
            : $returnTime;
    }

    /**
     * @return array{sequence: int, out: CarbonImmutable, in: CarbonImmutable}|null
     */
    public function matchingBreakRule(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $firstOut,
        ?CarbonImmutable $secondIn = null,
    ): ?array {
        return ($this->breakRuleMatcher ??= new AttendanceBreakRuleMatcher)
            ->match($schedule, $firstOut, $secondIn);
    }

    /**
     * @param  array{
     *     worked_hours: float,
     *     overtime_hours: float,
     *     holiday_worked_hours: float,
     *     holiday_overtime_hours: float,
     *     night_shift_allowance: float,
     *     requires_review: bool,
     *     is_half_day: bool,
     *     notes: list<string>
     * }  $summary
     * @return array{
     *     worked_hours: float,
     *     overtime_hours: float,
     *     holiday_worked_hours: float,
     *     holiday_overtime_hours: float,
     *     night_shift_allowance: float,
     *     requires_review: bool,
     *     is_half_day: bool,
     *     is_two_punch_break_exit: bool,
     *     notes: list<string>
     * }
     */
    public function deductWorkHours(array $summary, int $penaltyHours): array
    {
        if ($penaltyHours <= 0) {
            return $summary;
        }

        if ($summary['holiday_worked_hours'] > 0) {
            $summary['holiday_worked_hours'] = max(
                0.0,
                $summary['holiday_worked_hours'] - ($penaltyHours * 2),
            );
        } else {
            $summary['worked_hours'] = max(
                0.0,
                $summary['worked_hours'] - $penaltyHours,
            );
        }

        return $summary;
    }

    /**
     * @param  list<string>  $notes
     * @return array{0: float, 1: float}
     */
    private function securityHours(
        AttendanceSchedule $schedule,
        CarbonImmutable $firstIn,
        ?CarbonImmutable $firstOut,
        ?CarbonImmutable $secondOut,
        ?CarbonImmutable $overtimeOut,
        array &$notes,
        bool &$requiresReview,
    ): array {
        $regularStart = $this->maximum($firstIn, $schedule->expectedCheckIn);
        $lastOut = $this->latestPunch($firstOut, $secondOut, $overtimeOut);

        if ($lastOut === null) {
            $notes[] = 'Punch keluar Security tidak ditemukan.';
            $requiresReview = true;

            return [0.0, 0.0];
        }

        $workedHours = $schedule->standardWorkHours;
        $notes[] = 'Security: jam kerja reguler memakai batas maksimal '
            .$schedule->standardWorkHours
            .' jam.';

        $overtimeStart = $this->maximum(
            $regularStart,
            $schedule->expectedCheckOut,
        );
        $isSaturdayNight = $schedule->shift === 'night'
            && $schedule->expectedCheckIn->isSaturday();
        $overtimeHours = $isSaturdayNight
            ? $this->saturdayNightOvertimeHours(
                $schedule,
                $overtimeStart,
                $lastOut,
                $notes,
            )
            : $this->floorToHalfHour(
                $this->hoursBetween($overtimeStart, $lastOut),
            );

        if (! $isSaturdayNight) {
            $notes[] = 'Security: jam reguler mengikuti batas shift dan kelebihan setelah jadwal pulang dihitung lembur.';
        }

        return [$workedHours, $overtimeHours];
    }

    /**
     * @param  list<string>  $notes
     */
    private function saturdayNightOvertimeHours(
        AttendanceSchedule $schedule,
        CarbonImmutable $overtimeStart,
        CarbonImmutable $lastOut,
        array &$notes,
    ): float {
        $doubleRateEndsAt = $schedule->expectedCheckOut->setTime(5, 0);
        $doubleRateHours = $this->floorToHalfHour(
            $this->hoursBetween(
                $overtimeStart,
                $this->minimum($lastOut, $doubleRateEndsAt),
            ),
        );
        $singleRateHours = $this->floorToHalfHour(
            $this->hoursBetween(
                $this->maximum($overtimeStart, $doubleRateEndsAt),
                $lastOut,
            ),
        );
        $notes[] = 'Security Sabtu malam: lembur pukul 00:00-05:00 dikali 2, setelah 05:00 dikali 1.';

        return ($doubleRateHours * self::SaturdayNightDoubleOvertimeMultiplier)
            + ($singleRateHours * self::SaturdayNightSingleOvertimeMultiplier);
    }

    private function latestPunch(?CarbonImmutable ...$punches): ?CarbonImmutable
    {
        $latest = null;

        foreach ($punches as $punch) {
            if ($punch !== null && ($latest === null || $punch->greaterThan($latest))) {
                $latest = $punch;
            }
        }

        return $latest;
    }

    /**
     * @param  list<string>  $notes
     */
    private function overtimeHours(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $secondOut,
        ?CarbonImmutable $overtimeIn,
        ?CarbonImmutable $overtimeOut,
        array &$notes,
        bool &$requiresReview,
    ): float {
        $overtimeHours = 0.0;
        $overtimeBoundary = $this->maximum(
            $schedule->expectedCheckOut,
            $schedule->expectedOvertimeStart ?? $schedule->expectedCheckOut,
        );

        if ($overtimeOut !== null) {
            $overtimeStart = $this->roundOvertimeStart(
                $this->maximum(
                    $overtimeIn ?? $overtimeBoundary,
                    $overtimeBoundary,
                ),
            );
            $overtimeHours += $this->floorToHalfHour(
                $this->hoursBetween($overtimeStart, $overtimeOut),
            );
        } elseif ($overtimeIn !== null) {
            $notes[] = 'Punch masuk lembur ditemukan tanpa punch keluar lembur.';
            $requiresReview = true;
        }

        if ($secondOut !== null && $secondOut->greaterThan($overtimeBoundary)) {
            $overtimeHours += $this->floorToHalfHour(
                $this->hoursBetween($overtimeBoundary, $secondOut),
            );
            $notes[] = 'Checkout kedua melewati jam kerja; kelebihan waktu dihitung sebagai lembur.';
        }

        return $overtimeHours;
    }

    /**
     * @param  list<string>  $notes
     * @return array{0: float, 1: float}
     */
    private function qcAgingHours(
        AttendanceSchedule $schedule,
        CarbonImmutable $firstIn,
        ?CarbonImmutable $secondOut,
        ?CarbonImmutable $overtimeIn,
        ?CarbonImmutable $overtimeOut,
        array &$notes,
        bool &$requiresReview,
    ): array {
        $hasOvertimePair = $overtimeIn !== null && $overtimeOut !== null;
        $incompleteOvertimePair = ($overtimeIn === null) !== ($overtimeOut === null);
        $latestOut = $hasOvertimePair
            ? $overtimeOut
            : $this->latestPunch($secondOut, $overtimeOut);

        if ($incompleteOvertimePair) {
            $notes[] = 'Pasangan masuk dan keluar lembur QC Aging tidak lengkap.';
            $requiresReview = true;
        }

        if ($latestOut === null) {
            return [$schedule->standardWorkHours, 0.0];
        }

        if ($schedule->expectedCheckIn->isSaturday()) {
            $overtimeHours = $this->qcAgingSeparatedOvertimeHours(
                $schedule,
                $secondOut,
                $overtimeIn,
                $overtimeOut,
                $notes,
            );

            return [$schedule->standardWorkHours, $overtimeHours];
        }

        $isDayGroupOne = $schedule->shift === 'day'
            && $secondOut !== null
            && $secondOut->lessThan(
                $schedule->expectedCheckIn->startOfDay()->setTime(17, 0),
            );

        if ($isDayGroupOne) {
            return $this->qcAgingGroupOneHours(
                $schedule,
                $hasOvertimePair,
                $overtimeIn,
                $overtimeOut,
                'pagi',
                $notes,
            );
        }

        if ($schedule->shift === 'night') {
            $isNightGroupOne = $secondOut !== null
                && $secondOut->lessThan(
                    $schedule->expectedCheckOut->startOfDay()->setTime(5, 0),
                );

            if ($isNightGroupOne) {
                return $this->qcAgingGroupOneHours(
                    $schedule,
                    $hasOvertimePair,
                    $overtimeIn,
                    $overtimeOut,
                    'malam',
                    $notes,
                );
            }
        }

        if ($hasOvertimePair) {
            $overtimeHours = $this->qcAgingSeparatedOvertimeHours(
                $schedule,
                $secondOut,
                $overtimeIn,
                $overtimeOut,
                $notes,
            );

            return [$schedule->standardWorkHours, $overtimeHours];
        }

        $overtimeStart = $schedule->expectedCheckOut;
        $notes[] = 'QC Aging: lembur tanpa pasangan OT dihitung mulai '
            .$overtimeStart->format('H:i').'.';

        $overtimeHours = $this->floorToHalfHour(
            $this->hoursBetween($overtimeStart, $latestOut),
        );

        return [$schedule->standardWorkHours, $overtimeHours];
    }

    /**
     * @param  list<string>  $notes
     */
    private function qcAgingSeparatedOvertimeHours(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $secondOut,
        ?CarbonImmutable $overtimeIn,
        ?CarbonImmutable $overtimeOut,
        array &$notes,
    ): float {
        $segments = [];

        if ($secondOut !== null && $secondOut->greaterThan($schedule->expectedCheckOut)) {
            $segments[] = [
                'start' => $schedule->expectedCheckOut,
                'end' => $secondOut,
            ];
            $notes[] = 'QC Aging: second out setelah jadwal pulang dihitung lembur mulai '
                .$schedule->expectedCheckOut->format('H:i').'.';
        }

        if ($overtimeIn !== null && $overtimeOut !== null) {
            $overtimeStart = $this->roundOvertimeStart($overtimeIn);
            $segments[] = [
                'start' => $overtimeStart,
                'end' => $overtimeOut,
            ];
            $notes[] = 'QC Aging: pasangan OT dihitung terpisah mulai '
                .$overtimeStart->format('H:i').'.';
        }

        usort(
            $segments,
            fn (array $first, array $second): int => $first['start']->getTimestamp()
                <=> $second['start']->getTimestamp(),
        );

        $overtimeHours = 0.0;
        $currentStart = null;
        $currentEnd = null;

        foreach ($segments as $segment) {
            if ($segment['end']->lessThanOrEqualTo($segment['start'])) {
                continue;
            }

            if ($currentStart === null || $currentEnd === null) {
                $currentStart = $segment['start'];
                $currentEnd = $segment['end'];

                continue;
            }

            if ($segment['start']->lessThanOrEqualTo($currentEnd)) {
                $currentEnd = $this->maximum($currentEnd, $segment['end']);

                continue;
            }

            $overtimeHours += $this->floorToHalfHour(
                $this->hoursBetween($currentStart, $currentEnd),
            );
            $currentStart = $segment['start'];
            $currentEnd = $segment['end'];
        }

        if ($currentStart !== null && $currentEnd !== null) {
            $overtimeHours += $this->floorToHalfHour(
                $this->hoursBetween($currentStart, $currentEnd),
            );
        }

        return $overtimeHours;
    }

    /**
     * @param  list<string>  $notes
     * @return array{0: float, 1: float}
     */
    private function qcAgingGroupOneHours(
        AttendanceSchedule $schedule,
        bool $hasOvertimePair,
        ?CarbonImmutable $overtimeIn,
        ?CarbonImmutable $overtimeOut,
        string $shiftLabel,
        array &$notes,
    ): array {
        $baseWorkedHours = min(7.0, $schedule->standardWorkHours);
        $workedHours = $baseWorkedHours;
        $overtimeHours = 0.0;
        $subsidyHours = 0.0;

        if ($hasOvertimePair) {
            $overtimeStart = $this->roundOvertimeStart(
                $overtimeIn,
            );
            $overtimeHours = $this->floorToHalfHour(
                $this->hoursBetween($overtimeStart, $overtimeOut),
            );
            $subsidyHours = min(
                1.0,
                $overtimeHours,
                max(0.0, $schedule->standardWorkHours - $baseWorkedHours),
            );
            $workedHours += $subsidyHours;
            $overtimeHours -= $subsidyHours;
            $notes[] = "QC Aging kelompok 1 {$shiftLabel}: {$subsidyHours} jam OT dipindahkan ke jam kerja.";
        } else {
            $notes[] = "QC Aging kelompok 1 {$shiftLabel}: kerja dihitung 7 jam.";
        }

        return [$workedHours, $overtimeHours];
    }

    /**
     * @param  list<string>  $notes
     */
    private function nightShiftAllowance(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $firstOut,
        ?CarbonImmutable $secondOut,
        ?CarbonImmutable $overtimeOut,
        float $workedHours,
        array &$notes,
    ): float {
        if ($schedule->shift !== 'night' || $workedHours <= 0) {
            return 0.0;
        }

        if ($schedule->profile === 'security') {
            $lastOut = $secondOut ?? $firstOut;
            $securityCutoff = $schedule->expectedCheckIn->isSaturday()
                ? $schedule->expectedCheckOut
                : $schedule->expectedCheckOut->setTime(5, 0);

            if ($lastOut === null || $lastOut->lessThan($securityCutoff)) {
                $notes[] = 'Allowance shift malam tidak diberikan karena checkout sebelum batas Security.';

                return 0.0;
            }

            return 1.0;
        }

        if ($schedule->profile === 'qc_aging') {
            $lastOut = $this->latestPunch($firstOut, $secondOut, $overtimeOut);

            if ($lastOut === null || $lastOut->lessThan($schedule->expectedCheckOut)) {
                $notes[] = 'Allowance shift malam tidak diberikan karena checkout sebelum jadwal pulang.';

                return 0.0;
            }
        }

        return 1.0;
    }

    private function roundOvertimeStart(CarbonImmutable $overtimeStart): CarbonImmutable
    {
        $minutes = ($overtimeStart->hour * 60) + $overtimeStart->minute;
        $halfHourSlotStartsAt = intdiv($minutes, 30) * 30;
        $minutesAfterSlot = $minutes - $halfHourSlotStartsAt;
        $toleranceMinutes = $this->policySettings?->toleranceMinutes()
            ?? $this->fallbackToleranceMinutes();
        $roundedMinutes = $minutesAfterSlot <= $toleranceMinutes
            ? $halfHourSlotStartsAt
            : $halfHourSlotStartsAt + 30;

        return $overtimeStart->startOfDay()->addMinutes($roundedMinutes);
    }

    private function fallbackToleranceMinutes(): int
    {
        try {
            return (int) config('attendance.tolerance_minutes');
        } catch (\Throwable) {
            return AttendancePolicySettings::DEFAULT_TOLERANCE_MINUTES;
        }
    }

    private function hoursBetween(CarbonImmutable $start, CarbonImmutable $end): float
    {
        if ($end->lessThanOrEqualTo($start)) {
            return 0.0;
        }

        return ($end->getTimestamp() - $start->getTimestamp()) / 3600;
    }

    private function floorToHalfHour(float $hours): float
    {
        return floor(($hours + 0.000001) * 2) / 2;
    }

    private function floorRegularHours(AttendanceSchedule $schedule, float $hours): float
    {
        $hours = max(0.0, $hours);

        if ($schedule->shift === 'day' && $schedule->expectedCheckIn->isFriday()) {
            return $this->floorToHalfHour($hours);
        }

        return (float) floor($hours + 0.000001);
    }

    private function minimum(CarbonImmutable $first, CarbonImmutable $second): CarbonImmutable
    {
        return $first->lessThan($second) ? $first : $second;
    }

    private function maximum(CarbonImmutable $first, CarbonImmutable $second): CarbonImmutable
    {
        return $first->greaterThan($second) ? $first : $second;
    }

    /**
     * @param  list<string>  $notes
     * @return array{
     *     worked_hours: float,
     *     overtime_hours: float,
     *     holiday_worked_hours: float,
     *     holiday_overtime_hours: float,
     *     night_shift_allowance: float,
     *     requires_review: bool,
     *     is_half_day: bool,
     *     notes: list<string>
     * }
     */
    private function emptyResult(bool $requiresReview = false, array $notes = []): array
    {
        return [
            'worked_hours' => 0.0,
            'overtime_hours' => 0.0,
            'holiday_worked_hours' => 0.0,
            'holiday_overtime_hours' => 0.0,
            'night_shift_allowance' => 0.0,
            'requires_review' => $requiresReview,
            'is_half_day' => false,
            'is_two_punch_break_exit' => false,
            'notes' => $notes,
        ];
    }
}
