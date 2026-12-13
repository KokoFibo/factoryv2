<?php

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Models\AnnualLeavePolicy;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Karyawan;
use App\Models\LeaveRequest;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

function leaveWorkflowToken(string $source, string $dbCode, int $nip, int $role, int $outsource): string
{
    $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    $payload = $encode(json_encode([
        'v' => 1,
        'source' => $source,
        'db_code' => $dbCode,
        'nip' => $nip,
        'user_id' => $nip,
        'role' => $role,
        'outsource' => $outsource,
        'exp' => now()->addMinutes(10)->timestamp,
    ], JSON_THROW_ON_ERROR));

    return $payload.'.'.$encode(hash_hmac('sha256', $payload, 'attendance-secret', true));
}

function leaveWorkflowEmployee(Company $company, array $overrides = []): Karyawan
{
    return Karyawan::factory()->create([
        'company_id' => $company->id,
        'status_karyawan' => KaryawanStatus::Pkwt->value,
        'outsource' => OutsourceType::NonOs->value,
        'metode_penggajian' => PayrollMethod::Monthly->value,
        'tanggal_bergabung' => '2024-01-01',
        ...$overrides,
    ]);
}

beforeEach(function (): void {
    Queue::fake();
    config([
        'payroll.company_code' => 'factoryv2',
        'services.attendance_api.secret' => 'attendance-secret',
        'services.attendance_api.source_uuid' => '11111111-1111-4111-8111-111111111111',
    ]);
    AnnualLeavePolicy::query()->create([
        'year' => 2026,
        'entitlement_days' => 12,
        'carry_over_max_days' => 0,
    ]);
    Setting::putMany('leave', [
        'employee_request_enabled' => true,
        'approval_mode' => 'direct_manager',
        'payroll_methods' => 'monthly',
    ]);
});

test('direct manager workflow waits for hr before writing attendance and balance', function () {
    $company = Company::factory()->create(['code' => 'factoryv2']);
    $manager = leaveWorkflowEmployee($company, ['nip' => 8011, 'nama' => 'Manager']);
    $employee = leaveWorkflowEmployee($company, [
        'nip' => 8001,
        'nama' => 'Requester',
        'leave_manager_nip' => $manager->nip,
    ]);
    $path = '/api/v1/presensi/11111111-1111-4111-8111-111111111111';

    $this->withToken(leaveWorkflowToken(
        '11111111-1111-4111-8111-111111111111',
        'factoryv2',
        $employee->nip,
        1,
        0,
    ))->postJson($path.'/leave', [
        'type' => 'leave',
        'starts_on' => '2026-11-02',
        'ends_on' => '2026-11-04',
        'reason' => 'Keperluan keluarga',
        'use_annual_leave' => true,
    ])->assertCreated()
        ->assertJsonPath('request.status', 'pending_manager');

    $leaveRequest = LeaveRequest::query()->firstOrFail();
    expect(AttendanceRecord::query()->count())->toBe(0)
        ->and((float) $leaveRequest->annual_leave_days)->toBe(0.0);

    $this->withToken(leaveWorkflowToken(
        '11111111-1111-4111-8111-111111111111',
        'factoryv2',
        $manager->nip,
        4,
        0,
    ))->postJson($path.'/leave/'.$leaveRequest->id.'/approve')
        ->assertOk()
        ->assertJsonPath('request.status', 'pending_hr');

    $admin = User::factory()->create(['role' => 5]);
    $this->actingAs($admin)
        ->post(route('admin.leave-requests.confirm', $leaveRequest))
        ->assertRedirect();

    expect($leaveRequest->refresh()->status)->toBe('approved')
        ->and(AttendanceRecord::query()->where('leave_request_id', $leaveRequest->id)->count())->toBe(3)
        ->and((float) $leaveRequest->annual_leave_days)->toBe(3.0);
});

test('two step workflow requires supervisor and manager assignments', function () {
    Setting::putMany('leave', [
        'employee_request_enabled' => true,
        'approval_mode' => 'supervisor_then_manager',
        'payroll_methods' => 'monthly',
    ]);
    $company = Company::factory()->create(['code' => 'factoryv2']);
    $supervisor = leaveWorkflowEmployee($company, ['nip' => 8021]);
    $manager = leaveWorkflowEmployee($company, ['nip' => 8022]);
    $employee = leaveWorkflowEmployee($company, [
        'nip' => 8020,
        'leave_supervisor_nip' => $supervisor->nip,
        'leave_manager_nip' => $manager->nip,
    ]);
    $path = '/api/v1/presensi/11111111-1111-4111-8111-111111111111/leave';

    $this->withToken(leaveWorkflowToken(
        '11111111-1111-4111-8111-111111111111',
        'factoryv2',
        $employee->nip,
        1,
        0,
    ))->postJson($path, [
        'type' => 'permission',
        'starts_on' => '2026-11-02',
        'ends_on' => '2026-11-02',
        'reason' => 'Keperluan administrasi',
    ])->assertCreated()
        ->assertJsonPath('request.status', 'pending_supervisor');

    $leaveRequest = LeaveRequest::query()->firstOrFail();
    $approvalPath = '/api/v1/presensi/11111111-1111-4111-8111-111111111111/leave/'.$leaveRequest->id.'/approve';

    $this->withToken(leaveWorkflowToken(
        '11111111-1111-4111-8111-111111111111',
        'factoryv2',
        $supervisor->nip,
        3,
        0,
    ))->postJson($approvalPath)->assertOk()
        ->assertJsonPath('request.status', 'pending_manager');

    $this->withToken(leaveWorkflowToken(
        '11111111-1111-4111-8111-111111111111',
        'factoryv2',
        $manager->nip,
        4,
        0,
    ))->postJson($approvalPath)->assertOk()
        ->assertJsonPath('request.status', 'pending_hr');
});

test('os and disallowed payroll methods are rejected before request creation', function () {
    $company = Company::factory()->create(['code' => 'factoryv2']);
    $manager = leaveWorkflowEmployee($company, ['nip' => 8031]);
    $osEmployee = leaveWorkflowEmployee($company, [
        'nip' => 8030,
        'outsource' => OutsourceType::Os->value,
        'leave_manager_nip' => $manager->nip,
    ]);
    $hourlyEmployee = leaveWorkflowEmployee($company, [
        'nip' => 8032,
        'metode_penggajian' => PayrollMethod::Hourly->value,
        'leave_manager_nip' => $manager->nip,
    ]);
    $path = '/api/v1/presensi/11111111-1111-4111-8111-111111111111/leave';
    $payload = [
        'type' => 'leave',
        'starts_on' => '2026-11-02',
        'ends_on' => '2026-11-02',
        'reason' => 'Uji kelayakan',
    ];

    $this->withToken(leaveWorkflowToken(
        '11111111-1111-4111-8111-111111111111',
        'factoryv2',
        $osEmployee->nip,
        1,
        1,
    ))->postJson($path, $payload)->assertUnprocessable();

    $this->withToken(leaveWorkflowToken(
        '11111111-1111-4111-8111-111111111111',
        'factoryv2',
        $hourlyEmployee->nip,
        1,
        0,
    ))->postJson($path, $payload)->assertUnprocessable();

    expect(LeaveRequest::query()->count())->toBe(0);
});

test('disabled employee request feature keeps history readable but blocks submission', function () {
    Setting::putMany('leave', [
        'employee_request_enabled' => false,
        'approval_mode' => 'direct_manager',
        'payroll_methods' => 'monthly_hourly',
    ]);
    $company = Company::factory()->create(['code' => 'factoryv2']);
    $manager = leaveWorkflowEmployee($company, ['nip' => 8041]);
    $employee = leaveWorkflowEmployee($company, [
        'nip' => 8040,
        'leave_manager_nip' => $manager->nip,
    ]);
    $path = '/api/v1/presensi/11111111-1111-4111-8111-111111111111';
    $token = leaveWorkflowToken(
        '11111111-1111-4111-8111-111111111111',
        'factoryv2',
        $employee->nip,
        1,
        0,
    );

    $this->withToken($token)
        ->getJson($path.'/leave')
        ->assertOk()
        ->assertJsonPath('feature_enabled', false)
        ->assertJsonPath('can_request', false);

    $this->withToken($token)
        ->postJson($path.'/leave', [
            'type' => 'leave',
            'starts_on' => '2026-11-02',
            'ends_on' => '2026-11-02',
            'reason' => 'Uji fitur nonaktif',
        ])
        ->assertUnprocessable();
});
