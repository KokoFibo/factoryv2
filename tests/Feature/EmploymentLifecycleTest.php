<?php

use App\Enums\KaryawanStatus;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\KaryawanEmploymentEvent;
use App\Models\LeaveRequest;
use App\Models\User;
use App\Support\Payroll\KaryawanEmploymentService;
use App\Support\Payroll\MutationLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config([
        'payroll.tenant_code' => 'factory',
        'services.presensi_internal.base_url' => 'https://presensi.test/api/v1',
        'services.presensi_internal.token' => 'test-service-token',
    ]);
});

function reinstatementEmployee(array $overrides = []): Karyawan
{
    return Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'tanggal_bergabung' => '2024-01-01',
        'tanggal_resigned' => '2026-11-30',
        'email' => 'old.employee@example.com',
        'nip' => 880001,
        ...$overrides,
    ]);
}

test('admin can reinstate a resigned employee and store employment history', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = reinstatementEmployee();
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/reinstatements' => Http::response([
            'resolved_nip' => 990001,
            'presensi_user_id' => 44,
            'email' => 'new.employee@example.com',
            'email_sent' => true,
        ]),
    ]);

    $this->actingAs($admin)
        ->post(route('admin.employees.reinstate', $employee), [
            'new_email' => 'new.employee@example.com',
            'target_status' => 'PKWTT',
            'active_from' => '2026-12-10',
            'reason' => 'Karyawan dipanggil kembali.',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('employment_feedback', fn (array $feedback): bool => $feedback['type'] === 'success'
            && $feedback['title'] === 'Karyawan berhasil di-reinstate'
            && str_contains($feedback['message'], 'new.employee@example.com')
            && str_contains($feedback['message'], '990001'));

    $employee->refresh();
    $event = KaryawanEmploymentEvent::query()->latest('id')->firstOrFail();

    expect($employee->status_karyawan)->toBe(KaryawanStatus::Pkwtt)
        ->and($employee->nip)->toBe(990001)
        ->and($employee->email)->toBe('new.employee@example.com')
        ->and($employee->tanggal_bergabung->toDateString())->toBe('2026-12-10')
        ->and($employee->tanggal_resigned)->toBeNull()
        ->and($event->event_type)->toBe('reinstatement')
        ->and($event->from_status)->toBe('Resigned')
        ->and($event->to_status)->toBe('PKWTT')
        ->and($event->snapshot['nip'])->toBe(880001)
        ->and($event->integration_status)->toBe('completed');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://presensi.test/api/v1/internal/reinstatements'
        && $request['db_code'] === 'factory'
        && $request['nip'] === 880001
        && $request['new_email'] === 'new.employee@example.com');
});

test('blacklisted employee cannot be reinstated', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = reinstatementEmployee([
        'status_karyawan' => KaryawanStatus::Blacklist->value,
        'tanggal_resigned' => null,
        'tanggal_blacklist' => '2026-11-30',
    ]);
    Http::preventStrayRequests();

    $this->actingAs($admin)
        ->from(route('admin.employees.show', $employee))
        ->post(route('admin.employees.reinstate', $employee), [
            'new_email' => 'new.employee@example.com',
            'target_status' => 'PKWT',
            'active_from' => '2026-12-10',
        ])
        ->assertRedirect(route('admin.employees.show', $employee))
        ->assertSessionHasErrors('status_karyawan');

    expect($employee->refresh()->status_karyawan)->toBe(KaryawanStatus::Blacklist);
});

test('payroll rolls back when presensi rejects reinstate because email failed', function () {
    $admin = User::factory()->create(['role' => 6]);
    $employee = reinstatementEmployee();
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/reinstatements' => Http::response([
            'message' => 'Reinstate dibatalkan. Email gagal; perubahan dikembalikan.',
            'rolled_back' => true,
        ], 422),
    ]);

    $this->actingAs($admin)
        ->from(route('admin.employees.show', $employee))
        ->post(route('admin.employees.reinstate', $employee), [
            'new_email' => 'failed-email@example.com',
            'target_status' => 'PKWT',
            'active_from' => '2026-12-10',
        ])
        ->assertRedirect(route('admin.employees.show', $employee))
        ->assertSessionHasErrors('reinstate');

    expect($employee->refresh())
        ->status_karyawan->toBe(KaryawanStatus::Resigned)
        ->email->toBe('old.employee@example.com');
    expect(KaryawanEmploymentEvent::query()->count())->toBe(0);
});

test('missing presensi configuration is reported as a reinstate form error', function () {
    config(['services.presensi_internal.token' => '']);
    $admin = User::factory()->create(['role' => 6]);
    $employee = reinstatementEmployee();
    Http::preventStrayRequests();

    $this->actingAs($admin)
        ->from(route('admin.employees.show', $employee))
        ->post(route('admin.employees.reinstate', $employee), [
            'new_email' => 'new.employee@example.com',
            'target_status' => 'PKWT',
            'active_from' => '2026-12-10',
        ])
        ->assertRedirect(route('admin.employees.show', $employee))
        ->assertSessionHasErrors([
            'reinstate' => 'PRESENSI_INTERNAL_TOKEN belum dikonfigurasi.',
        ]);

    expect($employee->refresh()->status_karyawan)->toBe(KaryawanStatus::Resigned);
    expect(KaryawanEmploymentEvent::query()->count())->toBe(0);
});

test('terminal employment status uses permanent deactivation without an undo deadline', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
        'email' => 'permanent.employee@example.com',
    ]);
    $service = app(KaryawanEmploymentService::class);
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/employees/deactivate' => Http::response([
            'message' => 'deleted',
            'user_found' => true,
            'deleted' => true,
        ]),
    ]);
    $snapshot = $service->snapshot($employee);
    $employee->update([
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'tanggal_resigned' => '2026-12-01',
    ]);
    $event = $service->recordStatusChange(
        employee: $employee->refresh(),
        previousStatus: KaryawanStatus::Pkwt,
        previousJoinDate: CarbonImmutable::parse('2025-01-01'),
        previousResignedAt: null,
        previousBlacklistedAt: null,
        previousEmail: 'permanent.employee@example.com',
        actor: $admin,
        snapshot: $snapshot,
    );

    Http::assertSent(fn ($request): bool => $request->url() === 'https://presensi.test/api/v1/internal/employees/deactivate'
        && $request['nip'] === $employee->nip
        && $request['operation_id'] === $event->operation_id);

    expect($event->undo_deadline_at)->toBeNull();
});

test('dashboard terminates active employees with the confirmation date and presensi contract', function (
    string $targetStatus,
    string $routeName,
    string $dateField,
    string $apiStatus,
) {
    $this->travelTo('2026-12-18 10:30:00');
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
        'email' => 'active.employee@example.com',
    ]);
    $otherDateField = $dateField === 'tanggal_resigned'
        ? 'tanggal_blacklist'
        : 'tanggal_resigned';
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/employees/deactivate' => Http::response([
            'message' => 'deactivated',
            'user_found' => true,
        ]),
    ]);

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route($routeName, $employee), [
            'tanggal_resigned' => '2000-01-01',
            'tanggal_blacklist' => '2000-01-01',
        ])
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasNoErrors();

    $employee->refresh();
    $event = KaryawanEmploymentEvent::query()->latest('id')->firstOrFail();

    expect($employee->status_karyawan->value)->toBe($targetStatus)
        ->and($employee->{$dateField}->toDateString())->toBe('2026-12-18')
        ->and($employee->{$otherDateField})->toBeNull()
        ->and($employee->tanggal_update->toDateString())->toBe('2026-12-18')
        ->and($event->event_type)->toBe('status_changed')
        ->and($event->from_status)->toBe('PKWT')
        ->and($event->to_status)->toBe($targetStatus)
        ->and($event->effective_at->toDateString())->toBe('2026-12-18')
        ->and($event->reason)->toBe('Perubahan status melalui dashboard')
        ->and($event->integration_status)->toBe('completed');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://presensi.test/api/v1/internal/employees/deactivate'
        && $request['nip'] === $employee->nip
        && $request['status'] === $apiStatus
        && $request['date'] === '2026-12-18');
})->with([
    'resigned' => ['Resigned', 'admin.employees.resign', 'tanggal_resigned', 'resigned'],
    'blacklist' => ['Blacklist', 'admin.employees.blacklist', 'tanggal_blacklist', 'blacklist'],
]);

test('dashboard quick termination rolls back when presensi rejects deactivation', function () {
    $this->travelTo('2026-12-18 10:30:00');
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/employees/deactivate' => Http::response([
            'message' => 'Layanan menolak penonaktifan.',
        ], 422),
    ]);

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.blacklist', $employee))
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasErrors([
            'status_karyawan' => 'Layanan menolak penonaktifan.',
        ]);

    expect($employee->refresh())
        ->status_karyawan->toBe(KaryawanStatus::Pkwt)
        ->tanggal_blacklist->toBeNull()
        ->and(KaryawanEmploymentEvent::query()->count())->toBe(0);
});

test('dashboard quick termination rejects employees that are no longer active', function () {
    $admin = User::factory()->create(['role' => 5]);
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Resigned->value,
        'tanggal_bergabung' => '2025-01-01',
        'tanggal_resigned' => '2026-12-01',
        'tanggal_blacklist' => null,
    ]);
    Http::preventStrayRequests();

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.blacklist', $employee))
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasErrors([
            'status_karyawan' => 'Hanya karyawan aktif yang dapat diproses dari dashboard.',
        ]);

    expect($employee->refresh())
        ->status_karyawan->toBe(KaryawanStatus::Resigned)
        ->tanggal_blacklist->toBeNull()
        ->and(KaryawanEmploymentEvent::query()->count())->toBe(0);
});

test('dashboard quick termination applies leave approver rules', function () {
    $company = Company::factory()->create(['code' => 'factory']);
    $admin = User::factory()->create(['role' => 5]);
    $manager = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 871001,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
    ]);
    Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 871002,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'leave_manager_nip' => $manager->nip,
    ]);
    Http::preventStrayRequests();

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.resign', $manager))
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasErrors([
            'status_karyawan' => 'Karyawan masih menjadi Manager atau Supervisor pada data karyawan atau pengajuan cuti pending. Pindahkan assignment melalui Developer Settings → Pengaturan Cuti terlebih dahulu.',
        ]);

    expect($manager->refresh())
        ->status_karyawan->toBe(KaryawanStatus::Pkwt)
        ->tanggal_resigned->toBeNull()
        ->and(KaryawanEmploymentEvent::query()->count())->toBe(0);
});

test('dashboard quick termination follows role authorization and mutation lock rules', function () {
    $employee = Karyawan::factory()->create([
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
    ]);
    $restrictedUser = User::factory()->create(['role' => 4]);
    $admin = User::factory()->create(['role' => 5]);
    $superAdmin = User::factory()->create(['role' => 7]);
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/employees/deactivate' => Http::response([
            'message' => 'deactivated',
            'user_found' => true,
        ]),
    ]);

    $this->actingAs($restrictedUser)
        ->post(route('admin.employees.resign', $employee))
        ->assertForbidden();

    expect($employee->refresh()->status_karyawan)->toBe(KaryawanStatus::Pkwt);

    app(MutationLock::class)->update(true);

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.resign', $employee))
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasErrors('mutation_lock');

    expect($employee->refresh()->status_karyawan)->toBe(KaryawanStatus::Pkwt);

    $this->actingAs($superAdmin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.resign', $employee))
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasNoErrors();

    expect($employee->refresh()->status_karyawan)->toBe(KaryawanStatus::Resigned);
});

test('dashboard bulk termination processes eligible employees and reports partial failures', function () {
    $this->travelTo('2026-12-18 11:00:00');
    $company = Company::factory()->create(['code' => 'factory']);
    $admin = User::factory()->create(['role' => 5]);
    $eligibleEmployee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 872001,
        'nama' => 'Eligible Bulk Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    $blockedManager = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 872002,
        'nama' => 'Blocked Bulk Manager',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
    ]);
    Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 872003,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'leave_manager_nip' => $blockedManager->nip,
    ]);
    $presensiFailedEmployee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 872004,
        'nama' => 'Presensi Failed Bulk Employee',
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
        'tanggal_resigned' => null,
        'tanggal_blacklist' => null,
    ]);
    Http::preventStrayRequests();
    Http::fake(function ($request) {
        if (($request['nip'] ?? null) === 872004) {
            return Http::response([
                'message' => 'Akun Presensi gagal dinonaktifkan.',
            ], 422);
        }

        return Http::response([
            'message' => 'deactivated',
            'user_found' => true,
        ]);
    });

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.employment-status.bulk'), [
            'employee_ids' => [
                $eligibleEmployee->uuid,
                $blockedManager->uuid,
                $presensiFailedEmployee->uuid,
            ],
            'status' => KaryawanStatus::Resigned->value,
            'tanggal_resigned' => '2000-01-01',
        ])
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('employment_bulk_feedback', function (array $feedback): bool {
            $failedItems = collect($feedback['failed_items']);

            return $feedback['type'] === 'warn'
                && $feedback['succeeded'] === 1
                && $feedback['failed'] === 2
                && $failedItems->contains(fn (array $item): bool => $item['name'] === 'Blocked Bulk Manager'
                    && str_contains($item['reason'], 'Manager atau Supervisor'))
                && $failedItems->contains(fn (array $item): bool => $item['name'] === 'Presensi Failed Bulk Employee'
                    && $item['reason'] === 'Akun Presensi gagal dinonaktifkan.');
        });

    $event = KaryawanEmploymentEvent::query()->sole();

    expect($eligibleEmployee->refresh())
        ->status_karyawan->toBe(KaryawanStatus::Resigned)
        ->tanggal_resigned->toDateString()->toBe('2026-12-18')
        ->and($blockedManager->refresh()->status_karyawan)->toBe(KaryawanStatus::Pkwt)
        ->and($presensiFailedEmployee->refresh()->status_karyawan)->toBe(KaryawanStatus::Pkwt)
        ->and($event->karyawan_id)->toBe($eligibleEmployee->id)
        ->and($event->effective_at->toDateString())->toBe('2026-12-18')
        ->and($event->reason)->toBe('Perubahan status melalui dashboard (bulk)');
});

test('dashboard bulk termination validates the selection and status', function () {
    $admin = User::factory()->create(['role' => 5]);
    Http::preventStrayRequests();

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.employment-status.bulk'), [
            'employee_ids' => [],
            'status' => KaryawanStatus::Resigned->value,
        ])
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasErrors('employee_ids');

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.employment-status.bulk'), [
            'employee_ids' => ['00000000-0000-4000-8000-000000000099'],
            'status' => KaryawanStatus::Resigned->value,
        ])
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasErrors('employee_ids');

    $this->actingAs($admin)
        ->from(route('admin.dashboard'))
        ->post(route('admin.employees.employment-status.bulk'), [
            'employee_ids' => ['00000000-0000-4000-8000-000000000099'],
            'status' => 'Aktif',
        ])
        ->assertRedirect(route('admin.dashboard'))
        ->assertSessionHasErrors('status');
});

test('terminal status is blocked while employee is a pending leave approver', function () {
    $company = Company::factory()->create(['code' => 'factory']);
    $employee = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 870001,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'tanggal_bergabung' => '2025-01-01',
    ]);
    $requester = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 870002,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    LeaveRequest::query()->create([
        'karyawan_id' => $requester->id,
        'status' => 'pending_manager',
        'type' => 'leave',
        'starts_on' => '2026-12-20',
        'ends_on' => '2026-12-20',
        'total_days' => 1,
        'reason' => 'Test approval',
        'requested_by_nip' => $requester->nip,
        'manager_nip' => $employee->nip,
    ]);

    expect(fn () => app(KaryawanEmploymentService::class)
        ->assertNoLeaveApproverAssignments($employee))
        ->toThrow(
            ValidationException::class,
            'Karyawan masih menjadi Manager atau Supervisor pada data karyawan atau pengajuan cuti pending. Pindahkan assignment melalui Developer Settings',
        );
});

test('terminal status is blocked while employee is assigned as manager for another employee', function (): void {
    $company = Company::factory()->create(['code' => 'factory']);
    $manager = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 870011,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 870012,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'leave_manager_nip' => $manager->nip,
    ]);

    expect(fn () => app(KaryawanEmploymentService::class)
        ->assertNoLeaveApproverAssignments($manager))
        ->toThrow(
            ValidationException::class,
            'Karyawan masih menjadi Manager atau Supervisor pada data karyawan atau pengajuan cuti pending. Pindahkan assignment melalui Developer Settings',
        );
});
