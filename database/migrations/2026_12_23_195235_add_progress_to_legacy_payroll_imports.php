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
        Schema::create('legacy_payroll_import_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('total_files');
            $table->unsignedInteger('processed_files')->default(0);
            $table->unsignedInteger('completed_files')->default(0);
            $table->unsignedInteger('failed_files')->default(0);
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->string('status', 24)->default('queued')->index();
            $table->string('current_filename')->nullable();
            $table->string('progress_message', 500)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::table('legacy_payroll_batches', function (Blueprint $table) {
            $table->foreignId('legacy_payroll_import_group_id')
                ->nullable()
                ->constrained('legacy_payroll_import_groups')
                ->cascadeOnDelete();
            $table->decimal('total_salary', 24, 4)->default(0);
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->string('progress_message', 500)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('legacy_payroll_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('legacy_payroll_import_group_id');
            $table->dropColumn([
                'total_salary',
                'progress_percent',
                'processed_rows',
                'progress_message',
            ]);
        });

        Schema::dropIfExists('legacy_payroll_import_groups');
    }
};
