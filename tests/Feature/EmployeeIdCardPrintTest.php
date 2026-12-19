<?php

use App\Models\Company;
use App\Models\Department;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\User;
use App\Support\Payroll\EmployeeIdCardSettings;
use Inertia\Testing\AssertableInertia as Assert;

function idCardTestEmployee(array $attributes = []): Karyawan
{
    $company = Company::factory()->create();
    $department = Department::factory()->create(['name' => 'Warehouse']);
    $jabatan = Jabatan::factory()->create(['name' => 'Admin']);

    return Karyawan::factory()->create([
        'company_id' => $company->id,
        'department_id' => $department->id,
        'jabatan_id' => $jabatan->id,
        'nip' => 12839,
        'nama' => 'Nama Rahasia Karyawan',
        'email' => 'rahasia@example.com',
        'gaji_pokok' => 15_000_000,
        ...$attributes,
    ]);
}

test('employee id card print is disabled by default and cannot be opened directly', function () {
    $employee = idCardTestEmployee();
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($developer)
        ->get(route('admin.employees.id-card.print', $employee))
        ->assertNotFound();

    $this->actingAs($developer)
        ->get(route('admin.employees.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('canPrintIdCard', false));
});

test('only developer can toggle employee id card printing', function () {
    $superAdmin = User::factory()->create(['role' => 7]);
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($superAdmin)
        ->put(route('admin.developer-settings.employee-id-card.update'), [
            'enabled' => true,
        ])
        ->assertForbidden();

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.employee-id-card.update'), [
            'enabled' => true,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('settings', [
        'group' => 'employee_id_card',
        'key' => 'employee_id_card_enabled',
        'value' => '1',
    ]);
    expect(app(EmployeeIdCardSettings::class)->enabled())->toBeTrue();

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.employee-id-card.update'), [
            'enabled' => false,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(app(EmployeeIdCardSettings::class)->enabled())->toBeFalse();
});

test('roles five through eight can print only name nip department and jabatan when enabled', function (int $role) {
    app(EmployeeIdCardSettings::class)->updateEnabled(true);
    $employee = idCardTestEmployee();
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)
        ->get(route('admin.employees.id-card.print', $employee))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Employees/IdCardPrint')
            ->where('nama', 'Nama Rahasia Karyawan')
            ->where('nip', '12839')
            ->where('department', 'Warehouse')
            ->where('jabatan', 'Admin')
            ->missing('email')
            ->missing('gaji_pokok'));
})->with([5, 6, 7, 8]);

test('id card print uses a dash when department or jabatan is empty', function () {
    app(EmployeeIdCardSettings::class)->updateEnabled(true);
    $employee = idCardTestEmployee([
        'department_id' => null,
        'jabatan_id' => null,
    ]);
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->get(route('admin.employees.id-card.print', $employee))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('nama', 'Nama Rahasia Karyawan')
            ->where('nip', '12839')
            ->where('department', '-')
            ->where('jabatan', '-'));
});

test('roles below five cannot print employee id cards', function () {
    app(EmployeeIdCardSettings::class)->updateEnabled(true);
    $employee = idCardTestEmployee();
    $user = User::factory()->create(['role' => 4]);

    $this->actingAs($user)
        ->get(route('admin.employees.id-card.print', $employee))
        ->assertForbidden();
});
