<?php

namespace Database\Factories;

use App\Models\CalendarOverrideWorkSchedule;
use App\Models\CalendarOverrideWorkScheduleBreak;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalendarOverrideWorkScheduleBreak>
 */
class CalendarOverrideWorkScheduleBreakFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'calendar_override_work_schedule_id' => CalendarOverrideWorkSchedule::factory(),
            'sequence' => 1,
            'break_out' => '12:00:00',
            'break_in' => '13:00:00',
            'break_out_day_offset' => 0,
            'break_in_day_offset' => 0,
        ];
    }
}
