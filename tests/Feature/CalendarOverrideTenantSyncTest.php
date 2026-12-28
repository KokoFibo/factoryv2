<?php

use App\Models\CalendarOverride;
use App\Models\CalendarOverrideWorkSchedule;
use App\Models\User;
use App\Support\CalendarSync\CalendarOverrideSyncService;
use App\Support\CalendarSync\CalendarTenantConnectionRegistry;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

test('developer copies selected calendar override and overwrites the same target copy', function () {
    $developer = User::factory()->create(['role' => 8]);
    $source = CalendarOverride::factory()->create([
        'company_id' => null,
        'calendar_date' => '2026-12-20',
        'name' => 'Cuti bersama awal',
        'is_holiday_pay' => true,
        'schedule_day_type' => 'sunday_thursday',
        'notes' => 'Sumber factory.',
    ]);
    $sourceSchedule = CalendarOverrideWorkSchedule::factory()->for(
        $source,
        'calendarOverride',
    )->create([
        'company_id' => null,
        'day_type' => 'sunday_thursday',
        'schedule_profile' => 'general',
        'scope_type' => 'company',
        'scope_key' => 'company',
        'shift' => 'day',
        'check_in' => '09:00:00',
        'check_out' => '18:00:00',
        'standard_work_hours' => 7.5,
    ]);
    $sourceSchedule->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:00:00',
        'break_in' => '13:00:00',
    ]);
    config()->set('payroll.tenant_code', 'factoryv2');
    config()->set('database.connections.calendar_sync_test_target', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);
    DB::purge('calendar_sync_test_target');
    $targetConnection = DB::connection('calendar_sync_test_target');
    createCalendarSyncTargetSchema($targetConnection);
    $registry = Mockery::mock(CalendarTenantConnectionRegistry::class);
    $registry->shouldReceive('options')->andReturn(['officev2' => 'Office v2']);
    $registry->shouldReceive('connection')->with('officev2')->andReturn($targetConnection);
    $registry->shouldReceive('connectionName')->with('officev2')->andReturn('calendar_sync_test_target');
    $registry->shouldReceive('currentTenantCode')->andReturn('factoryv2');
    app()->instance(CalendarTenantConnectionRegistry::class, $registry);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.sync-to-tenants'), [
            'calendar_override_ids' => [$source->id],
            'target_tenants' => ['officev2'],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('toast.type', 'success');

    $source->refresh();
    $targetRow = $targetConnection->table('calendar_overrides')->sole();
    $targetSchedule = $targetConnection->table('calendar_override_work_schedules')->sole();
    $targetBreaks = $targetConnection->table('calendar_override_work_schedule_breaks')->get();

    expect($source->sync_uuid)->not->toBeNull()
        ->and($source->sync_revision)->toBe(1)
        ->and($targetRow->id)->toBe(1)
        ->and($targetRow->company_id)->toBeNull()
        ->and($targetRow->name)->toBe('Cuti bersama awal')
        ->and($targetRow->sync_uuid)->toBe($source->sync_uuid)
        ->and($targetRow->sync_revision)->toBe(1)
        ->and($targetRow->synced_from_tenant)->toBe('factoryv2')
        ->and($targetSchedule->check_in)->toBe('09:00')
        ->and($targetSchedule->standard_work_hours)->toBe(7.5)
        ->and($targetBreaks)->toHaveCount(1)
        ->and($targetBreaks->first()->break_out)->toBe('12:00');

    $source->update([
        'name' => 'Cuti bersama diperbarui',
        'notes' => 'Perubahan dari factory.',
    ]);
    $sourceSchedule->update([
        'check_in' => '10:00:00',
        'check_out' => '19:00:00',
        'standard_work_hours' => 8,
    ]);
    $sourceSchedule->breaks()->delete();
    $sourceSchedule->breaks()->create([
        'sequence' => 1,
        'break_out' => '12:30:00',
        'break_in' => '13:30:00',
    ]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.calendar-overrides.sync-to-tenants'), [
            'calendar_override_ids' => [$source->id],
            'target_tenants' => ['officev2'],
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('toast.type', 'success');

    $source->refresh();
    $updatedTargetRow = $targetConnection->table('calendar_overrides')->sole();
    $updatedTargetSchedule = $targetConnection->table('calendar_override_work_schedules')->sole();
    $updatedTargetBreaks = $targetConnection->table('calendar_override_work_schedule_breaks')->get();

    expect($source->sync_revision)->toBe(2)
        ->and($updatedTargetRow->id)->toBe($targetRow->id)
        ->and($updatedTargetRow->name)->toBe('Cuti bersama diperbarui')
        ->and($updatedTargetRow->notes)->toBe('Perubahan dari factory.')
        ->and($updatedTargetRow->sync_revision)->toBe(2)
        ->and($updatedTargetSchedule->check_in)->toBe('10:00')
        ->and($updatedTargetSchedule->check_out)->toBe('19:00')
        ->and((float) $updatedTargetSchedule->standard_work_hours)->toBe(8.0)
        ->and($updatedTargetBreaks)->toHaveCount(1)
        ->and($updatedTargetBreaks->first()->break_out)->toBe('12:30')
        ->and(DB::getDefaultConnection())->toBe(config('database.default'))
        ->and(app(CalendarOverrideSyncService::class))->toBeInstanceOf(CalendarOverrideSyncService::class);
});

function createCalendarSyncTargetSchema(Connection $connection): void
{
    $schema = $connection->getSchemaBuilder();

    $schema->create('companies', function (Blueprint $table) {
        $table->id();
        $table->string('code')->nullable();
        $table->string('name');
        $table->timestamps();
    });

    $schema->create('karyawans', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('company_id')->nullable();
        $table->timestamp('archived_at')->nullable();
    });

    $schema->create('calendar_overrides', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('company_id')->nullable();
        $table->unsignedBigInteger('directorate_id')->nullable();
        $table->unsignedBigInteger('department_id')->nullable();
        $table->date('calendar_date');
        $table->string('name', 150)->nullable();
        $table->boolean('is_holiday_pay')->default(false);
        $table->string('schedule_day_type', 32)->nullable();
        $table->text('notes')->nullable();
        $table->uuid('sync_uuid')->nullable();
        $table->unsignedBigInteger('sync_revision')->default(0);
        $table->string('synced_from_tenant', 32)->nullable();
        $table->timestamp('last_synced_at')->nullable();
        $table->timestamps();
    });

    $schema->create('calendar_override_work_schedules', function (Blueprint $table) {
        $table->id();
        $table->foreignId('calendar_override_id')
            ->constrained('calendar_overrides')
            ->cascadeOnDelete();
        $table->unsignedBigInteger('company_id')->nullable();
        $table->string('day_type', 32);
        $table->string('schedule_profile', 32);
        $table->string('scope_type', 16);
        $table->string('scope_key', 64);
        $table->unsignedBigInteger('directorate_id')->nullable();
        $table->unsignedBigInteger('department_id')->nullable();
        $table->string('shift', 16);
        $table->time('check_in');
        $table->time('check_out');
        $table->unsignedTinyInteger('check_out_day_offset')->default(0);
        $table->decimal('standard_work_hours', 4, 1)->default(8);
        $table->unsignedTinyInteger('expected_punch_count')->default(4);
        $table->time('overtime_starts_at')->nullable();
        $table->time('overtime_ends_at')->nullable();
        $table->text('notes')->nullable();
        $table->timestamps();
    });

    $schema->create('calendar_override_work_schedule_breaks', function (Blueprint $table) {
        $table->id();
        $table->foreignId('calendar_override_work_schedule_id')
            ->constrained('calendar_override_work_schedules')
            ->cascadeOnDelete();
        $table->unsignedTinyInteger('sequence');
        $table->time('break_out');
        $table->time('break_in');
        $table->unsignedTinyInteger('break_out_day_offset')->default(0);
        $table->unsignedTinyInteger('break_in_day_offset')->default(0);
        $table->timestamps();
    });

    $schema->create('attendance_records', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('karyawan_id')->nullable();
        $table->date('attendance_date')->nullable();
        $table->time('first_in')->nullable();
    });

    $connection->table('companies')->insert([
        'id' => 1,
        'code' => 'officev2',
        'name' => 'Office v2',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}
