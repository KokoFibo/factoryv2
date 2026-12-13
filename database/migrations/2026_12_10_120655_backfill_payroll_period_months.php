<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('payroll_periods')
            ->whereNull('period_month')
            ->update([
                'period_month' => DB::raw("DATE_FORMAT(start_date, '%Y-%m')"),
            ]);
    }

    public function down(): void
    {
        // Backfilled values cannot be distinguished safely from values entered by users.
    }
};
