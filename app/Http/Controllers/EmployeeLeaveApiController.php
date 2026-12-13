<?php

namespace App\Http\Controllers;

use App\Models\EmployeeNotification;
use App\Models\Karyawan;
use App\Models\LeaveRequest;
use App\Models\PushSubscription;
use App\Support\Attendance\LeaveEligibilityService;
use App\Support\Attendance\LeavePolicySettings;
use App\Support\Attendance\LeaveRequestService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmployeeLeaveApiController extends Controller
{
    public function index(
        Request $request,
        LeaveEligibilityService $eligibility,
        LeavePolicySettings $policySettings,
    ): JsonResponse {
        $claims = $this->claims($request);
        $employee = $this->employee($request);
        $featureEnabled = $policySettings->employeeRequestsEnabled();
        $eligibilityError = null;

        if (! $featureEnabled) {
            $eligibilityError = 'Pengajuan cuti mandiri dinonaktifkan. Hubungi HR untuk pencatatan cuti atau izin.';
        } else {
            try {
                $eligibility->assertRequestEligible($employee, CarbonImmutable::today());
            } catch (ValidationException $exception) {
                $eligibilityError = collect($exception->errors())->flatten()->first();
            }
        }

        if ($featureEnabled && $eligibilityError === null && $employee->leave_manager_nip === null) {
            $eligibilityError = 'Manager persetujuan cuti belum ditugaskan.';
        }

        if (
            $featureEnabled
            && $eligibilityError === null
            && $policySettings->requiresSupervisor()
            && $employee->leave_supervisor_nip === null
        ) {
            $eligibilityError = 'Supervisor persetujuan cuti belum ditugaskan.';
        }

        return response()->json([
            'employee' => $this->employeePayload($employee),
            'can_request' => $eligibilityError === null,
            'eligibility_message' => $eligibilityError,
            'feature_enabled' => $featureEnabled,
            'role' => (int) ($claims['role'] ?? 1),
            'push_public_key' => config('services.web_push.public_key'),
            'notification_unread_count' => EmployeeNotification::query()
                ->where('karyawan_id', $employee->id)
                ->whereNull('read_at')
                ->count(),
            'types' => collect(LeaveRequest::TYPES)
                ->map(fn (string $label, string $value): array => compact('value', 'label'))
                ->values()
                ->all(),
            'requests' => LeaveRequest::query()
                ->where('karyawan_id', $employee->id)
                ->orderByDesc('created_at')
                ->limit(100)
                ->get()
                ->map(fn (LeaveRequest $leaveRequest): array => $this->serialize($leaveRequest)),
        ]);
    }

    public function store(
        Request $request,
        LeaveRequestService $service,
        LeavePolicySettings $policySettings,
    ): JsonResponse {
        if (! $policySettings->employeeRequestsEnabled()) {
            throw ValidationException::withMessages([
                'feature' => 'Pengajuan cuti mandiri dinonaktifkan oleh tenant.',
            ]);
        }

        $employee = $this->employee($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(LeaveRequest::TYPES))],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'reason' => ['required', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'use_annual_leave' => ['sometimes', 'boolean'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
        $data['use_annual_leave'] = $request->boolean(
            'use_annual_leave',
            $data['type'] === 'leave',
        );
        $leaveRequest = $service->createPending(
            $data,
            $employee,
            $request->file('attachment'),
        );

        return response()->json([
            'message' => 'Pengajuan berhasil dikirim untuk persetujuan.',
            'request' => $this->serialize($leaveRequest),
        ], 201);
    }

    public function approvals(
        Request $request,
        LeavePolicySettings $policySettings,
    ): JsonResponse {
        $employee = $this->employee($request);
        $role = (int) ($this->claims($request)['role'] ?? 1);

        if (! in_array($role, [3, 4], true)) {
            abort(403, 'Role ini tidak memiliki akses approval cuti.');
        }

        if (! $policySettings->employeeRequestsEnabled()) {
            return response()->json([
                'role' => $role,
                'feature_enabled' => false,
                'pending_count' => 0,
                'requests' => [],
            ]);
        }

        $status = $role === 3 ? 'pending_supervisor' : 'pending_manager';
        $column = $role === 3 ? 'supervisor_nip' : 'manager_nip';
        $requests = LeaveRequest::query()
            ->with(['karyawan:id,nip,nama,department_id,jabatan_id'])
            ->where('status', $status)
            ->where($column, $employee->nip)
            ->orderBy('created_at')
            ->limit(100)
            ->get();

        return response()->json([
            'role' => $role,
            'feature_enabled' => true,
            'pending_count' => $requests->count(),
            'requests' => $requests->map(fn (LeaveRequest $leaveRequest): array => [
                ...$this->serialize($leaveRequest),
                'employee' => [
                    'nip' => $leaveRequest->karyawan?->nip,
                    'name' => $leaveRequest->karyawan?->nama,
                    'department' => $leaveRequest->karyawan?->department()->value('name'),
                    'position' => $leaveRequest->karyawan?->jabatan()->value('name'),
                ],
            ]),
        ]);
    }

    public function approve(
        Request $request,
        LeaveRequestService $service,
        LeavePolicySettings $policySettings,
        string $source,
        LeaveRequest $leaveRequest,
    ): JsonResponse {
        if (! $policySettings->employeeRequestsEnabled()) {
            abort(403, 'Pengajuan cuti mandiri dinonaktifkan oleh tenant.');
        }

        $claims = $this->claims($request);
        $leaveRequest = $service->approveByPwa(
            $leaveRequest,
            (int) ($claims['nip'] ?? 0),
            (int) ($claims['role'] ?? 0),
        );

        return response()->json([
            'message' => $leaveRequest->status === 'pending_hr'
                ? 'Request diteruskan ke HR.'
                : 'Request diteruskan ke Manager.',
            'request' => $this->serialize($leaveRequest),
        ]);
    }

    public function reject(
        Request $request,
        LeaveRequestService $service,
        LeavePolicySettings $policySettings,
        string $source,
        LeaveRequest $leaveRequest,
    ): JsonResponse {
        if (! $policySettings->employeeRequestsEnabled()) {
            abort(403, 'Pengajuan cuti mandiri dinonaktifkan oleh tenant.');
        }

        $data = $request->validate([
            'note' => ['required', 'string', 'max:1000'],
        ]);
        $claims = $this->claims($request);
        $leaveRequest = $service->rejectByPwa(
            $leaveRequest,
            (int) ($claims['nip'] ?? 0),
            (int) ($claims['role'] ?? 0),
            $data['note'],
        );

        return response()->json([
            'message' => 'Pengajuan ditolak.',
            'request' => $this->serialize($leaveRequest),
        ]);
    }

    public function subscribe(Request $request): JsonResponse
    {
        $employee = $this->employee($request);
        $data = $request->validate([
            'endpoint' => ['required', 'url', 'max:1000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', Rule::in(['aes128gcm'])],
        ]);
        $encoding = $data['content_encoding'] ?? 'aes128gcm';

        PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => hash('sha256', $data['endpoint'])],
            [
                'karyawan_nip' => $employee->nip,
                'endpoint' => $data['endpoint'],
                'public_key' => $data['keys']['p256dh'],
                'auth_token' => $data['keys']['auth'],
                'content_encoding' => $encoding,
            ],
        );

        return response()->json(['message' => 'Notifikasi perangkat diaktifkan.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function claims(Request $request): array
    {
        $claims = $request->attributes->get('presensi_claims');
        abort_unless(is_array($claims), 401, 'Token Presensi tidak valid.');

        return $claims;
    }

    private function employee(Request $request): Karyawan
    {
        $nip = (int) $request->attributes->get('attendance_nip');
        abort_if($nip < 1, 401, 'Identitas karyawan tidak valid.');

        $employee = Karyawan::query()->where('nip', $nip)->first();
        abort_if($employee === null, 404, 'Karyawan tidak ditemukan pada tenant ini.');

        return $employee;
    }

    /**
     * @return array<string, mixed>
     */
    private function employeePayload(Karyawan $employee): array
    {
        return [
            'nip' => $employee->nip,
            'name' => $employee->nama,
            'department' => $employee->department()->value('name'),
            'position' => $employee->jabatan()->value('name'),
            'outsource' => $employee->outsource?->value,
            'payroll_method' => $employee->metode_penggajian?->value,
            'leave_supervisor_nip' => $employee->leave_supervisor_nip,
            'leave_manager_nip' => $employee->leave_manager_nip,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(LeaveRequest $leaveRequest): array
    {
        return [
            'id' => $leaveRequest->id,
            'request_code' => $leaveRequest->external_request_id,
            'status' => $leaveRequest->status,
            'status_label' => LeaveRequest::STATUSES[$leaveRequest->status] ?? $leaveRequest->status,
            'type' => $leaveRequest->type,
            'type_label' => LeaveRequest::TYPES[$leaveRequest->type] ?? $leaveRequest->type,
            'starts_on' => $leaveRequest->starts_on?->toDateString(),
            'ends_on' => $leaveRequest->ends_on?->toDateString(),
            'total_days' => $leaveRequest->total_days,
            'reason' => $leaveRequest->reason,
            'notes' => $leaveRequest->notes,
            'review_note' => $leaveRequest->rejection_note,
            'created_at' => $leaveRequest->created_at?->toIso8601String(),
            'updated_at' => $leaveRequest->updated_at?->toIso8601String(),
        ];
    }
}
