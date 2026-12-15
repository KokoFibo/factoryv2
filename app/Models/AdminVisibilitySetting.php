<?php

namespace App\Models;

use Database\Factories\AdminVisibilitySettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'admin_salary_limit',
    'attendance_tolerance_minutes',
    'attendance_required_punch_count',
    'attendance_manual_hours_enabled',
])]
class AdminVisibilitySetting extends Model
{
    /** @use HasFactory<AdminVisibilitySettingFactory> */
    use HasFactory;

    public static function current(): self
    {
        return static::query()->orderBy('id')->firstOrNew();
    }

    protected function casts(): array
    {
        return [
            'admin_salary_limit' => 'integer',
            'attendance_tolerance_minutes' => 'integer',
            'attendance_required_punch_count' => 'integer',
            'attendance_manual_hours_enabled' => 'boolean',
        ];
    }
}
