<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 120);
            $table->text('body');
            $table->string('action_url', 255)->default('/');
            $table->string('audience_type', 16)->default('all');
            $table->string('selection_mode', 16)->default('all_filtered');
            $table->json('filters')->nullable();
            $table->string('status', 16)->default('queued')->index();
            $table->unsignedInteger('target_count')->default(0);
            $table->unsignedInteger('pushed_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['created_at', 'status']);
        });

        Schema::create('employee_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('notification_campaign_id')
                ->constrained('notification_campaigns')
                ->cascadeOnDelete();
            $table->foreignId('karyawan_id')->constrained('karyawans')->cascadeOnDelete();
            $table->timestamp('read_at')->nullable();
            $table->string('push_status', 16)->default('pending');
            $table->timestamp('pushed_at')->nullable();
            $table->string('push_error', 500)->nullable();
            $table->timestamps();

            $table->unique(['notification_campaign_id', 'karyawan_id'], 'notification_employee_unique');
            $table->index(['karyawan_id', 'read_at', 'created_at'], 'notification_employee_inbox_index');
            $table->index(['notification_campaign_id', 'push_status'], 'notification_campaign_push_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_notifications');
        Schema::dropIfExists('notification_campaigns');
    }
};
