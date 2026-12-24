<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('calendar_override_work_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_override_id')
                ->constrained('calendar_overrides')
                ->cascadeOnDelete();
            $table->string('day_type', 32);
            $table->string('schedule_profile', 32);
            $table->string('scope_type', 16);
            $table->string('scope_key', 64);
            $table->foreignId('directorate_id')
                ->nullable()
                ->constrained('directorates')
                ->nullOnDelete();
            $table->foreignId('department_id')
                ->nullable()
                ->constrained('departments')
                ->nullOnDelete();
            $table->string('shift', 16);
            $table->time('check_in');
            $table->time('check_out');
            $table->unsignedTinyInteger('check_out_day_offset')->default(0);
            $table->decimal('standard_work_hours', 4, 1)->default(8);
            $table->unsignedTinyInteger('expected_punch_count')->default(4);
            $table->time('overtime_starts_at')->nullable();
            $table->time('overtime_ends_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(
                ['calendar_override_id', 'schedule_profile', 'scope_key', 'shift'],
                'calendar_override_work_schedules_unique',
            );
        });

        Schema::create('calendar_override_work_schedule_breaks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('calendar_override_work_schedule_id');
            $table->foreign(
                'calendar_override_work_schedule_id',
                'cov_work_schedule_breaks_schedule_fk',
            )->references('id')
                ->on('calendar_override_work_schedules')
                ->cascadeOnDelete();
            $table->unsignedTinyInteger('sequence');
            $table->time('break_out');
            $table->time('break_in');
            $table->unsignedTinyInteger('break_out_day_offset')->default(0);
            $table->unsignedTinyInteger('break_in_day_offset')->default(0);
            $table->timestamps();

            $table->unique(
                ['calendar_override_work_schedule_id', 'sequence'],
                'calendar_override_work_schedule_breaks_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('calendar_override_work_schedule_breaks');
        Schema::dropIfExists('calendar_override_work_schedules');
    }
};
