<?php

namespace Database\Factories;

use App\Models\CalendarOverride;
use App\Models\CalendarOverrideWorkSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalendarOverrideWorkSchedule>
 */
class CalendarOverrideWorkScheduleFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'calendar_override_id' => CalendarOverride::factory(),
            'day_type' => 'friday',
            'schedule_profile' => 'general',
            'scope_type' => 'company',
            'scope_key' => 'company',
            'directorate_id' => null,
            'department_id' => null,
            'shift' => 'day',
            'check_in' => '08:00:00',
            'check_out' => '17:00:00',
            'check_out_day_offset' => 0,
            'standard_work_hours' => 8,
            'expected_punch_count' => 4,
            'overtime_starts_at' => null,
            'overtime_ends_at' => null,
            'notes' => null,
        ];
    }
}
