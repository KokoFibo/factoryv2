<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('karyawan_id')->constrained('karyawans')->cascadeOnDelete();
            $table->uuid('external_request_id')->nullable()->unique();
            $table->string('source', 32)->default('admin');
            $table->string('status', 32)->default('approved')->index();
            $table->string('type', 16);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedSmallInteger('total_days');
            $table->string('reason', 500);
            $table->text('notes')->nullable();
            $table->boolean('use_annual_leave')->default(false);
            $table->decimal('annual_leave_days', 5, 1)->default(0);
            $table->decimal('unpaid_absence_days', 5, 1)->default(0);
            $table->string('payroll_status', 16)->default('unpaid');
            $table->unsignedSmallInteger('balance_year')->nullable();
            $table->string('attachment_path', 500)->nullable();
            $table->string('attachment_name', 255)->nullable();
            $table->unsignedBigInteger('requested_by_nip')->nullable()->index();
            $table->unsignedBigInteger('supervisor_nip')->nullable()->index();
            $table->unsignedBigInteger('manager_nip')->nullable()->index();
            $table->string('rejected_by_role', 32)->nullable();
            $table->unsignedBigInteger('rejected_by_nip')->nullable();
            $table->text('rejection_note')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['karyawan_id', 'starts_on', 'ends_on']);
            $table->index(['type', 'starts_on']);
        });

        Schema::create('leave_request_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('leave_request_id')->constrained('leave_requests')->cascadeOnDelete();
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_nip')->nullable()->index();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->index(['leave_request_id', 'created_at']);
        });

        Schema::create('annual_leave_policies', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            $table->decimal('entitlement_days', 5, 1);
            $table->decimal('carry_over_max_days', 5, 1)->default(0);
            $table->string('notes', 1000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('employee_leave_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('karyawan_id')->constrained('karyawans')->cascadeOnDelete();
            $table->foreignId('annual_leave_policy_id')->constrained('annual_leave_policies')->restrictOnDelete();
            $table->unsignedSmallInteger('year');
            $table->decimal('entitlement_days', 5, 1);
            $table->decimal('carry_over_days', 5, 1)->default(0);
            $table->decimal('adjustment_days', 6, 1)->default(0);
            $table->decimal('used_days', 6, 1)->default(0);
            $table->decimal('reserved_days', 6, 1)->default(0);
            $table->timestamps();

            $table->unique(['karyawan_id', 'year']);
            $table->index(['year', 'annual_leave_policy_id']);
        });

        Schema::create('leave_balance_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_leave_balance_id')
                ->constrained('employee_leave_balances')
                ->cascadeOnDelete();
            $table->decimal('days', 6, 1);
            $table->string('reason', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('leave_request_leave_usages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('leave_request_id')->constrained('leave_requests')->cascadeOnDelete();
            $table->foreignId('employee_leave_balance_id')
                ->constrained('employee_leave_balances')
                ->restrictOnDelete();
            $table->decimal('days', 5, 1);
            $table->timestamps();

            $table->unique(
                ['leave_request_id', 'employee_leave_balance_id'],
                'leave_request_balance_unique',
            );
        });

        Schema::create('push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('karyawan_nip')->index();
            $table->string('endpoint', 1000);
            $table->string('endpoint_hash', 64)->unique();
            $table->string('public_key', 255);
            $table->string('auth_token', 255);
            $table->string('content_encoding', 32)->default('aesgcm');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_subscriptions');
        Schema::dropIfExists('leave_request_leave_usages');
        Schema::dropIfExists('leave_balance_adjustments');
        Schema::dropIfExists('employee_leave_balances');
        Schema::dropIfExists('annual_leave_policies');
        Schema::dropIfExists('leave_request_approvals');
        Schema::dropIfExists('leave_requests');
    }
};
