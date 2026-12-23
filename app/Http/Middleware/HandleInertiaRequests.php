<?php

namespace App\Http\Middleware;

use App\Models\LeaveRequest;
use App\Models\Setting;
use App\Support\Attendance\LeavePolicySettings;
use App\Support\Payroll\MutationLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user()?->only([
                    'id',
                    'name',
                    'email',
                    'role',
                    'email_verified_at',
                    'must_change_password',
                ]),
                'roleName' => $request->user()?->assignedRole?->name,
                'can' => [
                    'superAdmin' => $request->user()?->can('access-super-admin-dashboard') ?? false,
                    'seniorAdmin' => $request->user()?->can('access-senior-admin-dashboard') ?? false,
                    'mutationLocked' => $request->user() ? app(MutationLock::class)->locked() : false,
                    'managePayroll' => $request->user()?->can('manage-payroll') ?? false,
                    'accessPayroll' => $request->user()?->can('access-payroll') ?? false,
                    'accessPayrollHistory' => $request->user()?->can('access-payroll-history') ?? false,
                    'payrollReports' => $request->user()?->can('access-payroll-reports') ?? false,
                    'manageUsers' => $request->user()?->can('manage-users') ?? false,
                    'exportEmployees' => $request->user()?->can('export-employees') ?? false,
                    'exportEmployeesKhusus' => $request->user()?->can('export-employees-khusus') ?? false,
                    'developer' => $request->user()?->can('access-developer-settings') ?? false,
                    'deleteApplicants' => $request->user()?->can('delete-applicants') ?? false,
                    'pendingLeaveApproval' => $request->user()?->can('manage-leave-requests') ?? false,
                    'scanEmployeeDocumentCompleteness' => $request->user()?->can('access-dashboard-risk') ?? false,
                    'dashboardRisk' => $request->user()?->can('access-dashboard-risk') ?? false,
                    'absenceRisk' => $request->user()?->can('access-absence-risk') ?? false,
                ],
            ],
            'notifications' => [
                'leave_request_enabled' => fn (): bool => app(LeavePolicySettings::class)->employeeRequestsEnabled(),
                'leave_pending_hr' => fn (): int => app(LeavePolicySettings::class)->employeeRequestsEnabled()
                    && $request->user()?->can('manage-leave-requests')
                    ? LeaveRequest::query()->where('status', 'pending_hr')->count()
                    : 0,
            ],
            'flash' => [
                'toast' => fn () => $request->session()->get('toast'),
                'employment_feedback' => fn () => $request->session()->get('employment_feedback'),
            ],
            'app' => [
                'name' => config('app.name', 'Payroll'),
                'companyName' => Cache::remember(
                    'app.company_name',
                    now()->addMinutes(10),
                    fn (): string => Setting::query()->where('key', 'company_name')->value('value')
                        ?? config('payroll.tenant_name', 'Payroll Workspace'),
                ),
            ],
        ];
    }
}
