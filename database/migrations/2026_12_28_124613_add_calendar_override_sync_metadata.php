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
        Schema::table('calendar_overrides', function (Blueprint $table) {
            $table->uuid('sync_uuid')->nullable();
            $table->unsignedBigInteger('sync_revision')->default(0);
            $table->string('synced_from_tenant', 32)->nullable();
            $table->timestamp('last_synced_at')->nullable();

            $table->index('sync_uuid');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('calendar_overrides', function (Blueprint $table) {
            $table->dropIndex(['sync_uuid']);
            $table->dropColumn([
                'sync_uuid',
                'sync_revision',
                'synced_from_tenant',
                'last_synced_at',
            ]);
        });
    }
};
