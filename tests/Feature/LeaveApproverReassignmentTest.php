<?php

use App\Enums\KaryawanStatus;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\KaryawanEmploymentEvent;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    config([
        'payroll.company_code' => 'factory',
        'services.presensi_internal.base_url' => 'https://presensi.test/api/v1',
        'services.presensi_internal.token' => 'service-token',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        '*/internal/users/workflow-roles/bulk' => Http::response([
            'message' => 'updated',
            'updated' => 2,
        ]),
    ]);
});

test('manager assignment and pending request move to replacement and roles are synchronized', function (): void {
    $company = Company::factory()->create(['code' => 'factory']);
    $admin = User::factory()->create(['role' => 8]);
    $oldManager = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 850001,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $replacement = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 850002,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $requester = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 850003,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'leave_manager_nip' => $oldManager->nip,
    ]);
    $leaveRequest = LeaveRequest::query()->create([
        'karyawan_id' => $requester->id,
        'status' => 'pending_manager',
        'type' => 'leave',
        'starts_on' => '2026-12-20',
        'ends_on' => '2026-12-20',
        'total_days' => 1,
        'reason' => 'Test reassignment',
        'requested_by_nip' => $requester->nip,
        'manager_nip' => $oldManager->nip,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.developer-settings.index', ['section' => 'leave-settings']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('leaveApproverAssignments.manager.0.nip', $oldManager->nip)
            ->where('leaveApproverAssignments.manager.0.assigned_employee_count', 1)
            ->where('leaveApproverAssignments.manager.0.pending_request_count', 1));

    $this->actingAs($admin)
        ->getJson(route('admin.developer-settings.leave-approvers.options', ['search' => (string) $replacement->nip]))
        ->assertOk()
        ->assertJsonFragment([
            'nip' => $replacement->nip,
            'name' => $replacement->nama,
        ]);

    $this->actingAs($admin)
        ->post(route('admin.developer-settings.leave-approvers.reassign'), [
            'role_type' => 'manager',
            'old_nip' => $oldManager->nip,
            'replacement_nip' => $replacement->nip,
            'reason' => 'Manager lama resigned.',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($requester->refresh()->leave_manager_nip)->toBe($replacement->nip)
        ->and($leaveRequest->refresh()->manager_nip)->toBe($replacement->nip);

    $event = KaryawanEmploymentEvent::query()->latest('id')->firstOrFail();
    expect($event->event_type)->toBe('leave_approver_reassigned')
        ->and($event->integration_status)->toBe('completed')
        ->and($event->snapshot['old_role'])->toBe(1)
        ->and($event->snapshot['replacement_role'])->toBe(4);

    Http::assertSent(fn ($request): bool => str_ends_with(
        $request->url(),
        '/internal/users/workflow-roles/bulk',
    ) && collect($request['roles'])->contains(
        fn (array $role): bool => $role['nip'] === $replacement->nip && $role['role'] === 4,
    ) && collect($request['roles'])->contains(
        fn (array $role): bool => $role['nip'] === $oldManager->nip && $role['role'] === 1,
    ));
});

test('supervisor reassignment updates supervisor requests and role', function (): void {
    $company = Company::factory()->create(['code' => 'factory']);
    $admin = User::factory()->create(['role' => 8]);
    $oldSupervisor = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 860001,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $replacement = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 860002,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $requester = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 860003,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'leave_supervisor_nip' => $oldSupervisor->nip,
    ]);
    $leaveRequest = LeaveRequest::query()->create([
        'karyawan_id' => $requester->id,
        'status' => 'pending_supervisor',
        'type' => 'permission',
        'starts_on' => '2026-12-21',
        'ends_on' => '2026-12-21',
        'total_days' => 1,
        'reason' => 'Test supervisor reassignment',
        'requested_by_nip' => $requester->nip,
        'supervisor_nip' => $oldSupervisor->nip,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.developer-settings.leave-approvers.reassign'), [
            'role_type' => 'supervisor',
            'old_nip' => $oldSupervisor->nip,
            'replacement_nip' => $replacement->nip,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($requester->refresh()->leave_supervisor_nip)->toBe($replacement->nip)
        ->and($leaveRequest->refresh()->supervisor_nip)->toBe($replacement->nip);

    Http::assertSent(fn ($request): bool => collect($request['roles'])->contains(
        fn (array $role): bool => $role['nip'] === $replacement->nip && $role['role'] === 3,
    ) && collect($request['roles'])->contains(
        fn (array $role): bool => $role['nip'] === $oldSupervisor->nip && $role['role'] === 1,
    ));
});

test('employee who reports to the old approver can become the replacement', function (): void {
    $company = Company::factory()->create(['code' => 'factory']);
    $admin = User::factory()->create(['role' => 8]);
    $oldManager = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 870001,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
    ]);
    $replacement = Karyawan::factory()->create([
        'company_id' => $company->id,
        'nip' => 870002,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'leave_manager_nip' => $oldManager->nip,
    ]);

    $this->actingAs($admin)
        ->post(route('admin.developer-settings.leave-approvers.reassign'), [
            'role_type' => 'manager',
            'old_nip' => $oldManager->nip,
            'replacement_nip' => $replacement->nip,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect($replacement->refresh())
        ->leave_manager_nip->toBeNull();

    Http::assertSent(fn ($request): bool => collect($request['roles'])->contains(
        fn (array $role): bool => $role['nip'] === $replacement->nip && $role['role'] === 4,
    ));
});

test('only developer can access leave approver reassignment endpoint', function (): void {
    $superAdmin = User::factory()->create(['role' => 7]);

    $this->actingAs($superAdmin)
        ->post(route('admin.developer-settings.leave-approvers.reassign'), [
            'role_type' => 'manager',
            'old_nip' => 1,
            'replacement_nip' => 2,
        ])
        ->assertForbidden();
});
