<?php

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\Setting;
use App\Models\User;
use App\Support\Payroll\KaryawanMigrationService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery\MockInterface;

test('developer settings are available only to developers', function (int $role, int $status) {
    $user = User::factory()->create(['role' => $role]);

    $this->actingAs($user)
        ->get('/admin/developer-settings')
        ->assertStatus($status);
})->with([
    'developer' => [8, 200],
    'super admin' => [7, 403],
    'admin' => [5, 403],
]);

test('developer settings explain when the source database is not configured', function () {
    $developer = User::factory()->create(['role' => 8]);
    config()->set('database.source_database', null);

    $this->actingAs($developer)
        ->get('/admin/developer-settings')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('sourceDatabase', '')
            ->where('preview.error', 'DB_SOURCE_DATABASE belum diisi di file .env.'));
});

test('legacy salary history preview requires a configured source database', function () {
    $developer = User::factory()->create(['role' => 8]);
    config()->set('database.source_database', null);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.legacy-salary-history.preview'))
        ->assertRedirect()
        ->assertSessionHasErrors([
            'legacy_salary_history' => 'DB_SOURCE_DATABASE belum diisi.',
        ]);
});

test('developer settings render the selected master data resource', function () {
    $developer = User::factory()->create(['role' => 8]);
    Company::factory()->create(['name' => 'Company Alpha']);
    config()->set('database.source_database', 'legacy_payroll');

    $this->actingAs($developer)
        ->get('/admin/developer-settings?resource=companies')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('DeveloperSettings/Index')
            ->where('resource', 'companies')
            ->where('sourceDatabase', 'legacy_payroll')
            ->has('records.data', 1)
            ->where('applicationSettings.company_name', 'Yifang Factory')
            ->has('calendarOverrides', 0)
            ->has('specialWorkSchedules', 0));
});

test('developer can update organization and payroll parameters', function () {
    $developer = User::factory()->create(['role' => 8]);
    $this->seed(SettingsSeeder::class);

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.application-settings.update'), [
            'company_name' => 'PT Payroll Baru',
            'jp_salary_cap' => 12_000_000,
            'jkk_company_rate' => 1.25,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('settings', [
        'key' => 'company_name',
        'value' => 'PT Payroll Baru',
    ])->assertDatabaseHas('settings', [
        'key' => 'jp_salary_cap',
        'value' => '12000000',
    ])->assertDatabaseHas('settings', [
        'key' => 'jkk_company_rate',
        'value' => '1.25',
    ]);
});

test('non developers cannot update organization and payroll parameters', function () {
    $superAdmin = User::factory()->create(['role' => 7]);

    $this->actingAs($superAdmin)
        ->put(route('admin.developer-settings.application-settings.update'), [
            'company_name' => 'Tidak boleh',
            'jp_salary_cap' => 10_000_000,
            'jkk_company_rate' => 1,
        ])
        ->assertForbidden();
});

test('developer can create update and delete master data', function () {
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.master.store', 'companies'), ['name' => 'Company One'])
        ->assertRedirect(route('admin.developer-settings.index', ['resource' => 'companies']));

    $company = Company::query()->where('name', 'Company One')->firstOrFail();

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.master.update', [
            'resource' => 'companies',
            'record' => $company->id,
        ]), ['name' => 'Company Updated'])
        ->assertRedirect(route('admin.developer-settings.index', ['resource' => 'companies']));

    expect($company->refresh()->name)->toBe('Company Updated');

    $this->actingAs($developer)
        ->delete(route('admin.developer-settings.master.destroy', [
            'resource' => 'companies',
            'record' => $company->id,
        ]))
        ->assertRedirect(route('admin.developer-settings.index', ['resource' => 'companies']));

    $this->assertModelMissing($company);
});

test('developer can copy five master tables in one request', function () {
    $developer = User::factory()->create(['role' => 8]);
    $result = [
        'statistics' => [
            [
                'key' => 'company',
                'label' => 'Company',
                'source_table' => 'legacy_payroll.companies',
                'target_table' => 'companies',
                'deleted_rows' => 2,
                'source_rows' => 2,
                'created_rows' => 1,
                'updated_rows' => 0,
                'skipped_rows' => 0,
                'target_rows' => 1,
            ],
        ],
        'totals' => [
            'deleted_rows' => 2,
            'source_rows' => 2,
            'created_rows' => 1,
            'updated_rows' => 0,
            'skipped_rows' => 0,
        ],
    ];

    $this->mock(KaryawanMigrationService::class, function (MockInterface $mock) use ($result): void {
        $mock->shouldReceive('copyMasterData')->once()->andReturn($result);
    });

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.copy-master-data'))
        ->assertRedirect(route('admin.developer-settings.index', ['resource' => 'companies']))
        ->assertSessionHas('master_copy_result', $result)
        ->assertSessionHas('toast', fn (array $toast): bool => $toast['type'] === 'success'
            && str_contains($toast['message'], '2 data lama dihapus'));
});

test('non developers cannot copy reference master data', function () {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->post(route('admin.developer-settings.copy-master-data'))
        ->assertForbidden();
});

test('developer can configure leave eligibility and approval flow', function () {
    $developer = User::factory()->create(['role' => 8]);

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.leave-policy.update'), [
            'employee_request_enabled' => true,
            'approval_mode' => 'supervisor_then_manager',
            'payroll_methods' => 'monthly_hourly',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Setting::values('leave'))
        ->employee_request_enabled->toBe('1')
        ->and(Setting::values('leave'))
        ->approval_mode->toBe('supervisor_then_manager')
        ->payroll_methods->toBe('monthly_hourly');
});

test('developer can bulk assign leave manager and supervisor to all active employees', function () {
    config([
        'payroll.tenant_code' => 'factoryv2',
        'services.presensi_internal.base_url' => 'https://presensi.test/api/v1',
        'services.presensi_internal.token' => 'service-token',
    ]);
    Http::fake([
        '*/api/v1/internal/users/workflow-roles/bulk' => Http::response([
            'message' => 'updated',
        ]),
    ]);
    $company = Company::factory()->create(['code' => 'factoryv2']);
    $developer = User::factory()->create(['role' => 8]);
    $manager = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 7001,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $supervisor = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 7002,
        'status_karyawan' => KaryawanStatus::Pkwtt->value,
    ]);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 7003,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'outsource' => OutsourceType::Os->value,
    ]);

    $this->actingAs($developer)
        ->put(route('admin.developer-settings.bulk-leave-assignment.update'), [
            'manager_nip' => $manager->nip,
            'supervisor_nip' => $supervisor->nip,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($employee->refresh())
        ->leave_manager_nip->toBe(7001)
        ->leave_supervisor_nip->toBe(7002)
        ->and($manager->refresh())->leave_manager_nip->toBeNull()
        ->and($supervisor->refresh())->leave_supervisor_nip->toBeNull();

    Http::assertSent(fn ($request): bool => str_ends_with(
        $request->url(),
        '/api/v1/internal/users/workflow-roles/bulk',
    ) && collect($request['roles'])->contains(
        fn (array $role): bool => $role['nip'] === 7001 && $role['role'] === 4,
    ) && collect($request['roles'])->contains(
        fn (array $role): bool => $role['nip'] === 7002 && $role['role'] === 3,
    ));
});

test('developer can synchronize destination employees from source without deleting related data', function () {
    $developer = User::factory()->create(['role' => 8]);
    $result = [
        'statistics' => [
            'source_rows' => 3,
            'deleted_rows' => 0,
            'inserted' => 1,
            'updated' => 2,
            'retained_target_only' => 1,
            'emails_cleared' => 0,
            'accounts_cleared' => 0,
            'directorates_cleared' => 0,
            'iuran_air_adjustments_created' => 1,
            'iuran_air_adjustments_updated' => 2,
            'iuran_air_adjustments_deactivated' => 1,
        ],
        'reference_data' => [],
    ];

    $this->mock(KaryawanMigrationService::class, function (MockInterface $mock) use ($result): void {
        $mock->shouldReceive('copy')->once()->andReturn($result);
    });

    $this->actingAs($developer)
        ->post(route('admin.developer-settings.copy'))
        ->assertRedirect(route('admin.developer-settings.index', ['resource' => 'companies']))
        ->assertSessionHas('migration_result', $result)
        ->assertSessionHas('toast', fn (array $toast): bool => $toast['type'] === 'success'
            && $toast['title'] === 'Sinkronisasi karyawan selesai'
            && str_contains($toast['message'], '1 karyawan baru ditambahkan')
            && str_contains($toast['message'], '2 karyawan diperbarui')
            && str_contains($toast['message'], '1 data target-only dipertahankan')
            && str_contains($toast['message'], 'Tidak ada data karyawan, attendance, atau payroll yang dihapus'));
});

test('non developers cannot replace destination employees', function () {
    $admin = User::factory()->create(['role' => 5]);

    $this->actingAs($admin)
        ->post(route('admin.developer-settings.copy'))
        ->assertForbidden();
});
