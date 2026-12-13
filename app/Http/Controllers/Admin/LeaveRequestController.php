<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SaveLeaveRequestRequest;
use App\Models\AnnualLeavePolicy;
use App\Models\LeaveRequest;
use App\Support\Attendance\LeaveAttachmentStorage;
use App\Support\Attendance\LeavePolicySettings;
use App\Support\Attendance\LeaveRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LeaveRequestController extends Controller
{
    public function index(
        Request $request,
        LeaveAttachmentStorage $attachments,
        LeavePolicySettings $leavePolicySettings,
    ): Response {
        Gate::authorize('manage-payroll');

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'type' => trim((string) $request->query('type', '')),
        ];
        $leaveRequests = LeaveRequest::query()
            ->where('status', 'approved')
            ->with([
                'karyawan:id,nip,nama,company_id,department_id,jabatan_id',
                'karyawan.company:id,name',
                'karyawan.department:id,name',
                'karyawan.jabatan:id,name',
                'createdBy:id,name',
            ])
            ->when($filters['search'] !== '', function ($query) use ($filters): void {
                $query->whereHas('karyawan', function ($query) use ($filters): void {
                    $query->where('nama', 'like', "%{$filters['search']}%")
                        ->orWhere('nip', 'like', "%{$filters['search']}%");
                });
            })
            ->when($filters['type'] !== '', fn ($query) => $query->where('type', $filters['type']))
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (LeaveRequest $leaveRequest): array => [
                'id' => $leaveRequest->id,
                'status' => $leaveRequest->status,
                'status_label' => LeaveRequest::STATUSES[$leaveRequest->status] ?? $leaveRequest->status,
                'employee' => [
                    'id' => $leaveRequest->karyawan_id,
                    'nip' => $leaveRequest->karyawan?->nip,
                    'name' => $leaveRequest->karyawan?->nama,
                    'company' => $leaveRequest->karyawan?->company?->name,
                    'department' => $leaveRequest->karyawan?->department?->name,
                    'position' => $leaveRequest->karyawan?->jabatan?->name,
                ],
                'type' => $leaveRequest->type,
                'type_label' => LeaveRequest::TYPES[$leaveRequest->type] ?? $leaveRequest->type,
                'starts_on' => $leaveRequest->starts_on->toDateString(),
                'ends_on' => $leaveRequest->ends_on->toDateString(),
                'total_days' => $leaveRequest->total_days,
                'use_annual_leave' => $leaveRequest->use_annual_leave,
                'annual_leave_days' => (float) $leaveRequest->annual_leave_days,
                'unpaid_absence_days' => (float) $leaveRequest->unpaid_absence_days,
                'payroll_status' => $leaveRequest->payroll_status,
                'balance_year' => $leaveRequest->balance_year,
                'reason' => $leaveRequest->reason,
                'notes' => $leaveRequest->notes,
                'attachment_name' => $leaveRequest->attachment_name,
                'attachment_url' => $attachments->url($leaveRequest->attachment_path),
                'created_by' => $leaveRequest->createdBy?->name,
                'created_at' => $leaveRequest->created_at?->toIso8601String(),
            ]);

        return Inertia::render('LeaveRequestIndex', [
            'leaveRequests' => $leaveRequests,
            'filters' => $filters,
            'types' => collect(LeaveRequest::TYPES)
                ->map(fn (string $label, string $value): array => compact('value', 'label'))
                ->values()
                ->all(),
            'canManage' => $request->user()->can('manage-leave-requests'),
            'leavePolicy' => $leavePolicySettings->values(),
            'leaveBalanceYears' => AnnualLeavePolicy::query()
                ->orderByDesc('year')
                ->pluck('year')
                ->values()
                ->all(),
            'canAdjustLeaveBalance' => (int) $request->user()->role >= 5,
        ]);
    }

    public function store(
        SaveLeaveRequestRequest $request,
        LeaveRequestService $service,
    ): RedirectResponse {
        $leaveRequest = $service->create(
            $request->validated(),
            $request->file('attachment'),
            $request->user(),
        );

        return redirect()
            ->route('admin.leave-requests.index')
            ->with('toast', [
                'type' => 'success',
                'title' => 'Pengajuan disimpan',
                'message' => "{$leaveRequest->total_days} hari kerja dicatat untuk {$leaveRequest->karyawan->nama}.",
            ]);
    }

    public function preview(
        Request $request,
        LeaveRequestService $service,
    ): JsonResponse {
        Gate::authorize('manage-leave-requests');
        $validated = $request->validate([
            'karyawan_id' => ['required', 'integer', 'exists:karyawans,id'],
            'type' => ['required', Rule::in(array_keys(LeaveRequest::TYPES))],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
            'use_annual_leave' => ['sometimes', 'boolean'],
        ]);

        return response()->json($service->preview(
            $validated,
            $request->user(),
        ));
    }

    public function update(
        SaveLeaveRequestRequest $request,
        LeaveRequest $leaveRequest,
        LeaveRequestService $service,
    ): RedirectResponse {
        $service->update(
            $leaveRequest,
            $request->validated(),
            $request->file('attachment'),
            $request->user(),
        );

        return redirect()
            ->route('admin.leave-requests.index')
            ->with('toast', [
                'type' => 'success',
                'title' => 'Pengajuan diperbarui',
                'message' => 'Pengajuan dan attendance terkait telah disinkronkan.',
            ]);
    }

    public function destroy(
        LeaveRequest $leaveRequest,
        LeaveRequestService $service,
    ): RedirectResponse {
        Gate::authorize('manage-leave-requests');
        $service->delete($leaveRequest);

        return redirect()
            ->route('admin.leave-requests.index')
            ->with('toast', [
                'type' => 'success',
                'title' => 'Pengajuan dihapus',
                'message' => 'Pengajuan dan attendance terkait telah dihapus.',
            ]);
    }

    public function pending(
        LeaveAttachmentStorage $attachments,
        LeavePolicySettings $leavePolicySettings,
    ): Response {
        Gate::authorize('manage-leave-requests');
        abort_unless(
            $leavePolicySettings->employeeRequestsEnabled(),
            404,
            'Fitur pengajuan cuti mandiri tidak aktif.',
        );

        $requests = LeaveRequest::query()
            ->with([
                'karyawan:id,nip,nama,company_id,department_id,jabatan_id,leave_supervisor_nip,leave_manager_nip',
                'karyawan.company:id,name',
                'karyawan.department:id,name',
                'karyawan.jabatan:id,name',
                'approvals',
            ])
            ->where('status', 'pending_hr')
            ->orderBy('created_at')
            ->paginate(20)
            ->through(fn (LeaveRequest $leaveRequest): array => [
                'id' => $leaveRequest->id,
                'request_code' => $leaveRequest->external_request_id,
                'employee' => [
                    'nip' => $leaveRequest->karyawan?->nip,
                    'name' => $leaveRequest->karyawan?->nama,
                    'company' => $leaveRequest->karyawan?->company?->name,
                    'department' => $leaveRequest->karyawan?->department?->name,
                    'position' => $leaveRequest->karyawan?->jabatan?->name,
                ],
                'type' => $leaveRequest->type,
                'type_label' => LeaveRequest::TYPES[$leaveRequest->type] ?? $leaveRequest->type,
                'starts_on' => $leaveRequest->starts_on->toDateString(),
                'ends_on' => $leaveRequest->ends_on->toDateString(),
                'total_days' => $leaveRequest->total_days,
                'reason' => $leaveRequest->reason,
                'notes' => $leaveRequest->notes,
                'use_annual_leave' => $leaveRequest->use_annual_leave,
                'attachment_name' => $leaveRequest->attachment_name,
                'attachment_url' => $attachments->url($leaveRequest->attachment_path),
                'created_at' => $leaveRequest->created_at?->toIso8601String(),
                'approvals' => $leaveRequest->approvals->map(fn ($approval): array => [
                    'actor_type' => $approval->actor_type,
                    'actor_nip' => $approval->actor_nip,
                    'action' => $approval->action,
                    'created_at' => $approval->created_at?->toIso8601String(),
                ])->values()->all(),
            ]);

        return Inertia::render('LeaveApprovalIndex', [
            'requests' => $requests,
        ]);
    }

    public function confirm(
        Request $request,
        LeaveRequest $leaveRequest,
        LeaveRequestService $service,
        LeavePolicySettings $leavePolicySettings,
    ): RedirectResponse {
        Gate::authorize('manage-leave-requests');
        abort_unless(
            $leavePolicySettings->employeeRequestsEnabled(),
            404,
            'Fitur pengajuan cuti mandiri tidak aktif.',
        );
        $service->confirmByHr($leaveRequest, $request->user());

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Cuti dikonfirmasi',
            'message' => 'Attendance, saldo cuti, dan draft payroll telah disinkronkan.',
        ]);
    }

    public function rejectPending(
        Request $request,
        LeaveRequest $leaveRequest,
        LeaveRequestService $service,
        LeavePolicySettings $leavePolicySettings,
    ): RedirectResponse {
        Gate::authorize('manage-leave-requests');
        abort_unless(
            $leavePolicySettings->employeeRequestsEnabled(),
            404,
            'Fitur pengajuan cuti mandiri tidak aktif.',
        );
        $data = $request->validate([
            'note' => ['required', 'string', 'max:1000'],
        ]);
        $service->rejectByHr($leaveRequest, $request->user(), $data['note']);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Pengajuan ditolak',
            'message' => 'Karyawan akan melihat alasan penolakan pada PWA.',
        ]);
    }
}
