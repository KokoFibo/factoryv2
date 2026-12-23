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
        Schema::create('legacy_payroll_batches', function (Blueprint $table) {
            $table->id();
            $table->char('period_month', 7)->nullable()->index();
            $table->string('original_filename');
            $table->string('stored_path');
            $table->char('file_checksum', 64)->unique();
            $table->string('source_sheet', 100)->default('Payroll Excel View');
            $table->string('status', 24)->default('queued')->index();
            $table->boolean('is_paid')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('employee_count')->default(0);
            $table->bigInteger('pph21_total')->default(0);
            $table->bigInteger('calculated_pph21_total')->default(0);
            $table->text('error_message')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->timestamps();

            $table->index(['period_month', 'status']);
        });

        Schema::create('legacy_payroll_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('legacy_payroll_batch_id')
                ->constrained('legacy_payroll_batches')
                ->cascadeOnDelete();
            $table->unsignedInteger('source_row_number');
            $table->string('legacy_employee_id', 64);
            $table->string('employee_name');
            $table->string('bank_name')->nullable();
            $table->text('bank_account_number')->nullable();
            $table->string('position_name')->nullable();
            $table->string('company_name')->nullable();
            $table->string('directorate_name')->nullable();
            $table->string('department_name')->nullable();
            $table->string('payroll_method', 32)->nullable();
            $table->string('employment_status', 32)->nullable();
            $table->string('ptkp', 16)->nullable();
            $table->string('ter', 8)->nullable();
            $table->decimal('rate_percent', 10, 4)->default(0);
            $table->decimal('taxable_income', 22, 4)->default(0);
            $table->bigInteger('source_pph21')->default(0);
            $table->bigInteger('summary_pph21')->default(0);
            $table->bigInteger('calculated_pph21')->default(0);
            $table->bigInteger('pph21_difference')->default(0);
            $table->decimal('net_total', 22, 4)->default(0);
            $table->string('validation_status', 16)->default('valid');
            $table->text('validation_notes')->nullable();
            $table->text('nik')->nullable();
            $table->text('npwp')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(
                ['legacy_payroll_batch_id', 'legacy_employee_id'],
                'legacy_payroll_batch_employee_unique',
            );
            $table->index('legacy_employee_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('legacy_payroll_records');
        Schema::dropIfExists('legacy_payroll_batches');
    }
};
