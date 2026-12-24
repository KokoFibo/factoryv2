<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('karyawans', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable()->index();
            $table->string('archive_reason', 32)->nullable();
            $table->uuid('migration_operation_id')->nullable()->index();
        });

        Schema::create('employee_migration_operations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('operation_id')->unique();
            $table->string('source_tenant_code', 50);
            $table->string('target_tenant_code', 50);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('source_karyawan_uuid');
            $table->unsignedBigInteger('source_karyawan_id');
            $table->unsignedBigInteger('source_nip');
            $table->unsignedBigInteger('target_nip')->nullable();
            $table->unsignedBigInteger('target_karyawan_id')->nullable();
            $table->unsignedBigInteger('presensi_user_id')->nullable();
            $table->string('status', 32)->default('preparing')->index();
            $table->char('snapshot_hash', 64);
            $table->char('committed_hash', 64)->nullable();
            $table->char('target_data_fingerprint', 64)->nullable();
            $table->json('target_approvers')->nullable();
            $table->json('counts')->nullable();
            $table->json('file_manifest')->nullable();
            $table->string('error_stage', 64)->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('target_committed_at')->nullable();
            $table->timestamp('presensi_committed_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('rollback_started_at')->nullable();
            $table->timestamp('rollback_completed_at')->nullable();
            $table->timestamp('purge_after_at')->nullable()->index();
            $table->timestamps();

            $table->index(['source_karyawan_id', 'status']);
        });

        Schema::create('employee_migration_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('operation_id')->unique();
            $table->string('source_tenant_code', 50);
            $table->string('target_tenant_code', 50);
            $table->uuid('source_karyawan_uuid');
            $table->unsignedBigInteger('source_nip');
            $table->unsignedBigInteger('target_karyawan_id');
            $table->unsignedBigInteger('target_nip');
            $table->char('data_fingerprint', 64);
            $table->json('file_manifest')->nullable();
            $table->string('status', 32)->default('committed')->index();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();
        });

        Schema::create('nip_sequences', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64)->unique();
            $table->unsignedBigInteger('next_nip');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nip_sequences');
        Schema::dropIfExists('employee_migration_receipts');
        Schema::dropIfExists('employee_migration_operations');
        Schema::table('karyawans', function (Blueprint $table): void {
            $table->dropColumn(['archived_at', 'archive_reason', 'migration_operation_id']);
        });
    }
};
