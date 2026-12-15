<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $defaultAttendanceToleranceMinutes = (int) config('attendance.tolerance_minutes');
        $defaultAttendanceRequiredPunchCount = (int) config('attendance.required_punch_count');

        Schema::create('admin_visibility_settings', function (Blueprint $table) use (
            $defaultAttendanceToleranceMinutes,
            $defaultAttendanceRequiredPunchCount,
        ) {
            $table->id();
            $table->unsignedBigInteger('admin_salary_limit')->default(4_500_000);
            $table->unsignedSmallInteger('attendance_tolerance_minutes')
                ->default($defaultAttendanceToleranceMinutes);
            $table->unsignedSmallInteger('attendance_required_punch_count')
                ->default($defaultAttendanceRequiredPunchCount);
            $table->boolean('attendance_manual_hours_enabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_visibility_settings');
    }
};
