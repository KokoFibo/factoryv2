<?php

use App\Enums\KaryawanStatus;
use App\Models\Karyawan;
use App\Models\PayrollAdjustment;
use App\Models\PayrollAuditLog;
use App\Models\PayrollVariable;
use App\Models\User;
use App\Support\Payroll\MutationLock;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

function authorizationTestEmployee(array $overrides = []): Karyawan
{
    return Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'gaji_pokok' => 5_000_000,
        ...$overrides,
    ]);
}

test('admin can update toggle and delete bonus without approval', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = authorizationTestEmployee();
    $adjustment = PayrollAdjustment::factory()->create([
        'karyawan_id' => $employee->id,
        'amount' => 100_000,
    ]);
    $payload = [
        'karyawan_id' => $employee->id,
        'payroll_variable_id' => $adjustment->payroll_variable_id,
        'type' => $adjustment->type,
        'amount' => 250_000,
        'schedule_type' => $adjustment->schedule_type,
        'start_date' => $adjustment->start_date->toDateString(),
        'end_date' => $adjustment->end_date?->toDateString(),
        'is_active' => true,
    ];

    $this->actingAs($admin)
        ->put(route('admin.payroll-adjustments.update', $adjustment), $payload)
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($adjustment->refresh()->amount)->toBe(250_000);

    $this->actingAs($admin)
        ->patch(route('admin.payroll-adjustments.toggle', $adjustment))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($adjustment->refresh()->is_active)->toBeFalse();

    $this->actingAs($admin)
        ->delete(route('admin.payroll-adjustments.destroy', $adjustment))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($adjustment->fresh())->toBeNull();
});

test('admin can update and delete unused bonus variable names without approval', function () {
    $admin = User::factory()->create(['role' => 5]);
    $variable = PayrollVariable::factory()->create([
        'type' => 'bonus',
        'name' => 'Bonus Lama',
    ]);

    $this->actingAs($admin)
        ->put(route('admin.payroll-variables.update', $variable), [
            'type' => 'bonus',
            'name' => 'Bonus Baru',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($variable->refresh()->name)->toBe('Bonus Baru');

    $this->actingAs($admin)
        ->delete(route('admin.payroll-variables.destroy', $variable))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($variable->fresh())->toBeNull();
});

test('admin cannot delete employees', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = authorizationTestEmployee();

    $this->actingAs($admin)
        ->delete(route('admin.employees.destroy', $employee))
        ->assertForbidden();

    expect($employee->fresh())->not->toBeNull();
});

test('roles 5 through 8 can upload and delete employee documents', function (int $role) {
    config(['payroll.tenant_code' => 'factoryv2']);
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    $user = User::factory()->create(['role' => $role]);
    $employee = authorizationTestEmployee(['id_file_karyawan' => "DOCROLE{$role}"]);
    $path = "employees/factoryv2/DOCROLE{$role}/ktp-01.pdf";

    $this->actingAs($user)
        ->post(route('admin.employees.files.store', $employee), [
            'type' => 'ktp',
            'file' => UploadedFile::fake()->create('ktp.pdf', 100, 'application/pdf'),
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('tenant_s3')->exists($path))->toBeTrue()
        ->and(Storage::disk('payroll_s3')->exists($path))->toBeFalse()
        ->and(Storage::disk('tenant_s3')->exists("Applicants/DOCROLE{$role}/ktp-01.pdf"))->toBeFalse();

    $this->actingAs($user)
        ->delete(route('admin.employees.files.destroy', $employee), ['path' => $path])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('tenant_s3')->exists($path))->toBeFalse()
        ->and($employee->fresh())->not->toBeNull();

    $this->actingAs($user)
        ->get(route('admin.employees.show', $employee))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('files', 0));
})->with([5, 6, 7, 8]);

test('roles below 5 cannot upload or delete employee documents', function () {
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    $user = User::factory()->create(['role' => 4]);
    $employee = authorizationTestEmployee(['id_file_karyawan' => 'DOCROLE4']);
    $path = 'Applicants/DOCROLE4/ktp-01.pdf';
    Storage::disk('payroll_s3')->put($path, 'document');

    $this->actingAs($user)
        ->post(route('admin.employees.files.store', $employee), [
            'type' => 'ktp',
            'file' => UploadedFile::fake()->create('ktp.pdf', 100, 'application/pdf'),
        ])
        ->assertForbidden();

    $this->actingAs($user)
        ->delete(route('admin.employees.files.destroy', $employee), ['path' => $path])
        ->assertForbidden();

    expect(Storage::disk('payroll_s3')->exists($path))->toBeTrue();
});

test('employee document deletion cannot target another employee folder', function () {
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    $user = User::factory()->create(['role' => 5]);
    $employee = authorizationTestEmployee(['id_file_karyawan' => 'DOCEMP1']);
    authorizationTestEmployee(['id_file_karyawan' => 'DOCEMP2']);
    $path = 'Applicants/DOCEMP2/ktp-01.pdf';
    Storage::disk('payroll_s3')->put($path, 'other-employee-document');

    $this->actingAs($user)
        ->delete(route('admin.employees.files.destroy', $employee), ['path' => $path])
        ->assertNotFound();

    expect(Storage::disk('payroll_s3')->exists($path))->toBeTrue();
});

test('employee document deletion requires a path', function () {
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    $user = User::factory()->create(['role' => 5]);
    $employee = authorizationTestEmployee(['id_file_karyawan' => 'DOCEMPTY']);
    $path = 'Applicants/DOCEMPTY/ktp-01.pdf';
    Storage::disk('payroll_s3')->put($path, 'document');

    $this->actingAs($user)
        ->delete(route('admin.employees.files.destroy', $employee))
        ->assertSessionHasErrors('path');

    expect(Storage::disk('payroll_s3')->exists($path))->toBeTrue();
});

test('employee document deletion falls back to the legacy source bucket', function () {
    Storage::fake('payroll_s3');
    Storage::fake('tenant_s3');
    $user = User::factory()->create(['role' => 5]);
    $employee = authorizationTestEmployee(['id_file_karyawan' => 'DOCLEGACY']);
    $path = 'Applicants/DOCLEGACY/ktp-01.webp';
    Storage::disk('payroll_s3')->put($path, 'legacy-document');

    $this->actingAs($user)
        ->delete(route('admin.employees.files.destroy', $employee), ['path' => $path])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Storage::disk('payroll_s3')->exists($path))->toBeFalse()
        ->and(Storage::disk('tenant_s3')->exists($path))->toBeFalse();
});

test('senior admin can delete employee without approval', function () {
    $senior = User::factory()->create(['role' => 6]);
    $employee = authorizationTestEmployee();

    $this->actingAs($senior)
        ->delete(route('admin.employees.destroy', $employee))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($employee->fresh())->toBeNull();
});

test('global mutation lock blocks admins and senior admins while super admin and developer bypass it', function () {
    $admin = User::factory()->create(['role' => 5]);
    $senior = User::factory()->create(['role' => 6]);
    $super = User::factory()->create(['role' => 7]);
    $developer = User::factory()->create(['role' => 8]);
    app(MutationLock::class)->update(true);

    foreach ([$admin, $senior] as $user) {
        $this->actingAs($user)
            ->from(route('admin.employees.index'))
            ->post(route('admin.employees.store'), [])
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHasErrors('mutation_lock');
    }

    foreach ([$super, $developer] as $user) {
        $name = 'Bypass Variable '.$user->role;

        $this->actingAs($user)
            ->post(route('admin.payroll-variables.store'), [
                'type' => 'deduction',
                'name' => $name,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        expect(PayrollVariable::query()->where('name', $name)->exists())->toBeTrue();
    }

    $this->actingAs($super)
        ->put(route('admin.super-admin-dashboard.mutation-lock.update'), ['locked' => false])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(app(MutationLock::class)->locked())->toBeFalse();
});

test('audit center filters salary and adjustment logs down to minute precision', function () {
    $senior = User::factory()->create(['role' => 6]);
    $employee = authorizationTestEmployee();

    PayrollAuditLog::query()->create([
        'actor_name' => 'Admin',
        'actor_role' => 5,
        'event_type' => 'employee_updated',
        'subject_type' => 'karyawan',
        'subject_id' => $employee->id,
        'subject_label' => 'Gaji diubah',
        'karyawan_id' => $employee->id,
        'employee_nip' => $employee->nip,
        'employee_name' => $employee->nama,
        'changes' => [],
        'metadata' => [],
        'occurred_at' => '2026-11-29 10:15:00',
    ]);
    PayrollAuditLog::query()->create([
        'actor_name' => 'Admin',
        'actor_role' => 5,
        'event_type' => 'payroll_adjustment_updated',
        'subject_type' => 'payroll_adjustment',
        'subject_id' => 10,
        'subject_label' => 'Seragam diubah',
        'karyawan_id' => $employee->id,
        'employee_nip' => $employee->nip,
        'employee_name' => $employee->nama,
        'changes' => [],
        'metadata' => [],
        'occurred_at' => '2026-11-29 10:16:00',
    ]);

    $this->actingAs($senior)
        ->get(route('admin.senior-admin-dashboard.index', [
            'audit_category' => 'adjustment',
            'audit_from' => '2026-11-29T10:15',
            'audit_to' => '2026-11-29T10:16',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('SeniorAdmin/Dashboard')
            ->where('auditLogs.total', 1)
            ->where('auditLogs.data.0.event_type', 'payroll_adjustment_updated'));
});

test('super admin and senior admin pages are exclusive except for developer', function () {
    $senior = User::factory()->create(['role' => 6]);
    $super = User::factory()->create(['role' => 7]);
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($senior)->get(route('admin.senior-admin-dashboard.index'))->assertOk();
    $this->actingAs($senior)->get(route('admin.super-admin-dashboard.index'))->assertForbidden();

    $this->actingAs($super)->get(route('admin.super-admin-dashboard.index'))->assertOk();
    $this->actingAs($super)->get(route('admin.senior-admin-dashboard.index'))->assertForbidden();

    $this->actingAs($developer)->get(route('admin.super-admin-dashboard.index'))->assertOk();
    $this->actingAs($developer)->get(route('admin.senior-admin-dashboard.index'))->assertOk();
});
