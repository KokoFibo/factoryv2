<?php

use App\Http\Controllers\Admin\AiSearchController;
use App\Http\Controllers\Admin\AnnualLeavePolicyController;
use App\Http\Controllers\Admin\ApplicantController;
use App\Http\Controllers\Admin\AttendanceBulkCorrectionController;
use App\Http\Controllers\Admin\AttendanceCleanupController;
use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\AttendanceDatabaseImportController;
use App\Http\Controllers\Admin\AttendanceImportController;
use App\Http\Controllers\Admin\AttendanceScheduleGuideController;
use App\Http\Controllers\Admin\BlacklistRecoveryController;
use App\Http\Controllers\Admin\CalendarOverrideController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DashboardDataController;
use App\Http\Controllers\Admin\DeveloperSettingsController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\EmployeeMigrationController;
use App\Http\Controllers\Admin\EmployeeDocumentCompletenessController;
use App\Http\Controllers\Admin\EmployeeDocumentCopyController;
use App\Http\Controllers\Admin\EmployeeNotificationController;
use App\Http\Controllers\Admin\GuideController;
use App\Http\Controllers\Admin\LeaveRequestController;
use App\Http\Controllers\Admin\LegacyPayrollController;
use App\Http\Controllers\Admin\MasterDataController;
use App\Http\Controllers\Admin\NationalHolidayController;
use App\Http\Controllers\Admin\PayrollAdjustmentController;
use App\Http\Controllers\Admin\PayrollAdjustmentImportController;
use App\Http\Controllers\Admin\PayrollAttendanceExemptionController;
use App\Http\Controllers\Admin\PayrollController;
use App\Http\Controllers\Admin\PayrollVariableController;
use App\Http\Controllers\Admin\PeriodicSalaryAdjustmentController;
use App\Http\Controllers\Admin\RegularWorkScheduleController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\SalaryAdjustmentController;
use App\Http\Controllers\Admin\SeniorAdminDashboardController;
use App\Http\Controllers\Admin\ServerHealthController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SpecialWorkScheduleBulkController;
use App\Http\Controllers\Admin\SpecialWorkScheduleController;
use App\Http\Controllers\Admin\SuperAdminDashboardController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome');
});

Route::redirect('/dashboard', '/admin')->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'verified', 'password.changed', 'mutations.unlocked'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::prefix('/dashboard/data')->name('dashboard.data.')->group(function (): void {
        Route::get('/monthly-employees', [DashboardDataController::class, 'monthlyEmployees'])
            ->middleware('can:manage-payroll')
            ->name('monthly-employees');
        Route::middleware('can:view-employee-document-completeness')->group(function (): void {
            Route::get('/employee-document-completeness', [EmployeeDocumentCompletenessController::class, 'status'])
                ->name('employee-document-completeness');
            Route::get('/employee-document-completeness/employees', [EmployeeDocumentCompletenessController::class, 'employees'])
                ->name('employee-document-completeness.employees');
            Route::get('/employee-document-completeness/{karyawan}/documents', [EmployeeDocumentCompletenessController::class, 'documents'])
                ->name('employee-document-completeness.documents');
            Route::post('/employee-document-completeness/scan', [EmployeeDocumentCompletenessController::class, 'scan'])
                ->middleware('can:access-dashboard-risk')
                ->name('employee-document-completeness.scan');
        });
        Route::middleware('can:access-dashboard-risk')->group(function (): void {
            Route::get('/turnover', [DashboardDataController::class, 'turnover'])->name('turnover');
            Route::get('/half-day', [DashboardDataController::class, 'halfDay'])->name('half-day');
            Route::get('/birthday-distribution', [DashboardDataController::class, 'birthdayDistribution'])
                ->name('birthday-distribution');
        });
        Route::get('/absence-risk', [DashboardDataController::class, 'absenceRisk'])
            ->middleware('can:access-absence-risk')
            ->name('absence-risk');
    });
    Route::get('/panduan', GuideController::class)->name('guide.index');

    Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');
    Route::get('/employees/export', [EmployeeController::class, 'export'])
        ->middleware('can:export-employees')
        ->name('employees.export');
    Route::get('/employees/export-khusus', [EmployeeController::class, 'exportKhusus'])
        ->middleware('can:export-employees-khusus')
        ->name('employees.export-khusus');
    Route::get('/employees/create', [EmployeeController::class, 'create'])->name('employees.create');
    Route::get('/employees/salary-adjustments', [SalaryAdjustmentController::class, 'index'])
        ->name('employees.salary-adjustments.index');
    Route::post('/employees/salary-adjustments', [SalaryAdjustmentController::class, 'store'])
        ->name('employees.salary-adjustments.store');
    Route::get('/employees/salary-adjustments/history/export', [SalaryAdjustmentController::class, 'exportEmployeeHistorySummary'])
        ->name('employees.salary-adjustments.history.export');
    Route::get('/employees/salary-adjustments/{karyawan}/history', [SalaryAdjustmentController::class, 'employeeHistory'])
        ->whereUuid('karyawan')
        ->name('employees.salary-adjustments.history');
    Route::prefix('employees/salary-adjustments/periodic')
        ->name('employees.salary-adjustments.periodic.')
        ->group(function (): void {
            Route::post('/increment', [PeriodicSalaryAdjustmentController::class, 'increment'])
                ->name('increment');
            Route::post('/minimum', [PeriodicSalaryAdjustmentController::class, 'minimum'])
                ->name('minimum');
            Route::post('/undo', [PeriodicSalaryAdjustmentController::class, 'undo'])
                ->name('undo');
            Route::get('/export', [PeriodicSalaryAdjustmentController::class, 'export'])
                ->name('export');
            Route::put('/{karyawan}', [PeriodicSalaryAdjustmentController::class, 'update'])
                ->name('update');
        });
    Route::post('/employees/ai-search', [AiSearchController::class, 'searchEmployee'])
        ->name('employees.ai-search.search');
    Route::get('/employees/ai-search/export', [AiSearchController::class, 'exportEmployee'])
        ->name('employees.ai-search.export');
    Route::post('/employees', [EmployeeController::class, 'store'])->name('employees.store');
    Route::get('/employees/options', [EmployeeController::class, 'searchOptions'])->name('employees.options');
    Route::get('/employees/notifications/recipients', [EmployeeNotificationController::class, 'recipients'])
        ->middleware('can:send-employee-notifications')
        ->name('employees.notifications.recipients');
    Route::post('/employees/notifications', [EmployeeNotificationController::class, 'store'])
        ->middleware('can:send-employee-notifications')
        ->name('employees.notifications.store');
    Route::get('/employees/{karyawan}', [EmployeeController::class, 'show'])
        ->whereUuid('karyawan')
        ->name('employees.show');
    Route::get('/employees/{karyawan}/edit', [EmployeeController::class, 'edit'])->name('employees.edit');
    Route::get('/employees/{karyawan}/id-card', [EmployeeController::class, 'printIdCard'])
        ->name('employees.id-card.print');
    Route::put('/employees/{karyawan}', [EmployeeController::class, 'update'])->name('employees.update');
    Route::post('/employees/{karyawan}/reinstate', [EmployeeController::class, 'reinstate'])
        ->name('employees.reinstate');
    Route::post('/employees/{karyawan}/resign', [EmployeeController::class, 'resign'])
        ->name('employees.resign');
    Route::post('/employees/{karyawan}/blacklist', [EmployeeController::class, 'blacklist'])
        ->name('employees.blacklist');
    Route::post('/employees/employment-status/bulk', [EmployeeController::class, 'bulkEmploymentStatus'])
        ->name('employees.employment-status.bulk');
    Route::post('/employees/{karyawan}/files', [EmployeeController::class, 'storeFile'])->name('employees.files.store');
    Route::delete('/employees/{karyawan}/files', [EmployeeController::class, 'destroyFile'])->name('employees.files.destroy');
    Route::delete('/employees/{karyawan}', [EmployeeController::class, 'destroy'])->name('employees.destroy');
    Route::middleware('can:use-employee-migration')->group(function (): void {
        Route::get('/employee-migrations', [EmployeeMigrationController::class, 'index'])
            ->name('employee-migrations.index');
        Route::post('/employees/{karyawan}/migration/preflight', [EmployeeMigrationController::class, 'preflight'])
            ->whereUuid('karyawan')
            ->name('employees.migration.preflight');
        Route::post('/employees/{karyawan}/migration', [EmployeeMigrationController::class, 'store'])
            ->whereUuid('karyawan')
            ->name('employees.migration.store');
        Route::get('/employee-migrations/{operation}/status', [EmployeeMigrationController::class, 'status'])
            ->whereUuid('operation')
            ->name('employee-migrations.status');
        Route::post('/employee-migrations/{operation}/rollback', [EmployeeMigrationController::class, 'rollback'])
            ->whereUuid('operation')
            ->name('employee-migrations.rollback');
    });

    Route::prefix('payroll-adjustments')->name('payroll-adjustments.')->group(function (): void {
        Route::get('/', [PayrollAdjustmentController::class, 'index'])->name('index');
        Route::post('/', [PayrollAdjustmentController::class, 'store'])->name('store');
        Route::put('/{payrollAdjustment}', [PayrollAdjustmentController::class, 'update'])->name('update');
        Route::patch('/{payrollAdjustment}/toggle', [PayrollAdjustmentController::class, 'toggle'])->name('toggle');
        Route::delete('/{payrollAdjustment}', [PayrollAdjustmentController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('payroll-variables')->name('payroll-variables.')->group(function (): void {
        Route::post('/', [PayrollVariableController::class, 'store'])->name('store');
        Route::put('/{payrollVariable}', [PayrollVariableController::class, 'update'])->name('update');
        Route::delete('/{payrollVariable}', [PayrollVariableController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('applicants')->name('applicants.')->group(function (): void {
        Route::get('/', [ApplicantController::class, 'index'])->name('index');
        Route::get('/{applicant}', [ApplicantController::class, 'show'])
            ->whereNumber('applicant')
            ->name('show');
        Route::patch('/{applicant}/status', [ApplicantController::class, 'updateStatus'])
            ->whereNumber('applicant')
            ->name('status.update');
        Route::delete('/{applicant}', [ApplicantController::class, 'destroy'])
            ->whereNumber('applicant')
            ->name('destroy');
    });

    Route::prefix('attendance')->name('attendance.')->group(function () {
        Route::get('/', [AttendanceController::class, 'index'])->name('index');
        Route::post('/ai-search', [AiSearchController::class, 'searchAttendance'])
            ->name('ai-search.search');
        Route::get('/ai-search/export', [AiSearchController::class, 'exportAttendance'])
            ->name('ai-search.export');
        Route::post('/anomalies', [AttendanceController::class, 'scanAnomalies'])->name('anomalies');
        Route::get('/{attendance}/detail', [AttendanceController::class, 'detail'])
            ->name('detail');
        Route::get('/schedule-guide', [AttendanceScheduleGuideController::class, 'download'])
            ->name('schedule-guide.download');
        Route::post('/import', [AttendanceImportController::class, 'store'])->name('import');
        Route::get('/import/database', [AttendanceDatabaseImportController::class, 'preview'])
            ->name('database-import.preview');
        Route::post('/import/database', [AttendanceDatabaseImportController::class, 'store'])
            ->name('database-import.store');
        Route::post('/import/database/day', [AttendanceDatabaseImportController::class, 'storeDay'])
            ->name('database-import.store-day');
        Route::post('/', [AttendanceController::class, 'store'])->name('store');
        Route::delete('/day', [AttendanceController::class, 'destroyDay'])->name('destroy-day');
        Route::put('/inline', [AttendanceController::class, 'updateInline'])->name('update-inline');
        Route::put('/{attendance}/manual-hours', [AttendanceController::class, 'updateManualHours'])->name('manual-hours.update');
        Route::put('/{attendance}/review', [AttendanceController::class, 'resolveReview'])->name('resolve-review');
        Route::delete('/{attendance}/review', [AttendanceController::class, 'destroyReview'])->name('destroy-review');
        Route::put('/{attendance}', [AttendanceController::class, 'update'])->name('update');
        Route::delete('/{attendance}', [AttendanceController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('holidays')->name('holidays.')->group(function (): void {
        Route::get('/', [NationalHolidayController::class, 'index'])->name('index');
        Route::post('/', [NationalHolidayController::class, 'store'])->name('store');
        Route::put('/{nationalHoliday}', [NationalHolidayController::class, 'update'])->name('update');
        Route::delete('/{nationalHoliday}', [NationalHolidayController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('leave-requests')->name('leave-requests.')->group(function (): void {
        Route::get('/', [LeaveRequestController::class, 'index'])->name('index');
        Route::post('/adjust-balance', [AnnualLeavePolicyController::class, 'adjustBalance'])
            ->name('leave-balance-adjustments.store');
        Route::get('/approvals', [LeaveRequestController::class, 'pending'])->name('pending');
        Route::post('/{leaveRequest}/confirm', [LeaveRequestController::class, 'confirm'])->name('confirm');
        Route::post('/{leaveRequest}/reject-pending', [LeaveRequestController::class, 'rejectPending'])->name('reject-pending');
        Route::get('/balance-preview', [LeaveRequestController::class, 'preview'])->name('balance-preview');
        Route::post('/', [LeaveRequestController::class, 'store'])->name('store');
        Route::put('/{leaveRequest}', [LeaveRequestController::class, 'update'])->name('update');
        Route::delete('/{leaveRequest}', [LeaveRequestController::class, 'destroy'])->name('destroy');
    });

    Route::middleware('can:access-payroll')->prefix('payroll')->name('payroll.')->group(function () {
        Route::get('/', [PayrollController::class, 'index'])->name('index');
        Route::post('/', [PayrollController::class, 'store'])->name('store');
        Route::get('/{payrollPeriod}', [PayrollController::class, 'show'])->name('show');
        Route::post('/{payrollPeriod}/regenerate', [PayrollController::class, 'regenerate'])->name('regenerate');
        Route::post('/{payrollPeriod}/process', [PayrollController::class, 'process'])->name('process');
        Route::post('/{payrollPeriod}/pay', [PayrollController::class, 'markPaid'])->name('pay');
        Route::delete('/{payrollPeriod}', [PayrollController::class, 'destroy'])->name('destroy');
    });

    Route::middleware('can:access-payroll-history')
        ->prefix('payroll-history')
        ->name('payroll-history.')
        ->group(function (): void {
            Route::get('/', [LegacyPayrollController::class, 'index'])->name('index');
            Route::post('/import', [LegacyPayrollController::class, 'store'])->name('import');
            Route::get('/export/pph21', [LegacyPayrollController::class, 'exportPph21'])
                ->name('export-pph21');
            Route::get('/{legacyPayrollBatch}', [LegacyPayrollController::class, 'show'])
                ->whereNumber('legacyPayrollBatch')
                ->name('show');
            Route::get('/{legacyPayrollBatch}/export', [LegacyPayrollController::class, 'exportBatch'])
                ->whereNumber('legacyPayrollBatch')
                ->name('export');
        });

    Route::get('/reports', ReportController::class)
        ->middleware('can:access-payroll-reports')
        ->name('reports.index');
    Route::get('/settings', [SettingController::class, 'index'])->name('settings.index');
    Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');

    Route::middleware('can:manage-users')->prefix('users')->name('users.')->group(function () {
        Route::get('/', [UserController::class, 'index'])->name('index');
        Route::post('/', [UserController::class, 'store'])->name('store');
        Route::put('/{user}', [UserController::class, 'update'])->name('update');
        Route::delete('/{user}', [UserController::class, 'destroy'])->name('destroy');
    });

    Route::get('/super-admin-dashboard', [SuperAdminDashboardController::class, 'index'])
        ->middleware('can:access-super-admin-dashboard')
        ->name('super-admin-dashboard.index');
    Route::get('/super-admin-dashboard/export/department', [SuperAdminDashboardController::class, 'exportDepartment'])
        ->middleware('can:access-super-admin-dashboard')
        ->name('super-admin-dashboard.export-department');
    Route::get('/super-admin-dashboard/export/directorate', [SuperAdminDashboardController::class, 'exportDirectorate'])
        ->middleware('can:access-super-admin-dashboard')
        ->name('super-admin-dashboard.export-directorate');
    Route::put('/super-admin-dashboard/mutation-lock', [SuperAdminDashboardController::class, 'updateMutationLock'])
        ->middleware('can:access-super-admin-dashboard')
        ->name('super-admin-dashboard.mutation-lock.update');
    Route::put('/super-admin-dashboard/attendance-manual-hours', [SuperAdminDashboardController::class, 'updateAttendanceManualHours'])
        ->middleware('can:access-super-admin-dashboard')
        ->name('super-admin-dashboard.attendance-manual-hours.update');
    Route::get('/senior-admin-dashboard', [SeniorAdminDashboardController::class, 'index'])
        ->middleware('can:access-senior-admin-dashboard')
        ->name('senior-admin-dashboard.index');

    Route::middleware('can:access-developer-settings')->group(function () {
        Route::get('/developer-settings', [DeveloperSettingsController::class, 'index'])
            ->name('developer-settings.index');
        Route::get('/developer-settings/server-health/stream', ServerHealthController::class)
            ->name('developer-settings.server-health.stream');
        Route::post('/developer-settings/migrate', [DeveloperSettingsController::class, 'copy'])
            ->name('developer-settings.copy');
        Route::post('/developer-settings/copy-master-data', [DeveloperSettingsController::class, 'copyMasterData'])
            ->name('developer-settings.copy-master-data');
        Route::get('/developer-settings/payroll-adjustments/preview', [PayrollAdjustmentImportController::class, 'preview'])
            ->name('developer-settings.payroll-adjustments.preview');
        Route::post('/developer-settings/payroll-adjustments/import', [PayrollAdjustmentImportController::class, 'store'])
            ->name('developer-settings.payroll-adjustments.import');
        Route::post('/developer-settings/legacy-salary-history/preview', [DeveloperSettingsController::class, 'previewLegacySalaryHistory'])
            ->name('developer-settings.legacy-salary-history.preview');
        Route::post('/developer-settings/legacy-salary-history/import', [DeveloperSettingsController::class, 'importLegacySalaryHistory'])
            ->name('developer-settings.legacy-salary-history.import');
        Route::delete('/developer-settings/attendance-cleanup', [AttendanceCleanupController::class, 'destroy'])
            ->name('developer-settings.attendance-cleanup.destroy');
        Route::get('/developer-settings/attendance-bulk', [AttendanceBulkCorrectionController::class, 'preview'])
            ->name('developer-settings.attendance-bulk.preview');
        Route::put('/developer-settings/attendance-bulk', [AttendanceBulkCorrectionController::class, 'update'])
            ->name('developer-settings.attendance-bulk.update');
        Route::get('/developer-settings/calendar-overrides/work-schedule-preview', [CalendarOverrideController::class, 'workSchedulePreview'])
            ->name('developer-settings.calendar-overrides.work-schedule-preview');
        Route::post('/developer-settings/calendar-overrides/sync-to-tenants', [CalendarOverrideController::class, 'syncToTenants'])
            ->name('developer-settings.calendar-overrides.sync-to-tenants');
        Route::post('/developer-settings/calendar-overrides', [CalendarOverrideController::class, 'store'])
            ->name('developer-settings.calendar-overrides.store');
        Route::put('/developer-settings/calendar-overrides/{calendarOverride}', [CalendarOverrideController::class, 'update'])
            ->name('developer-settings.calendar-overrides.update');
        Route::delete('/developer-settings/calendar-overrides/{calendarOverride}', [CalendarOverrideController::class, 'destroy'])
            ->name('developer-settings.calendar-overrides.destroy');
        Route::post('/developer-settings/special-work-schedules', [SpecialWorkScheduleController::class, 'store'])
            ->name('developer-settings.special-work-schedules.store');
        Route::post('/developer-settings/special-work-schedules/import', [AttendanceScheduleGuideController::class, 'import'])
            ->name('developer-settings.special-work-schedules.import');
        Route::get('/developer-settings/special-work-schedules/template', [AttendanceScheduleGuideController::class, 'downloadRamadanTemplate'])
            ->name('developer-settings.special-work-schedules.template');
        Route::post('/developer-settings/special-work-schedules/bulk', SpecialWorkScheduleBulkController::class)
            ->name('developer-settings.special-work-schedules.bulk');
        Route::put('/developer-settings/special-work-schedules/{specialWorkSchedule}', [SpecialWorkScheduleController::class, 'update'])
            ->name('developer-settings.special-work-schedules.update');
        Route::delete('/developer-settings/special-work-schedules/{specialWorkSchedule}', [SpecialWorkScheduleController::class, 'destroy'])
            ->name('developer-settings.special-work-schedules.destroy');
        Route::post('/developer-settings/regular-work-schedules', [RegularWorkScheduleController::class, 'store'])
            ->name('developer-settings.regular-work-schedules.store');
        Route::post('/developer-settings/regular-work-schedules/import', [AttendanceScheduleGuideController::class, 'importRegular'])
            ->name('developer-settings.regular-work-schedules.import');
        Route::put('/developer-settings/regular-work-schedules/{regularWorkSchedule}', [RegularWorkScheduleController::class, 'update'])
            ->name('developer-settings.regular-work-schedules.update');
        Route::delete('/developer-settings/regular-work-schedules/{regularWorkSchedule}', [RegularWorkScheduleController::class, 'destroy'])
            ->name('developer-settings.regular-work-schedules.destroy');
        Route::put('/developer-settings/admin-salary-limit', [DeveloperSettingsController::class, 'updateAdminSalaryLimit'])
            ->name('developer-settings.admin-salary-limit.update');
        Route::put('/developer-settings/attendance-tolerance', [DeveloperSettingsController::class, 'updateAttendanceTolerance'])
            ->name('developer-settings.attendance-tolerance.update');
        Route::put('/developer-settings/attendance-required-punch-count', [DeveloperSettingsController::class, 'updateAttendanceRequiredPunchCount'])
            ->name('developer-settings.attendance-required-punch-count.update');
        Route::put('/developer-settings/application-settings', [DeveloperSettingsController::class, 'updateApplicationSettings'])
            ->name('developer-settings.application-settings.update');
        Route::put('/developer-settings/employee-id-card', [DeveloperSettingsController::class, 'updateEmployeeIdCardSettings'])
            ->name('developer-settings.employee-id-card.update');
        Route::put('/developer-settings/leave-policy', [DeveloperSettingsController::class, 'updateLeavePolicy'])
            ->name('developer-settings.leave-policy.update');
        Route::put('/developer-settings/bulk-leave-assignment', [DeveloperSettingsController::class, 'updateBulkLeaveAssignment'])
            ->name('developer-settings.bulk-leave-assignment.update');
        Route::post('/developer-settings/blacklist-recovery/{karyawan}', [BlacklistRecoveryController::class, 'store'])
            ->name('developer-settings.blacklist-recovery.store');
        Route::get('/developer-settings/employee-document-copy/status', [EmployeeDocumentCopyController::class, 'status'])
            ->name('developer-settings.employee-document-copy.status');
        Route::post('/developer-settings/employee-document-copy', [EmployeeDocumentCopyController::class, 'store'])
            ->name('developer-settings.employee-document-copy.store');
        Route::post('/developer-settings/leave-approvers/reassign', [DeveloperSettingsController::class, 'reassignLeaveApprover'])
            ->name('developer-settings.leave-approvers.reassign');
        Route::get('/developer-settings/leave-approvers/options', [DeveloperSettingsController::class, 'leaveApproverOptions'])
            ->name('developer-settings.leave-approvers.options');
        Route::post('/developer-settings/annual-leave-policies', [AnnualLeavePolicyController::class, 'store'])
            ->name('developer-settings.annual-leave-policies.store');
        Route::put('/developer-settings/annual-leave-policies/{annualLeavePolicy}', [AnnualLeavePolicyController::class, 'update'])
            ->name('developer-settings.annual-leave-policies.update');
        Route::delete('/developer-settings/annual-leave-policies/{annualLeavePolicy}', [AnnualLeavePolicyController::class, 'destroy'])
            ->name('developer-settings.annual-leave-policies.destroy');
        Route::post('/developer-settings/attendance-exemptions', [PayrollAttendanceExemptionController::class, 'store'])
            ->name('developer-settings.attendance-exemptions.store');
        Route::put('/developer-settings/attendance-exemptions/{payrollAttendanceExemption}', [PayrollAttendanceExemptionController::class, 'update'])
            ->name('developer-settings.attendance-exemptions.update');
        Route::delete('/developer-settings/attendance-exemptions/{payrollAttendanceExemption}', [PayrollAttendanceExemptionController::class, 'destroy'])
            ->name('developer-settings.attendance-exemptions.destroy');
        Route::post('/developer-settings/master/{resource}', [MasterDataController::class, 'store'])
            ->name('developer-settings.master.store');
        Route::put('/developer-settings/master/{resource}/{record}', [MasterDataController::class, 'update'])
            ->name('developer-settings.master.update');
        Route::delete('/developer-settings/master/{resource}/{record}', [MasterDataController::class, 'destroy'])
            ->name('developer-settings.master.destroy');
    });
});

require __DIR__.'/auth.php';
