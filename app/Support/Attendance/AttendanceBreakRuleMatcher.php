<?php

namespace App\Support\Attendance;

use Carbon\CarbonImmutable;

class AttendanceBreakRuleMatcher
{
    /**
     * @return array{sequence: int, out: CarbonImmutable, in: CarbonImmutable}|null
     */
    public function match(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $firstOut,
        ?CarbonImmutable $secondIn = null,
    ): ?array {
        if ($firstOut === null || $schedule->breakRules === []) {
            return null;
        }

        $earliestBreak = $this->earliestBreakRule($schedule);

        if ($earliestBreak !== null && $firstOut->lessThan($earliestBreak['out'])) {
            return $earliestBreak;
        }

        $forcedSequence = $this->qcAgingDaySequence(
            $schedule,
            $firstOut,
        );

        if ($forcedSequence !== null) {
            $rule = $schedule->breakRules[$forcedSequence - 1] ?? null;

            if (is_array($rule) && isset($rule['out'], $rule['in'])) {
                $expectedOut = $this->expectedOut($schedule, $rule);
                $expectedIn = $this->expectedIn($rule, $expectedOut);

                return [
                    'sequence' => $forcedSequence,
                    'out' => $expectedOut,
                    'in' => $expectedIn,
                ];
            }
        }

        $bestMatch = null;
        $bestTotalDistance = null;
        $bestOutDistance = null;
        $bestInDistance = null;
        $bestFirstOutMatch = null;
        $bestFirstOutDistance = null;
        $graceSeconds = $this->breakWindowGraceMinutes() * 60;

        foreach (array_values($schedule->breakRules) as $index => $rule) {
            if (! is_array($rule) || ! isset($rule['out'], $rule['in'])) {
                continue;
            }

            $expectedOut = $this->expectedOut($schedule, $rule);
            $expectedIn = $this->expectedIn($rule, $expectedOut);
            $windowStartsAt = $expectedOut->getTimestamp() - $graceSeconds;
            $windowEndsAt = $expectedIn->getTimestamp() + $graceSeconds;
            $firstOutTimestamp = $firstOut->getTimestamp();

            if (
                $firstOutTimestamp < $windowStartsAt
                || $firstOutTimestamp > $windowEndsAt
            ) {
                continue;
            }

            $outDistance = abs($firstOutTimestamp - $expectedOut->getTimestamp());

            if (
                $bestFirstOutDistance === null
                || $outDistance < $bestFirstOutDistance
            ) {
                $bestFirstOutMatch = [
                    'sequence' => $index + 1,
                    'out' => $expectedOut,
                    'in' => $expectedIn,
                ];
                $bestFirstOutDistance = $outDistance;
            }

            if (
                $secondIn !== null
                && (
                    $secondIn->getTimestamp() < $windowStartsAt
                    || $secondIn->getTimestamp() > $windowEndsAt
                )
            ) {
                continue;
            }

            $inDistance = $secondIn === null
                ? $outDistance
                : abs($secondIn->getTimestamp() - $expectedIn->getTimestamp());
            $totalDistance = $outDistance + $inDistance;

            if (
                $bestTotalDistance === null
                || $totalDistance < $bestTotalDistance
                || (
                    $totalDistance === $bestTotalDistance
                    && ($bestOutDistance === null || $outDistance < $bestOutDistance)
                )
                || (
                    $totalDistance === $bestTotalDistance
                    && $outDistance === $bestOutDistance
                    && ($bestInDistance === null || $inDistance < $bestInDistance)
                )
            ) {
                $bestMatch = [
                    'sequence' => $index + 1,
                    'out' => $expectedOut,
                    'in' => $expectedIn,
                ];
                $bestTotalDistance = $totalDistance;
                $bestOutDistance = $outDistance;
                $bestInDistance = $inDistance;
            }
        }

        return $bestMatch ?? $bestFirstOutMatch;
    }

    /**
     * @return array{sequence: int, out: CarbonImmutable, in: CarbonImmutable}|null
     */
    public function nearestReturn(
        AttendanceSchedule $schedule,
        ?CarbonImmutable $secondIn,
    ): ?array {
        if ($secondIn === null || $schedule->breakRules === []) {
            return null;
        }

        $bestMatch = null;
        $bestDistance = null;

        foreach (array_values($schedule->breakRules) as $index => $rule) {
            if (! is_array($rule) || ! isset($rule['out'], $rule['in'])) {
                continue;
            }

            $expectedOut = $this->expectedOut($schedule, $rule);
            $expectedIn = $this->expectedIn($rule, $expectedOut);
            $distance = abs($secondIn->getTimestamp() - $expectedIn->getTimestamp());

            if ($bestDistance === null || $distance < $bestDistance) {
                $bestMatch = [
                    'sequence' => $index + 1,
                    'out' => $expectedOut,
                    'in' => $expectedIn,
                ];
                $bestDistance = $distance;
            }
        }

        return $bestMatch;
    }

    private function breakWindowGraceMinutes(): int
    {
        try {
            return max(0, (int) config('attendance.break_window_grace_minutes', 45));
        } catch (\Throwable) {
            return 45;
        }
    }

    public function earliestBreakOut(AttendanceSchedule $schedule): ?CarbonImmutable
    {
        $earliestBreak = $this->earliestBreakRule($schedule);

        if ($earliestBreak !== null) {
            return $earliestBreak['out'];
        }

        if ($schedule->breakWindowStart === null) {
            return null;
        }

        $breakStartsAt = $schedule->expectedCheckIn
            ->startOfDay()
            ->setTimeFromTimeString($schedule->breakWindowStart);

        return $breakStartsAt->lessThan($schedule->expectedCheckIn)
            ? $breakStartsAt->addDay()
            : $breakStartsAt;
    }

    /**
     * @return array{sequence: int, out: CarbonImmutable, in: CarbonImmutable}|null
     */
    private function earliestBreakRule(AttendanceSchedule $schedule): ?array
    {
        $earliestBreak = null;

        foreach (array_values($schedule->breakRules) as $index => $rule) {
            if (! is_array($rule) || ! isset($rule['out'], $rule['in'])) {
                continue;
            }

            $expectedOut = $this->expectedOut($schedule, $rule);

            if (
                $earliestBreak !== null
                && ! $expectedOut->lessThan($earliestBreak['out'])
            ) {
                continue;
            }

            $earliestBreak = [
                'sequence' => $index + 1,
                'out' => $expectedOut,
                'in' => $this->expectedIn($rule, $expectedOut),
            ];
        }

        return $earliestBreak;
    }

    private function qcAgingDaySequence(
        AttendanceSchedule $schedule,
        CarbonImmutable $firstOut,
    ): ?int {
        if (
            $schedule->profile !== 'qc_aging'
            || $schedule->shift !== 'day'
            || $schedule->expectedCheckIn->isFriday()
        ) {
            return null;
        }

        $dayStart = $schedule->expectedCheckIn->startOfDay();
        $firstOutBandStartsAt = $dayStart->setTime(11, 0);
        $firstOutBandEndsAt = $dayStart->setTime(12, 0);

        if (
            $firstOut->lessThan($firstOutBandStartsAt)
            || $firstOut->greaterThanOrEqualTo($firstOutBandEndsAt)
        ) {
            return null;
        }

        return 1;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function expectedOut(
        AttendanceSchedule $schedule,
        array $rule,
    ): CarbonImmutable {
        $baseDate = $schedule->expectedCheckIn->startOfDay();
        $dayOffset = (int) ($rule['out_day_offset'] ?? 0);
        $expectedOut = $baseDate
            ->addDays($dayOffset)
            ->setTimeFromTimeString((string) $rule['out']);

        return $expectedOut->lessThan($schedule->expectedCheckIn)
            ? $expectedOut->addDay()
            : $expectedOut;
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function expectedIn(
        array $rule,
        CarbonImmutable $expectedOut,
    ): CarbonImmutable {
        $dayOffset = (int) ($rule['in_day_offset'] ?? 0);
        $expectedIn = $expectedOut->startOfDay()
            ->addDays($dayOffset)
            ->setTimeFromTimeString((string) $rule['in']);

        return $expectedIn->lessThanOrEqualTo($expectedOut)
            ? $expectedIn->addDay()
            : $expectedIn;
    }
}
