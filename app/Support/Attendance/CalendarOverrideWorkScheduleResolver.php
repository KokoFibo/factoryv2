<?php

namespace App\Support\Attendance;

use App\Models\CalendarOverride;
use App\Models\CalendarOverrideWorkSchedule;

class CalendarOverrideWorkScheduleResolver
{
    public function findFor(
        CalendarOverride $calendarOverride,
        string $profile,
        string $dayType,
        string $shift,
        ?int $companyId = null,
        ?int $directorateId = null,
        ?int $departmentId = null,
    ): ?CalendarOverrideWorkSchedule {
        return CalendarOverrideWorkSchedule::query()
            ->with('breaks')
            ->where('calendar_override_id', $calendarOverride->id)
            ->where('schedule_profile', $profile)
            ->where('day_type', $dayType)
            ->where('shift', $shift)
            ->where(function ($query) use ($companyId): void {
                $query->whereNull('company_id');

                if ($companyId !== null) {
                    $query->orWhere('company_id', $companyId);
                }
            })
            ->where(function ($query) use ($directorateId, $departmentId): void {
                $query->where('scope_type', 'company');

                if ($directorateId !== null) {
                    $query->orWhere(function ($query) use ($directorateId): void {
                        $query->where('scope_type', 'directorate')
                            ->where('directorate_id', $directorateId);
                    });
                }

                if ($departmentId !== null) {
                    $query->orWhere(function ($query) use ($departmentId): void {
                        $query->where('scope_type', 'department')
                            ->where('department_id', $departmentId);
                    });
                }
            })
            ->orderByRaw(
                'company_id IS NOT NULL DESC',
            )
            ->orderByRaw(
                "CASE scope_type
                    WHEN 'department' THEN 3
                    WHEN 'directorate' THEN 2
                    ELSE 1
                END DESC",
            )
            ->orderByDesc('id')
            ->first();
    }
}
