<?php

namespace App\Http\Controllers\Admin;

use App\Enums\KaryawanStatus;
use App\Http\Controllers\Controller;
use App\Models\Karyawan;
use App\Support\Attendance\AttendanceManualHoursSettings;
use App\Support\DashboardOverviewService;
use App\Support\Payroll\AuditLogCenter;
use App\Support\Payroll\MutationLock;
use App\Support\Payroll\SalaryAdjustTemplateExporter;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SuperAdminDashboardController extends Controller
{
    public function index(
        Request $request,
        AuditLogCenter $auditCenter,
        MutationLock $lock,
        AttendanceManualHoursSettings $manualHoursSettings,
        DashboardOverviewService $overviewService,
    ): Response {
        Gate::authorize('access-super-admin-dashboard');

        $query = $this->activeEmployeeQuery();
        $audit = $auditCenter->build($request);
        $overview = $overviewService->overview($request);

        return Inertia::render('SuperAdmin/Dashboard', [
            ...$overview,
            'readiness' => [
                'eligibleEmployees' => (clone $query)->count(),
                'missingDirectorate' => (clone $query)->whereNull('directorate_id')->count(),
                'missingDepartment' => (clone $query)->whereNull('department_id')->count(),
                'missingSalary' => (clone $query)
                    ->where(fn (Builder $query) => $query->whereNull('gaji_pokok')->orWhere('gaji_pokok', 0))
                    ->count(),
            ],
            'roleName' => $request->user()?->assignedRole?->name ?? 'Privileged User',
            'auditLogs' => $audit['logs'],
            'auditFilters' => $audit['filters'],
            'auditEventOptions' => $audit['eventOptions'],
            'auditCategoryOptions' => $audit['categoryOptions'],
            'mutationLocked' => $lock->locked(),
            'attendanceManualHoursEnabled' => $manualHoursSettings->enabled(),
        ]);
    }

    public function updateMutationLock(Request $request, MutationLock $lock): RedirectResponse
    {
        Gate::authorize('access-super-admin-dashboard');
        $validated = $request->validate(['locked' => ['required', 'boolean']]);
        $lock->update((bool) $validated['locked']);

        return back()->with('toast', [
            'type' => 'success',
            'title' => $validated['locked'] ? 'Perubahan role lain dikunci' : 'Perubahan role lain dibuka',
            'message' => $validated['locked']
                ? 'Status penguncian perubahan berhasil diperbarui.'
                : 'Status pembukaan perubahan berhasil diperbarui.',
        ]);
    }

    public function updateAttendanceManualHours(
        Request $request,
        AttendanceManualHoursSettings $manualHoursSettings,
    ): RedirectResponse {
        Gate::authorize('access-super-admin-dashboard');

        $validated = $request->validate([
            'attendance_manual_hours_enabled' => ['required', 'boolean'],
        ]);
        $enabled = (bool) $validated['attendance_manual_hours_enabled'];
        $manualHoursSettings->updateEnabled($enabled);

        return back()->with('toast', [
            'type' => 'success',
            'title' => $enabled ? 'Input jam manual diaktifkan' : 'Input jam manual disembunyikan',
            'message' => $enabled
                ? 'Tombol isi jam manual sekarang tampil pada halaman attendance.'
                : 'Tombol isi jam manual sekarang disembunyikan dari halaman attendance.',
        ]);
    }

    public function exportDepartment(SalaryAdjustTemplateExporter $exporter): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('access-super-admin-dashboard');

        return $this->downloadExportedArchive(
            fn (): array => $exporter->exportDepartmentTemplates(),
        );
    }

    public function exportDirectorate(SalaryAdjustTemplateExporter $exporter): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('access-super-admin-dashboard');

        return $this->downloadExportedArchive(
            fn (): array => $exporter->exportDirectorateTemplates(),
        );
    }

    private function activeEmployeeQuery(): Builder
    {
        return Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'));
    }

    /**
     * @param  callable(): array{path: string, filename: string}  $export
     */
    private function downloadExportedArchive(callable $export): BinaryFileResponse|RedirectResponse
    {
        try {
            $result = $export();
        } catch (DomainException $exception) {
            return back()->with('toast', [
                'type' => 'error',
                'title' => 'Export gagal',
                'message' => $exception->getMessage(),
            ]);
        }

        return response()
            ->download($result['path'], $result['filename'], [
                'Content-Type' => 'application/zip',
            ])
            ->deleteFileAfterSend(true);
    }
}
