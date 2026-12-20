<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applicant_acceptance_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('operation_id')->unique();
            $table->unsignedBigInteger('applicant_id')->index();
            $table->string('applicant_label');
            $table->unsignedBigInteger('employee_id')->nullable()->index();
            $table->unsignedBigInteger('employee_nip')->nullable()->index();
            $table->unsignedBigInteger('presensi_user_id')->nullable();
            $table->boolean('employee_created')->default(false);
            $table->boolean('presensi_account_created')->default(false);
            $table->json('copied_file_paths')->nullable();
            $table->string('integration_status', 32)->default('pending')->index();
            $table->json('integration_response')->nullable();
            $table->text('integration_error')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->index();
            $table->timestamps();

            $table->index(['applicant_id', 'accepted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applicant_acceptance_events');
    }
};
