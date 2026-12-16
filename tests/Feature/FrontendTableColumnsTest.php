<?php

use App\Enums\KaryawanStatus;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\User;
use App\Support\FrontendTableColumnSettings;
use Database\Seeders\SettingsSeeder;
use Inertia\Testing\AssertableInertia as Assert;

test('employee extra columns are configured and server sortable', function () {
    $admin = User::factory()->create(['role' => 6]);
    $this->seed(SettingsSeeder::class);
    enableExtraColumn('employees', 'email');
    Karyawan::factory()->create([
        'nama' => 'Zulu Employee',
        'email' => 'zulu@example.test',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    Karyawan::factory()->create([
        'nama' => 'Alpha Employee',
        'email' => 'alpha@example.test',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $this->withoutVite();

    $this->actingAs($admin)
        ->get(route('admin.employees.index', [
            'status' => 'active',
            'sortField' => 'email',
            'sortDirection' => 'asc',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('extraColumns', fn ($columns): bool => collect($columns)->contains('key', 'email'))
            ->where('karyawans.data.0.email', 'alpha@example.test')
            ->where('karyawans.data.1.email', 'zulu@example.test'));
});

test('attendance extra columns are configured and server sortable', function () {
    $admin = User::factory()->create(['role' => 6]);
    $this->seed(SettingsSeeder::class);
    enableExtraColumn('attendance', 'company');
    $alpha = Company::factory()->create(['name' => 'Alpha Company']);
    $beta = Company::factory()->create(['name' => 'Beta Company']);
    $alphaEmployee = Karyawan::factory()->create([
        'company_id' => $alpha->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $betaEmployee = Karyawan::factory()->create([
        'company_id' => $beta->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);

    foreach ([$betaEmployee, $alphaEmployee] as $employee) {
        AttendanceRecord::factory()->for($employee)->create([
            'attendance_date' => '2026-11-03',
            'status' => 'present',
        ]);
    }

    $this->withoutVite();

    $this->actingAs($admin)
        ->get(route('admin.attendance.index', [
            'date' => '2026-11-03',
            'sort' => 'employee.company',
            'direction' => 'asc',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('extraColumns', fn ($columns): bool => collect($columns)->contains('key', 'company'))
            ->where('records.data.0.extra_values.company', 'Alpha Company')
            ->where('records.data.1.extra_values.company', 'Beta Company'));
});

test('payroll extra columns are configured and server sortable', function () {
    $admin = User::factory()->create(['role' => 8]);
    $this->seed(SettingsSeeder::class);
    enableExtraColumn('payroll', 'total_company_cost');
    $period = PayrollPeriod::factory()->create();
    $lowEmployee = Karyawan::factory()->create();
    $highEmployee = Karyawan::factory()->create();
    PayrollItem::factory()->create([
        'payroll_period_id' => $period->id,
        'karyawan_id' => $lowEmployee->id,
        'total_company_cost' => 100_000,
    ]);
    PayrollItem::factory()->create([
        'payroll_period_id' => $period->id,
        'karyawan_id' => $highEmployee->id,
        'total_company_cost' => 250_000,
    ]);
    $this->withoutVite();

    $this->actingAs($admin)
        ->get(route('admin.payroll.show', [
            'payrollPeriod' => $period,
            'sort' => 'total_company_cost',
            'direction' => 'desc',
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('extraColumns', fn ($columns): bool => collect($columns)->contains('key', 'total_company_cost'))
            ->where('items.data.0.extra_values.total_company_cost', 250_000)
            ->where('items.data.1.extra_values.total_company_cost', 100_000));
});

test('default columns remain the original defaults after custom visibility and order are saved', function () {
    $this->seed(SettingsSeeder::class);
    $settings = app(FrontendTableColumnSettings::class);
    $items = collect($settings->orderedColumns('employees'))
        ->map(fn (array $column): array => [
            'key' => $column['key'],
            'visible' => in_array($column['key'], ['no_npwp', 'pendidikan'], true),
        ])
        ->reverse()
        ->values()
        ->all();
    $settings->savePage('employees', $items);

    $page = $settings->pages()['employees'];
    $active = collect($page['columns'])->keyBy('key');
    $defaults = collect($page['default_columns'])->keyBy('key');

    expect($active['no_npwp']['visible'])->toBeTrue()
        ->and($active['pendidikan']['visible'])->toBeTrue()
        ->and($defaults['no_npwp']['visible'])->toBeFalse()
        ->and($defaults['pendidikan']['visible'])->toBeFalse()
        ->and($defaults->keys()->take(2)->all())->toBe(['nip', 'nama'])
        ->and($defaults->keys()->last())->toBe('actions');
});

function enableExtraColumn(string $page, string $visibleKey): void
{
    $settings = app(FrontendTableColumnSettings::class);
    $items = collect($settings->orderedColumns($page))
        ->map(fn (array $column): array => [
            'key' => $column['key'],
            'visible' => $column['key'] === $visibleKey,
        ])
        ->all();

    $settings->savePage($page, $items);
}
