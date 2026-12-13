<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_period_id')->constrained()->cascadeOnDelete();
            $table->foreignId('karyawan_id')->constrained('karyawans')->cascadeOnDelete();
            $table->unsignedBigInteger('base_salary')->default(0);
            $table->unsignedBigInteger('fixed_salary')->default(0);
            $table->unsignedBigInteger('overtime_salary')->default(0);
            $table->unsignedBigInteger('night_shift_salary')->default(0);
            $table->unsignedBigInteger('allowances')->default(0);
            $table->unsignedBigInteger('bonus')->default(0);
            $table->unsignedBigInteger('thr_salary')->default(0);
            $table->unsignedBigInteger('gross_salary')->default(0);
            $table->unsignedBigInteger('bpjs_deduction')->default(0);
            $table->unsignedBigInteger('water_fee')->default(0);
            $table->unsignedBigInteger('locker_fee')->default(0);
            $table->unsignedBigInteger('penalty')->default(0);
            $table->unsignedBigInteger('other_deduction')->default(0);
            $table->unsignedBigInteger('total_deductions')->default(0);
            $table->unsignedBigInteger('net_salary')->default(0);
            $table->unsignedBigInteger('employee_nip')->nullable()->index();
            $table->string('employee_name')->nullable();
            $table->string('employment_status', 32)->nullable();
            $table->string('payroll_method', 16)->nullable();
            $table->string('outsource_type', 16)->nullable();
            $table->string('bank_name')->nullable();
            $table->text('bank_account')->nullable();
            $table->string('company_name')->nullable();
            $table->string('directorate_name')->nullable();
            $table->string('department_name')->nullable();
            $table->string('position_name')->nullable();
            $table->decimal('work_days', 5, 1)->default(0);
            $table->decimal('paid_leave_days', 5, 1)->default(0);
            $table->decimal('unpaid_leave_days', 5, 1)->default(0);
            $table->decimal('annual_leave_days', 5, 1)->default(0);
            $table->decimal('worked_hours', 6, 1)->default(0);
            $table->decimal('overtime_hours', 6, 1)->default(0);
            $table->decimal('holiday_worked_hours', 6, 1)->default(0);
            $table->decimal('holiday_overtime_hours', 6, 1)->default(0);
            $table->decimal('night_shift_units', 6, 1)->default(0);
            $table->unsignedInteger('late_penalty_hours')->default(0);
            $table->unsignedInteger('missing_punch_count')->default(0);
            $table->decimal('daily_salary_rate', 15, 2)->default(0);
            $table->decimal('hourly_salary_rate', 15, 2)->default(0);
            $table->decimal('overtime_rate', 15, 2)->default(0);
            $table->decimal('night_shift_rate', 15, 2)->default(0);
            $table->unsignedBigInteger('regular_work_salary')->default(0);
            $table->unsignedBigInteger('holiday_work_salary')->default(0);
            $table->unsignedBigInteger('holiday_overtime_salary')->default(0);
            $table->unsignedBigInteger('position_allowance')->default(0);
            $table->unsignedBigInteger('language_allowance')->default(0);
            $table->unsignedBigInteger('skill_allowance')->default(0);
            $table->unsignedBigInteger('saturday_overtime_allowance')->default(0);
            $table->unsignedBigInteger('tenure_allowance')->default(0);
            $table->unsignedBigInteger('housing_allowance')->default(0);
            $table->unsignedBigInteger('employee_jht')->default(0);
            $table->unsignedBigInteger('employee_jp')->default(0);
            $table->unsignedBigInteger('employee_health')->default(0);
            $table->unsignedBigInteger('dependent_health')->default(0);
            $table->unsignedBigInteger('bpjs_employee')->default(0);
            $table->unsignedBigInteger('bpjs_adjustment')->default(0);
            $table->unsignedBigInteger('company_jht')->default(0);
            $table->unsignedBigInteger('company_jp')->default(0);
            $table->unsignedBigInteger('company_jkk')->default(0);
            $table->unsignedBigInteger('company_jkm')->default(0);
            $table->unsignedBigInteger('company_health')->default(0);
            $table->unsignedBigInteger('employer_cost_total')->default(0);
            $table->unsignedBigInteger('taxable_income')->default(0);
            $table->string('ptkp_code', 16)->nullable();
            $table->char('ter_category', 1)->nullable();
            $table->decimal('ter_rate', 5, 2)->default(0);
            $table->unsignedBigInteger('pph21')->default(0);
            $table->string('tax_status', 32)->nullable();
            $table->unsignedBigInteger('missing_punch_penalty')->default(0);
            $table->unsignedBigInteger('prf_salary')->default(0);
            $table->unsignedBigInteger('core_cash')->default(0);
            $table->unsignedBigInteger('total_company_cost')->default(0);
            $table->json('calculation_breakdown')->nullable();
            $table->boolean('attendance_exempt')->default(false);
            $table->unsignedBigInteger('attendance_exemption_id')->nullable();
            $table->string('attendance_exempt_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['payroll_period_id', 'karyawan_id']);
            $table->index('karyawan_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_items');
    }
};
