<?php

namespace App\Support\Attendance;

use App\Enums\PayrollMethod;
use App\Models\AdminVisibilitySetting;
use App\Models\Karyawan;
use Illuminate\Support\Facades\Cache;

class AttendancePolicySettings
{
    public const DEFAULT_TOLERANCE_MINUTES = 3;

    public const DEFAULT_REQUIRED_PUNCH_COUNT = 4;

    public const CACHE_KEY = 'attendance_tolerance_minutes';

    public const REQUIRED_PUNCH_COUNT_CACHE_KEY = 'attendance_required_punch_count';

    public function toleranceMinutes(): int
    {
        return Cache::remember(
            self::CACHE_KEY,
            now()->addMinutes(10),
            fn (): int => (int) (
                AdminVisibilitySetting::current()->attendance_tolerance_minutes
                ?? config('attendance.tolerance_minutes')
            ),
        );
    }

    public function updateToleranceMinutes(int $minutes): void
    {
        $setting = AdminVisibilitySetting::current();
        $setting->attendance_tolerance_minutes = $minutes;
        $setting->save();

        Cache::forget(self::CACHE_KEY);
    }

    public function requiredPunchCount(): int
    {
        return Cache::remember(
            self::REQUIRED_PUNCH_COUNT_CACHE_KEY,
            now()->addMinutes(10),
            fn (): int => (int) (
                AdminVisibilitySetting::current()->attendance_required_punch_count
                ?? config('attendance.required_punch_count')
            ),
        );
    }

    public function updateRequiredPunchCount(int $punchCount): void
    {
        $setting = AdminVisibilitySetting::current();
        $setting->attendance_required_punch_count = $punchCount;
        $setting->save();

        Cache::forget(self::REQUIRED_PUNCH_COUNT_CACHE_KEY);
    }

    public function minimumPunchCount(Karyawan $employee, AttendanceSchedule $schedule): int
    {
        if ($this->isMonthlyEmployee($employee)) {
            return 2;
        }

        if (in_array($schedule->profile, ['security', 'qc_aging'], true)) {
            return $schedule->expectedPunchCount > 0
                ? $schedule->expectedPunchCount
                : ($schedule->profile === 'security' ? 2 : 4);
        }

        return $schedule->punchRequirementOverride
            ?? $this->requiredPunchCount();
    }

    public function isMonthlyEmployee(Karyawan $employee): bool
    {
        return $employee->metode_penggajian === PayrollMethod::Monthly;
    }
}
