<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('regular_work_schedules')
            ->where('name', 'Jadwal Reguler Yifang')
            ->whereNull('company_id')
            ->whereNull('directorate_id')
            ->whereNull('department_id')
            ->where('schedule_profile', 'security')
            ->where('day_type', 'friday')
            ->where('shift', 'day')
            ->update([
                'standard_work_hours' => 7.5,
                'updated_at' => now(),
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // The schedule correction is intentionally not reverted.
    }
};
