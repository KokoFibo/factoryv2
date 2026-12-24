<?php

namespace App\Models;

use Database\Factories\CalendarOverrideWorkScheduleBreakFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'calendar_override_work_schedule_id',
    'sequence',
    'break_out',
    'break_in',
    'break_out_day_offset',
    'break_in_day_offset',
])]
class CalendarOverrideWorkScheduleBreak extends Model
{
    /** @use HasFactory<CalendarOverrideWorkScheduleBreakFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'break_out_day_offset' => 'integer',
            'break_in_day_offset' => 'integer',
        ];
    }

    public function workSchedule(): BelongsTo
    {
        return $this->belongsTo(
            CalendarOverrideWorkSchedule::class,
            'calendar_override_work_schedule_id',
        );
    }
}
