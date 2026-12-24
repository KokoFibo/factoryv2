<?php

namespace App\Support\Attendance;

use App\Models\CalendarOverride;

class CalendarOverrideWorkScheduleSynchronizer
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function sync(CalendarOverride $calendarOverride, array $rows): void
    {
        $calendarOverride->workSchedules()->delete();

        foreach ($rows as $row) {
            $scopeType = (string) $row['scope_type'];
            $companyId = $calendarOverride->company_id !== null
                ? (int) $calendarOverride->company_id
                : ($scopeType === 'company' ? null : ($row['company_id'] ?? null));
            $scopeKey = match ($scopeType) {
                'directorate' => 'directorate:'.$row['directorate_id'],
                'department' => 'department:'.$row['department_id'],
                default => 'company',
            };

            $workSchedule = $calendarOverride->workSchedules()->create([
                'company_id' => $companyId,
                'day_type' => $calendarOverride->schedule_day_type,
                'schedule_profile' => $row['schedule_profile'],
                'scope_type' => $scopeType,
                'scope_key' => $scopeKey,
                'directorate_id' => $scopeType === 'directorate'
                    ? $row['directorate_id']
                    : null,
                'department_id' => $scopeType === 'department'
                    ? $row['department_id']
                    : null,
                'shift' => $row['shift'],
                'check_in' => $row['check_in'],
                'check_out' => $row['check_out'],
                'check_out_day_offset' => $row['check_out_day_offset'],
                'standard_work_hours' => $row['standard_work_hours'],
                'expected_punch_count' => $row['expected_punch_count'],
                'overtime_starts_at' => $row['overtime_starts_at'] ?? null,
                'overtime_ends_at' => $row['overtime_ends_at'] ?? null,
                'notes' => $row['notes'] ?? null,
            ]);

            foreach ($row['breaks'] ?? [] as $index => $break) {
                $workSchedule->breaks()->create([
                    'sequence' => $index + 1,
                    'break_out' => $break['break_out'],
                    'break_in' => $break['break_in'],
                    'break_out_day_offset' => $break['break_out_day_offset'] ?? 0,
                    'break_in_day_offset' => $break['break_in_day_offset'] ?? 0,
                ]);
            }
        }
    }
}
