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
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_request_approvals');
        Schema::dropIfExists('leave_requests');
    }
};
