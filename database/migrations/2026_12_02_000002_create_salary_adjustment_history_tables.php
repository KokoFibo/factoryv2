<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_adjustment_batches', function (Blueprint $table) {
            $table->id();
            $table->string('original_filename');
            $table->char('file_checksum', 64)->unique();
            $table->char('period_month', 7);
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('changed_rows')->default(0);
            $table->unsignedInteger('bonus_adjustments')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['period_month', 'created_at']);
        });

        Schema::create('salary_adjustment_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_adjustment_batch_id')
                ->nullable()
                ->constrained('salary_adjustment_batches')
                ->nullOnDelete();
            $table->foreignId('karyawan_id')->constrained('karyawans')->cascadeOnDelete();
            $table->foreignId('payroll_adjustment_id')->nullable()->constrained('payroll_adjustments')->nullOnDelete();
            $table->string('source', 24);
            $table->char('period_month', 7)->nullable();
            $table->string('payroll_method', 16)->nullable();
            $table->date('effective_on')->nullable();
            $table->unsignedBigInteger('old_base_salary')->nullable();
            $table->unsignedBigInteger('new_base_salary')->nullable();
            $table->bigInteger('base_salary_delta')->nullable();
            $table->unsignedBigInteger('old_overtime_salary')->nullable();
            $table->unsignedBigInteger('new_overtime_salary')->nullable();
            $table->bigInteger('overtime_salary_delta')->nullable();
            $table->unsignedBigInteger('old_thr_amount')->nullable();
            $table->unsignedBigInteger('new_thr_amount')->nullable();
            $table->char('old_thr_period', 7)->nullable();
            $table->char('new_thr_period', 7)->nullable();
            $table->unsignedBigInteger('bonus_amount')->nullable();
            $table->string('reason', 500)->nullable();
            $table->text('notes')->nullable();
            $table->json('raw_data')->nullable();
            $table->string('legacy_source_table', 64)->nullable();
            $table->unsignedBigInteger('legacy_payroll_id')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name', 150)->nullable();
            $table->timestamps();

            $table->index(['karyawan_id', 'created_at']);
            $table->index(['karyawan_id', 'effective_on']);
            $table->index(['source', 'period_month']);
            $table->unique(
                ['legacy_source_table', 'legacy_payroll_id'],
                'salary_history_legacy_source_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_adjustment_histories');
        Schema::dropIfExists('salary_adjustment_batches');
    }
};
