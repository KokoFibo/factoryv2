<?php

namespace App\Models;

use Database\Factories\CalendarOverrideWorkScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'calendar_override_id',
    'company_id',
    'day_type',
    'schedule_profile',
    'scope_type',
    'scope_key',
    'directorate_id',
    'department_id',
    'shift',
    'check_in',
    'check_out',
    'check_out_day_offset',
    'standard_work_hours',
    'expected_punch_count',
    'overtime_starts_at',
    'overtime_ends_at',
    'notes',
])]
class CalendarOverrideWorkSchedule extends Model
{
    /** @use HasFactory<CalendarOverrideWorkScheduleFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'check_out_day_offset' => 'integer',
            'standard_work_hours' => 'decimal:1',
            'expected_punch_count' => 'integer',
        ];
    }

    public function calendarOverride(): BelongsTo
    {
        return $this->belongsTo(CalendarOverride::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function directorate(): BelongsTo
    {
        return $this->belongsTo(Directorate::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(CalendarOverrideWorkScheduleBreak::class)->orderBy('sequence');
    }
}
