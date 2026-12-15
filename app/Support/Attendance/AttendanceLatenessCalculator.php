<?php

namespace App\Support\Attendance;

use Carbon\CarbonImmutable;

class AttendanceLatenessCalculator
{
    public function __construct(
        private AttendancePolicySettings $policySettings,
        private AttendanceTimeCalculator $timeCalculator,
    ) {}

    /**
     * @return array{
     *     tolerance_minutes: int,
     *     first_in_minutes: int,
     *     first_out_early_minutes: int,
     *     second_in_minutes: int,
     *     second_out_early_minutes: int,
     *     arrival_late_minutes: int,
     *     total_minutes: int,
     *     penalty_hours: int,
     *     is_late: bool,
     *     notes: list<string>
     * }
     */
    public function calculate(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $firstIn,
        ?CarbonImmutable $firstOut,
        ?CarbonImmutable $secondIn,
        ?CarbonImmutable $secondOut,
        bool $ignoreLateness = false,
    ): array {
        if ($ignoreLateness) {
            return [
                'tolerance_minutes' => $this->policySettings->toleranceMinutes(),
                'first_in_minutes' => 0,
                'first_out_early_minutes' => 0,
                'second_in_minutes' => 0,
                'second_out_early_minutes' => 0,
                'arrival_late_minutes' => 0,
                'total_minutes' => 0,
                'penalty_hours' => 0,
                'is_late' => false,
                'notes' => [],
            ];
        }

        $checkoutLatenessBoundary = $schedule->expectedCheckOut;

        if ($schedule->profile === 'qc_aging' && ! $schedule->expectedCheckIn->isSaturday()) {
            $checkoutLatenessBoundary = $schedule->shift === 'night'
                ? $schedule->expectedCheckOut->startOfDay()->setTime(4, 0)
                : $schedule->expectedCheckIn->startOfDay()->setTime(16, 0);
        }

        $toleranceMinutes = $this->policySettings->toleranceMinutes();
        $firstInMinutes = $this->toleratedLateMinutes(
            $schedule->expectedCheckIn,
            $firstIn,
            $toleranceMinutes,
        );
        $firstOutEarlyMinutes = $this->outEarlyMinutes($schedule, $firstOut);
        $matchedBreak = $this->timeCalculator->matchingBreakRule(
            $schedule,
            $firstOut,
            $secondIn,
        );
        $expectedBreakReturn = $matchedBreak['in']
            ?? $this->timeCalculator->expectedBreakReturnTime(
                $schedule,
                $firstOut,
            );
        $firstOutEarlyMinutes = $matchedBreak === null
            ? $firstOutEarlyMinutes
            : max(
                0,
                (int) round(
                    ($matchedBreak['out']->getTimestamp() - $firstOut->getTimestamp()) / 60,
                ),
            );
        $secondInMinutes = $this->toleratedLateMinutes(
            $expectedBreakReturn,
            $secondIn,
            $toleranceMinutes,
        );
        $secondOutEarlyMinutes = $schedule->profile === 'security'
            ? 0
            : $this->checkoutEarlyMinutes(
                $checkoutLatenessBoundary,
                $secondOut,
            );
        $totalMinutes = $firstInMinutes
            + $firstOutEarlyMinutes
            + $secondInMinutes
            + $secondOutEarlyMinutes;
        $arrivalLateMinutes = $firstInMinutes + $secondInMinutes;
        $notes = [];

        if ($firstInMinutes > 0) {
            $notes[] = "Terlambat masuk {$firstInMinutes} menit.";
        }

        if ($firstOutEarlyMinutes > 0) {
            $notes[] = "Keluar istirahat {$firstOutEarlyMinutes} menit lebih awal.";
        }

        if ($secondInMinutes > 0) {
            $notes[] = "Terlambat masuk istirahat {$secondInMinutes} menit.";
        }

        if ($secondOutEarlyMinutes > 0) {
            $notes[] = "Checkout {$secondOutEarlyMinutes} menit lebih awal.";
        }

        return [
            'tolerance_minutes' => $toleranceMinutes,
            'first_in_minutes' => $firstInMinutes,
            'first_out_early_minutes' => $firstOutEarlyMinutes,
            'second_in_minutes' => $secondInMinutes,
            'second_out_early_minutes' => $secondOutEarlyMinutes,
            'arrival_late_minutes' => $arrivalLateMinutes,
            'total_minutes' => $totalMinutes,
            'penalty_hours' => $totalMinutes > 0 ? (int) ceil($totalMinutes / 60) : 0,
            'is_late' => $totalMinutes > 0,
            'notes' => $notes,
        ];
    }

    private function toleratedLateMinutes(
        ?CarbonImmutable $expected,
        ?CarbonImmutable $actual,
        int $toleranceMinutes,
    ): int {
        if ($expected === null || $actual === null) {
            return 0;
        }

        $lateMinutes = max(
            0,
            (int) round(($actual->getTimestamp() - $expected->getTimestamp()) / 60),
        );

        return $lateMinutes > $toleranceMinutes ? $lateMinutes : 0;
    }

    private function outEarlyMinutes(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $firstOut,
    ): int {
        if ($firstOut === null || $schedule->breakWindowStart === null) {
            return 0;
        }

        $breakStartsAt = $schedule->expectedCheckIn
            ->startOfDay()
            ->setTimeFromTimeString($schedule->breakWindowStart);

        return max(
            0,
            (int) round(($breakStartsAt->getTimestamp() - $firstOut->getTimestamp()) / 60),
        );
    }

    private function checkoutEarlyMinutes(
        CarbonImmutable $expectedCheckOut,
        ?CarbonImmutable $secondOut,
    ): int {
        if ($secondOut === null) {
            return 0;
        }

        return max(
            0,
            (int) round(($expectedCheckOut->getTimestamp() - $secondOut->getTimestamp()) / 60),
        );
    }
}
