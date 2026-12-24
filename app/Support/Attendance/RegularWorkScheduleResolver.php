<?php

namespace App\Support\Attendance;

use App\Models\RegularWorkSchedule;
use Carbon\CarbonImmutable;

class RegularWorkScheduleResolver
{
    /**
     * @var array<string, RegularWorkSchedule|null>
     */
    private array $cache = [];

    public function findClosestFor(
        string $profile,
        string $dayType,
        CarbonImmutable $attendanceDate,
        CarbonImmutable $firstPunch,
        ?int $companyId = null,
        ?int $directorateId = null,
        ?int $departmentId = null,
        ?CarbonImmutable $checkoutReference = null,
    ): ?RegularWorkSchedule {
        $candidates = $this->baseQuery(
            $profile,
            $dayType,
            $attendanceDate,
            $companyId,
            $directorateId,
            $departmentId,
        )->get();
        $firstPunchMinutes = ($firstPunch->hour * 60) + $firstPunch->minute;
        $checkoutReferenceMinutes = $checkoutReference === null
            ? null
            : ($checkoutReference->hour * 60) + $checkoutReference->minute;
        $closest = null;
        $closestDistance = null;

        foreach ($candidates as $candidate) {
            $comparisonTime = $checkoutReferenceMinutes === null
                ? $candidate->check_in
                : ($candidate->check_out ?? $candidate->check_in);

            if (! is_string($comparisonTime)) {
                continue;
            }

            [$hour, $minute] = array_map('intval', explode(':', $comparisonTime, 2));
            $timeMinutes = ($hour * 60) + $minute;
            $referenceMinutes = $checkoutReferenceMinutes ?? $firstPunchMinutes;
            $distance = abs($referenceMinutes - $timeMinutes);
            $distance = min($distance, 1440 - $distance);

            if (
                $closestDistance === null
                || $distance < $closestDistance
                || (
                    $distance === $closestDistance
                    && (
                        $candidate->starts_on->greaterThan($closest->starts_on)
                        || (
                            $candidate->starts_on->equalTo($closest->starts_on)
                            && $candidate->id > $closest->id
                        )
                    )
                )
            ) {
                $closest = $candidate;
                $closestDistance = $distance;
            }
        }

        return $closest;
    }

    public function findFor(
        string $profile,
        string $dayType,
        string $shift,
        CarbonImmutable $attendanceDate,
        ?int $companyId = null,
        ?int $directorateId = null,
        ?int $departmentId = null,
    ): ?RegularWorkSchedule {
        $cacheKey = implode(':', [
            $attendanceDate->toDateString(),
            $profile,
            $dayType,
            $shift,
            $companyId ?? '-',
            $directorateId ?? '-',
            $departmentId ?? '-',
        ]);

        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }

        return $this->cache[$cacheKey] = $this->baseQuery(
            $profile,
            $dayType,
            $attendanceDate,
            $companyId,
            $directorateId,
            $departmentId,
        )
            ->where(function ($query) use ($shift): void {
                $query->whereNull('shift')
                    ->orWhere('shift', $shift);
            })
            ->orderByRaw(
                'CASE WHEN shift = ? THEN 1 ELSE 0 END DESC',
                [$shift],
            )
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->first();
    }

    private function baseQuery(
        string $profile,
        string $dayType,
        CarbonImmutable $attendanceDate,
        ?int $companyId,
        ?int $directorateId,
        ?int $departmentId,
    ) {
        return RegularWorkSchedule::query()
            ->with('breaks')
            ->whereDate('starts_on', '<=', $attendanceDate->toDateString())
            ->where(function ($query) use ($attendanceDate): void {
                $query->whereNull('ends_on')
                    ->orWhereDate('ends_on', '>=', $attendanceDate->toDateString());
            })
            ->where(function ($query) use ($companyId): void {
                $query->whereNull('company_id');

                if ($companyId !== null) {
                    $query->orWhere('company_id', $companyId);
                }
            })
            ->where(function ($query) use ($directorateId): void {
                $query->whereNull('directorate_id');

                if ($directorateId !== null) {
                    $query->orWhere('directorate_id', $directorateId);
                }
            })
            ->where(function ($query) use ($departmentId): void {
                $query->whereNull('department_id');

                if ($departmentId !== null) {
                    $query->orWhere('department_id', $departmentId);
                }
            })
            ->where(function ($query) use ($profile): void {
                $query->whereNull('schedule_profile')
                    ->orWhere('schedule_profile', $profile);
            })
            ->where(function ($query) use ($dayType): void {
                $query->whereNull('day_type')
                    ->orWhere('day_type', $dayType);
            })
            ->orderByRaw(
                '(
                    CASE WHEN company_id IS NOT NULL THEN 1 ELSE 0 END
                    + CASE WHEN directorate_id IS NOT NULL THEN 1 ELSE 0 END
                    + CASE WHEN department_id IS NOT NULL THEN 1 ELSE 0 END
                ) DESC',
            )
            ->orderByRaw(
                'CASE WHEN schedule_profile = ? THEN 1 ELSE 0 END DESC',
                [$profile],
            )
            ->orderByRaw(
                'CASE WHEN day_type = ? THEN 1 ELSE 0 END DESC',
                [$dayType],
            )
            ->orderByDesc('starts_on')
            ->orderByDesc('id');
    }
}
