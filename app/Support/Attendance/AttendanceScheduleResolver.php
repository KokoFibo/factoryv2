<?php

namespace App\Support\Attendance;

use App\Models\Karyawan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;

class AttendanceScheduleResolver
{
    public function __construct(
        private ?SpecialWorkScheduleResolver $specialWorkScheduleResolver = null,
        private ?NationalHolidayResolver $nationalHolidayResolver = null,
        private ?CalendarOverrideResolver $calendarOverrideResolver = null,
        private ?RegularWorkScheduleResolver $regularWorkScheduleResolver = null,
        private ?CalendarOverrideWorkScheduleResolver $calendarOverrideWorkScheduleResolver = null,
    ) {}

    public function resolve(
        Karyawan $karyawan,
        CarbonImmutable $attendanceDate,
        CarbonImmutable $firstPunch,
        ?CarbonImmutable $checkoutReference = null,
    ): AttendanceSchedule {
        $profile = $this->profileFor($karyawan);
        $calendarOverride = $this->calendarOverrideResolver?->findFor(
            $karyawan,
            $attendanceDate,
        );
        $nationalHoliday = $this->nationalHolidayResolver?->findFor($attendanceDate);
        $isHolidayPay = $calendarOverride?->is_holiday_pay
            ?? ($nationalHoliday !== null || $attendanceDate->isSunday());
        $dayKey = $calendarOverride?->schedule_day_type
            ?? ($isHolidayPay
                ? 'sunday_thursday'
                : $this->dayKey($attendanceDate));
        $profileConfig = config("attendance.profiles.{$profile}");
        $regularScheduleResolver = $this->regularWorkScheduleResolver
            ??= new RegularWorkScheduleResolver;
        $overrideWorkScheduleResolver = $this->calendarOverrideWorkScheduleResolver
            ??= new CalendarOverrideWorkScheduleResolver;
        $overrideWorkSchedules = [];
        $hasOverrideWorkSchedules = false;
        $overrideWorkSchedule = null;
        $regularSchedule = null;

        if ($calendarOverride !== null && $calendarOverride->schedule_day_type !== null) {
            foreach (['day', 'night'] as $candidateShift) {
                $schedule = $overrideWorkScheduleResolver->findFor(
                    $calendarOverride,
                    $profile,
                    $dayKey,
                    $candidateShift,
                    $karyawan->company_id,
                    $karyawan->directorate_id,
                    $karyawan->department_id,
                );
                $overrideWorkSchedules[$candidateShift] = $schedule;
                $hasOverrideWorkSchedules = $hasOverrideWorkSchedules || $schedule !== null;
            }
        }

        if ($hasOverrideWorkSchedules) {
            $regularWorkSchedules = [];
            $effectiveCheckIns = [];
            $effectiveCheckOuts = [];

            foreach (['day', 'night'] as $candidateShift) {
                $regularWorkSchedules[$candidateShift] = $regularScheduleResolver->findFor(
                    $profile,
                    $dayKey,
                    $candidateShift,
                    $attendanceDate,
                    $karyawan->company_id,
                    $karyawan->directorate_id,
                    $karyawan->department_id,
                );
                $effectiveCheckIns[$candidateShift] = $overrideWorkSchedules[$candidateShift]?->check_in
                    ?? $regularWorkSchedules[$candidateShift]?->check_in
                    ?? data_get($profileConfig, "days.{$dayKey}.{$candidateShift}.check_in");
                $effectiveCheckOuts[$candidateShift] = $overrideWorkSchedules[$candidateShift]?->check_out
                    ?? $regularWorkSchedules[$candidateShift]?->check_out
                    ?? data_get($profileConfig, "days.{$dayKey}.{$candidateShift}.check_out");
            }

            $shift = $this->closestShift(
                $profileConfig,
                $dayKey,
                $firstPunch,
                $effectiveCheckIns,
                $checkoutReference,
                $effectiveCheckOuts,
            );
            $overrideWorkSchedule = $overrideWorkSchedules[$shift] ?? null;
            $regularSchedule = $regularWorkSchedules[$shift] ?? null;
        } else {
            $closestRegularSchedule = $regularScheduleResolver->findClosestFor(
                $profile,
                $dayKey,
                $attendanceDate,
                $firstPunch,
                $karyawan->company_id,
                $karyawan->directorate_id,
                $karyawan->department_id,
                $checkoutReference,
            );
            $shift = $closestRegularSchedule?->shift
                ?? $this->closestShift(
                    $profileConfig,
                    $dayKey,
                    $firstPunch,
                    [],
                    $checkoutReference,
                );
            $regularSchedule = $closestRegularSchedule?->shift === $shift
                ? $closestRegularSchedule
                : $regularScheduleResolver->findFor(
                    $profile,
                    $dayKey,
                    $shift,
                    $attendanceDate,
                    $karyawan->company_id,
                    $karyawan->directorate_id,
                    $karyawan->department_id,
                );
        }

        $shiftConfig = data_get($profileConfig, "days.{$dayKey}.{$shift}");
        $specialSchedule = $this->specialWorkScheduleResolver?->findFor(
            $profile,
            $dayKey,
            $shift,
            $attendanceDate,
            $karyawan->company_id,
            $karyawan->directorate_id,
            $karyawan->department_id,
        );

        if (
            ! is_array($profileConfig)
            || (
                ! is_array($shiftConfig)
                && $overrideWorkSchedule === null
                && $specialSchedule === null
                && $regularSchedule === null
            )
        ) {
            throw new RuntimeException('Konfigurasi jadwal absensi tidak lengkap.');
        }

        $scheduleSource = $overrideWorkSchedule ?? $specialSchedule ?? $regularSchedule;
        $checkOutDayOffset = $scheduleSource
            ? $scheduleSource->check_out_day_offset
            : (int) ($shiftConfig['check_out_day_offset'] ?? 0);
        $reviewNotes = [];
        $requiresReview = ($profileConfig['requires_review'] ?? false) === true;

        if ($requiresReview) {
            $reviewNotes[] = (string) ($profileConfig['review_note'] ?? 'Jadwal perlu ditinjau.');
        }

        if ($overrideWorkSchedule !== null) {
            $reviewNotes[] = 'Menggunakan pengecualian jam kerja kalender untuk tanggal ini.';
        } elseif ($specialSchedule !== null) {
            $reviewNotes[] = "Menggunakan jadwal khusus: {$specialSchedule->name}.";
        }

        if ($calendarOverride !== null) {
            $overrideLabel = $calendarOverride->name ?: 'Pengecualian kalender perusahaan';
            $reviewNotes[] = $isHolidayPay
                ? "Kalender perusahaan: {$overrideLabel}; kerja libur dihitung x2."
                : "Kalender perusahaan: {$overrideLabel}; diperlakukan sebagai hari kerja.";
        }

        if ($nationalHoliday !== null && $isHolidayPay) {
            $reviewNotes[] = "Kerja pada hari libur: {$nationalHoliday->name}.";
        }

        $holidayName = null;

        if ($isHolidayPay) {
            $holidayName = $calendarOverride?->name ?? $nationalHoliday?->name;

            if ($holidayName === null && ! $attendanceDate->isSunday()) {
                $holidayName = 'Hari libur perusahaan';
            }
        }

        $expectedCheckIn = $attendanceDate->setTimeFromTimeString(
            $scheduleSource?->check_in ?? $shiftConfig['check_in'],
        );
        $expectedCheckOut = $attendanceDate
            ->addDays($checkOutDayOffset)
            ->setTimeFromTimeString($scheduleSource?->check_out ?? $shiftConfig['check_out']);
        $standardWorkHours = (float) (
            $scheduleSource?->standard_work_hours
            ?? $shiftConfig['standard_hours']
            ?? 8
        );
        $expectedGrossHours = ($expectedCheckOut->getTimestamp() - $expectedCheckIn->getTimestamp()) / 3600;
        $breakHours = $scheduleSource === null
            ? (float) ($shiftConfig['break_hours'] ?? max(0, $expectedGrossHours - $standardWorkHours))
            : max(0, $expectedGrossHours - $standardWorkHours);
        $specialBreakRules = $specialSchedule?->relationLoaded('breaks')
            ? $specialSchedule->breaks
                ->map(fn ($break): array => [
                    'out' => substr((string) $break->break_out, 0, 5),
                    'in' => substr((string) $break->break_in, 0, 5),
                    'out_day_offset' => (int) $break->break_out_day_offset,
                    'in_day_offset' => (int) $break->break_in_day_offset,
                ])
                ->values()
                ->all()
            : [];
        $overrideBreakRules = $overrideWorkSchedule?->relationLoaded('breaks')
            ? $overrideWorkSchedule->breaks
                ->map(fn ($break): array => [
                    'out' => substr((string) $break->break_out, 0, 5),
                    'in' => substr((string) $break->break_in, 0, 5),
                    'out_day_offset' => (int) $break->break_out_day_offset,
                    'in_day_offset' => (int) $break->break_in_day_offset,
                ])
                ->values()
                ->all()
            : [];
        $regularBreakRules = $regularSchedule?->relationLoaded('breaks')
            ? $regularSchedule->breaks
                ->map(fn ($break): array => [
                    'out' => substr((string) $break->break_out, 0, 5),
                    'in' => substr((string) $break->break_in, 0, 5),
                    'out_day_offset' => (int) $break->break_out_day_offset,
                    'in_day_offset' => (int) $break->break_in_day_offset,
                ])
                ->values()
                ->all()
            : [];
        $breakRules = $overrideWorkSchedule !== null
            ? $overrideBreakRules
            : ($specialBreakRules !== []
            ? $specialBreakRules
            : ($regularSchedule !== null
                ? $regularBreakRules
                : (is_array($shiftConfig['break_rules'] ?? null) ? $shiftConfig['break_rules'] : [])));
        $breakWindow = $breakRules !== []
            ? $this->breakWindow($expectedCheckIn, $breakRules)
            : ($scheduleSource === null ? ($shiftConfig['break_window'] ?? null) : null);
        $overtimeStartsAt = $overrideWorkSchedule !== null
            ? $overrideWorkSchedule->overtime_starts_at
            : ($specialSchedule?->overtime_starts_at ?? $regularSchedule?->overtime_starts_at);
        $overtimeEndsAt = $overrideWorkSchedule !== null
            ? $overrideWorkSchedule->overtime_ends_at
            : ($specialSchedule?->overtime_ends_at ?? $regularSchedule?->overtime_ends_at);
        $expectedOvertimeStart = $this->relativeTime(
            $attendanceDate,
            $overtimeStartsAt,
            $expectedCheckOut,
        );
        $expectedOvertimeEnd = $this->relativeTime(
            $attendanceDate,
            $overtimeEndsAt,
            $expectedOvertimeStart ?? $expectedCheckOut,
        );
        $earlyCheckoutCutoffConfig = data_get(
            $profileConfig,
            "early_checkout_cutoffs.{$shift}",
        );
        $earlyCheckoutCutoff = is_array($earlyCheckoutCutoffConfig)
            && isset($earlyCheckoutCutoffConfig['time'])
                ? $attendanceDate
                    ->addDays((int) ($earlyCheckoutCutoffConfig['day_offset'] ?? 0))
                    ->setTimeFromTimeString((string) $earlyCheckoutCutoffConfig['time'])
                : null;

        return new AttendanceSchedule(
            profile: $profile,
            profileLabel: (string) $profileConfig['label'],
            shift: $shift,
            expectedCheckIn: $expectedCheckIn,
            expectedCheckOut: $expectedCheckOut,
            standardWorkHours: $standardWorkHours,
            isHolidayPay: $isHolidayPay,
            holidayName: $holidayName,
            expectedPunchCount: $scheduleSource?->expected_punch_count
                ?? (int) $profileConfig['expected_punch_count'],
            requiresReview: $requiresReview,
            reviewNotes: $reviewNotes,
            calendarOverrideId: $calendarOverride?->id,
            calendarOverrideName: $calendarOverride?->name,
            breakHours: $breakHours,
            breakWindowStart: is_array($breakWindow) ? ($breakWindow[0] ?? null) : null,
            breakWindowEnd: is_array($breakWindow) ? ($breakWindow[1] ?? null) : null,
            specialScheduleName: $overrideWorkSchedule === null ? $specialSchedule?->name : null,
            breakRules: $breakRules,
            expectedOvertimeStart: $expectedOvertimeStart,
            expectedOvertimeEnd: $expectedOvertimeEnd,
            punchRequirementOverride: in_array(
                $specialSchedule?->expected_punch_count,
                [2, 4],
                true,
            )
                ? (int) $specialSchedule->expected_punch_count
                : null,
            earlyCheckoutCutoff: $earlyCheckoutCutoff,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $breakRules
     * @return array{0: string, 1: string}|null
     */
    private function breakWindow(
        CarbonImmutable $expectedCheckIn,
        array $breakRules,
    ): ?array {
        $matcher = new AttendanceBreakRuleMatcher;
        $schedule = new AttendanceSchedule(
            profile: 'general',
            profileLabel: 'Produksi / Umum',
            shift: 'day',
            expectedCheckIn: $expectedCheckIn,
            expectedCheckOut: $expectedCheckIn->addHours(8),
            standardWorkHours: 8,
            isHolidayPay: false,
            holidayName: null,
            expectedPunchCount: 4,
            requiresReview: false,
            breakRules: $breakRules,
        );
        $windows = [];

        foreach ($breakRules as $rule) {
            if (! is_array($rule) || ! isset($rule['out'])) {
                continue;
            }

            $matched = $matcher->match($schedule, $this->expectedOutForRule($expectedCheckIn, $rule));

            if ($matched !== null) {
                $windows[] = $matched;
            }
        }

        if ($windows === []) {
            return null;
        }

        $start = collect($windows)
            ->sortBy(fn (array $window): int => $window['out']->getTimestamp())
            ->first();
        $end = collect($windows)
            ->sortByDesc(fn (array $window): int => $window['in']->getTimestamp())
            ->first();

        return [
            $start['out']->format('H:i'),
            $end['in']->format('H:i'),
        ];
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function expectedOutForRule(
        CarbonImmutable $expectedCheckIn,
        array $rule,
    ): CarbonImmutable {
        $expectedOut = $expectedCheckIn->startOfDay()
            ->addDays((int) ($rule['out_day_offset'] ?? 0))
            ->setTimeFromTimeString((string) $rule['out']);

        return $expectedOut->lessThan($expectedCheckIn)
            ? $expectedOut->addDay()
            : $expectedOut;
    }

    private function relativeTime(
        CarbonImmutable $attendanceDate,
        ?string $time,
        CarbonImmutable $notBefore,
    ): ?CarbonImmutable {
        if ($time === null || $time === '') {
            return null;
        }

        $dateTime = $attendanceDate->setTimeFromTimeString($time);

        return $dateTime->lessThan($notBefore) ? $dateTime->addDay() : $dateTime;
    }

    private function closestShift(
        mixed $profileConfig,
        string $dayKey,
        CarbonImmutable $firstPunch,
        array $checkIns = [],
        ?CarbonImmutable $checkoutReference = null,
        array $checkOuts = [],
    ): string {
        $firstPunchMinutes = ($firstPunch->hour * 60) + $firstPunch->minute;
        $checkoutReferenceMinutes = $checkoutReference === null
            ? null
            : ($checkoutReference->hour * 60) + $checkoutReference->minute;
        $closestShift = 'day';
        $closestDistance = null;

        foreach (['day', 'night'] as $shift) {
            $time = $checkoutReferenceMinutes === null
                ? ($checkIns[$shift]
                    ?? data_get($profileConfig, "days.{$dayKey}.{$shift}.check_in"))
                : ($checkOuts[$shift]
                    ?? data_get($profileConfig, "days.{$dayKey}.{$shift}.check_out"));

            if (! is_string($time)) {
                continue;
            }

            [$hour, $minute] = array_map('intval', explode(':', $time, 2));
            $timeMinutes = ($hour * 60) + $minute;
            $referenceMinutes = $checkoutReferenceMinutes ?? $firstPunchMinutes;
            $distance = abs($referenceMinutes - $timeMinutes);

            // Compare on a 24-hour circle so shifts crossing midnight remain valid.
            $distance = min($distance, 1440 - $distance);

            if ($closestDistance === null || $distance < $closestDistance) {
                $closestShift = $shift;
                $closestDistance = $distance;
            }
        }

        return $closestShift;
    }

    private function profileFor(Karyawan $karyawan): string
    {
        $department = Str::lower((string) $karyawan->department?->name);
        $position = Str::lower((string) $karyawan->jabatan?->name);

        if (Str::contains($department, 'security') || Str::contains($position, 'security')) {
            return 'security';
        }

        if (Str::contains($position, 'qc aging')) {
            return 'qc_aging';
        }

        return 'general';
    }

    private function dayKey(CarbonImmutable $attendanceDate): string
    {
        if ($attendanceDate->isFriday()) {
            return 'friday';
        }

        if ($attendanceDate->isSaturday()) {
            return 'saturday';
        }

        return 'sunday_thursday';
    }
}
