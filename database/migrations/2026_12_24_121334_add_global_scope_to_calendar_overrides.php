<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('calendar_override_work_schedules', function (Blueprint $table) {
            $table->foreignId('company_id')
                ->nullable()
                ->constrained('companies')
                ->nullOnDelete();
        });

        DB::table('calendar_overrides')
            ->whereNotNull('company_id')
            ->orderBy('id')
            ->chunkById(500, function ($overrides): void {
                foreach ($overrides as $calendarOverride) {
                    DB::table('calendar_override_work_schedules')
                        ->where('calendar_override_id', $calendarOverride->id)
                        ->update(['company_id' => $calendarOverride->company_id]);
                }
            });

        Schema::table('calendar_overrides', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
        });
        Schema::table('calendar_overrides', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable()->change();
        });
        Schema::table('calendar_overrides', function (Blueprint $table) {
            $table->foreign('company_id')
                ->references('id')
                ->on('companies')
                ->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (
            DB::table('calendar_overrides')->whereNull('company_id')->exists()
            || DB::table('calendar_override_work_schedules')->whereNull('company_id')->exists()
        ) {
            throw new RuntimeException(
                'Global calendar overrides must be removed before rolling back this migration.',
            );
        }

        Schema::table('calendar_override_work_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
        });
        Schema::table('calendar_overrides', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
        });
        Schema::table('calendar_overrides', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable(false)->change();
        });
        Schema::table('calendar_overrides', function (Blueprint $table) {
            $table->foreign('company_id')
                ->references('id')
                ->on('companies')
                ->cascadeOnDelete();
        });
    }
};
