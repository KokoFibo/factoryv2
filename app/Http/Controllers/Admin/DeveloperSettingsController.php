<?php

namespace App\Http\Controllers\Admin;

use App\Enums\KaryawanStatus;
use App\Http\Controllers\Controller;
use App\Models\AnnualLeavePolicy;
use App\Models\AttendanceRecord;
use App\Models\CalendarOverride;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\LeaveRequest;
use App\Models\PayrollAttendanceExemption;
use App\Models\RegularWorkSchedule;
use App\Models\Setting;
use App\Models\SpecialWorkSchedule;
use App\Support\AdminSalaryVisibility;
use App\Support\Attendance\AttendanceBulkCorrectionService;
use App\Support\Attendance\AttendanceCleanupService;
use App\Support\Attendance\AttendancePolicySettings;
use App\Support\Attendance\LeavePolicySettings;
use App\Support\CalendarSync\CalendarTenantConnectionRegistry;
use App\Support\MasterDataResources;
use App\Support\Payroll\BlacklistRecoveryService;
use App\Support\Payroll\EmployeeIdCardSettings;
use App\Support\Payroll\KaryawanEmploymentService;
use App\Support\Payroll\KaryawanMigrationService;
use App\Support\Payroll\LegacySalaryHistoryImportService;
use App\Support\PayrollAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class DeveloperSettingsController extends Controller
{
    private const RESOURCE_OPTIONS = ['companies', 'directorates', 'departments', 'jabatans', 'etnis', 'job-grades'];

    public function index(
        Request $request,
        KaryawanMigrationService $migrationService,
        AttendanceCleanupService $attendanceCleanupService,
        AdminSalaryVisibility $salaryVisibility,
        AttendancePolicySettings $attendancePolicySettings,
        LeavePolicySettings $leavePolicySettings,
        BlacklistRecoveryService $blacklistRecovery,
        EmployeeIdCardSettings $employeeIdCardSettings,
        CalendarTenantConnectionRegistry $calendarSyncTenants,
    ): Response {
        Gate::authorize('access-developer-settings');

        $resource = (string) $request->query('resource', 'companies');
        $initialSection = (string) $request->query('section', 'master');

        if (in_array($initialSection, [
            'annual-leave-policies',
            'leave-policy',
            'bulk-leave-assignment',
        ], true)) {
            $initialSection = 'leave-settings';
        }

        if (! in_array($resource, self::RESOURCE_OPTIONS, true)) {
            $resource = 'companies';
        }

        if (! in_array($initialSection, [
            'regular-work-schedules',
            'work-schedules',
            'attendance-bulk',
            'attendance-exemptions',
            'leave-settings',
            'legacy-salary-history',
            'payroll-adjustment-import',
            'blacklist-recovery',
            'employee-document-copy',
        ], true)) {
            $initialSection = 'master';
        }

        $config = MasterDataResources::find($resource);
        $modelClass = $config['model'];
        $search = trim((string) $request->query('search', ''));
        $perPage = $request->integer('perPage', 10);
        $perPage = in_array($perPage, [5, 10, 25, 50, 100], true) ? $perPage : 10;

        $query = $modelClass::query()->withCount('karyawans');

        if ($search !== '') {
            $query->where(function ($query) use ($config, $search): void {
                foreach ($config['search'] as $field) {
                    $query->orWhere($field, 'like', "%{$search}%");
                }
            });
        }

        $records = $query
            ->orderBy($config['order_by'])
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn ($record): array => [
                'id' => $record->getKey(),
                'name' => MasterDataResources::displayName($record, $config),
                'values' => collect($config['fields'])
                    ->mapWithKeys(fn (array $field): array => [$field['name'] => $record->getAttribute($field['name'])])
                    ->all(),
                'karyawans_count' => (int) ($record->karyawans_count ?? 0),
            ]);

        $sourceDatabase = trim((string) config('database.source_database', ''));
        $preview = [
            'data' => null,
            'error' => null,
        ];

        if ($sourceDatabase === '') {
            $preview['error'] = 'DB_SOURCE_DATABASE belum diisi di file .env.';
        } else {
            try {
                $preview['data'] = $migrationService->preview();
            } catch (Throwable $exception) {
                report($exception);
                $preview['error'] = 'Database sumber tidak dapat dibaca. Periksa nama database dan akses koneksi database.';
            }
        }

        $companyOptions = Company::query()
            ->whereNotNull('name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Company $company): array => [
                'value' => $company->id,
                'label' => $company->name,
            ])
            ->all();
        $directorateOptions = Directorate::query()
            ->whereNotNull('name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Directorate $directorate): array => [
                'value' => $directorate->id,
                'label' => $directorate->name,
            ])
            ->all();
        $departmentOptions = Department::query()
            ->whereNotNull('name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Department $department): array => [
                'value' => $department->id,
                'label' => $department->name,
            ])
            ->all();
        $jabatanOptions = Jabatan::query()
            ->whereNotNull('name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Jabatan $jabatan): array => [
                'value' => $jabatan->id,
                'label' => $jabatan->name,
            ])
            ->all();
        $specialWorkSchedules = SpecialWorkSchedule::query()
            ->with([
                'company:id,name',
                'directorate:id,name',
                'department:id,name',
                'workSchedules',
                'breaks',
            ])
            ->orderBy('starts_on')
            ->orderBy('id')
            ->get()
            ->map(fn (SpecialWorkSchedule $schedule): array => [
                'id' => $schedule->id,
                'name' => $schedule->name,
                'company_id' => $schedule->company_id,
                'company_name' => $schedule->company?->name,
                'directorate_id' => $schedule->directorate_id,
                'directorate_name' => $schedule->directorate?->name,
                'department_id' => $schedule->department_id,
                'department_name' => $schedule->department?->name,
                'scope_label' => collect([
                    $schedule->company?->name,
                    $schedule->directorate?->name,
                    $schedule->department?->name,
                ])->filter()->implode(' / ') ?: 'Global',
                'starts_on' => $schedule->starts_on->toDateString(),
                'ends_on' => $schedule->ends_on->toDateString(),
                'schedule_profile' => $schedule->schedule_profile,
                'schedule_profile_label' => $schedule->schedule_profile
                    ? (SpecialWorkSchedule::PROFILES[$schedule->schedule_profile] ?? $schedule->schedule_profile)
                    : 'Semua profile',
                'day_type' => $schedule->day_type,
                'day_type_label' => $schedule->day_type
                    ? (SpecialWorkSchedule::DAY_TYPES[$schedule->day_type] ?? $schedule->day_type)
                    : 'Semua hari',
                'shift' => $schedule->shift,
                'shift_label' => $schedule->shift
                    ? (SpecialWorkSchedule::SHIFTS[$schedule->shift] ?? $schedule->shift)
                    : 'Semua shift',
                'check_in' => substr($schedule->check_in, 0, 5),
                'check_out' => substr($schedule->check_out, 0, 5),
                'check_out_day_offset' => $schedule->check_out_day_offset,
                'standard_work_hours' => (float) $schedule->standard_work_hours,
                'expected_punch_count' => $schedule->expected_punch_count,
                'overtime_starts_at' => $schedule->overtime_starts_at
                    ? substr($schedule->overtime_starts_at, 0, 5)
                    : null,
                'overtime_ends_at' => $schedule->overtime_ends_at
                    ? substr($schedule->overtime_ends_at, 0, 5)
                    : null,
                'breaks' => $schedule->breaks->map(fn ($break): array => [
                    'sequence' => $break->sequence,
                    'break_out' => substr((string) $break->break_out, 0, 5),
                    'break_in' => substr((string) $break->break_in, 0, 5),
                    'break_out_day_offset' => $break->break_out_day_offset,
                    'break_in_day_offset' => $break->break_in_day_offset,
                ])->values()->all(),
                'notes' => $schedule->notes,
            ]);
        $regularWorkSchedules = RegularWorkSchedule::query()
            ->with([
                'company:id,name',
                'directorate:id,name',
                'department:id,name',
                'breaks',
            ])
            ->orderByDesc('starts_on')
            ->orderBy('schedule_profile')
            ->orderBy('day_type')
            ->orderBy('shift')
            ->orderBy('id')
            ->get()
            ->map(fn (RegularWorkSchedule $schedule): array => [
                'id' => $schedule->id,
                'name' => $schedule->name,
                'company_id' => $schedule->company_id,
                'directorate_id' => $schedule->directorate_id,
                'department_id' => $schedule->department_id,
                'scope_label' => collect([
                    $schedule->company?->name,
                    $schedule->directorate?->name,
                    $schedule->department?->name,
                ])->filter()->implode(' / ') ?: 'Global',
                'starts_on' => $schedule->starts_on->toDateString(),
                'ends_on' => $schedule->ends_on?->toDateString(),
                'schedule_profile' => $schedule->schedule_profile,
                'schedule_profile_label' => $schedule->schedule_profile
                    ? (RegularWorkSchedule::PROFILES[$schedule->schedule_profile] ?? $schedule->schedule_profile)
                    : 'Semua profile',
                'day_type' => $schedule->day_type,
                'day_type_label' => RegularWorkSchedule::DAY_TYPES[$schedule->day_type] ?? $schedule->day_type,
                'shift' => $schedule->shift,
                'shift_label' => RegularWorkSchedule::SHIFTS[$schedule->shift] ?? $schedule->shift,
                'check_in' => substr((string) $schedule->check_in, 0, 5),
                'check_out' => substr((string) $schedule->check_out, 0, 5),
                'check_out_day_offset' => $schedule->check_out_day_offset,
                'standard_work_hours' => (float) $schedule->standard_work_hours,
                'expected_punch_count' => $schedule->expected_punch_count,
                'overtime_starts_at' => $schedule->overtime_starts_at
                    ? substr($schedule->overtime_starts_at, 0, 5)
                    : null,
                'overtime_ends_at' => $schedule->overtime_ends_at
                    ? substr($schedule->overtime_ends_at, 0, 5)
                    : null,
                'breaks' => $schedule->breaks->map(fn ($break): array => [
                    'sequence' => $break->sequence,
                    'break_out' => substr((string) $break->break_out, 0, 5),
                    'break_in' => substr((string) $break->break_in, 0, 5),
                    'break_out_day_offset' => $break->break_out_day_offset,
                    'break_in_day_offset' => $break->break_in_day_offset,
                ])->values()->all(),
                'notes' => $schedule->notes,
            ]);
        $calendarOverrides = CalendarOverride::query()
            ->with([
                'company:id,name',
                'directorate:id,name',
                'department:id,name',
            ])
            ->orderBy('calendar_date')
            ->orderBy('id')
            ->get()
            ->map(fn (CalendarOverride $override): array => [
                'id' => $override->id,
                'company_id' => $override->company_id,
                'company_name' => $override->company?->name
                    ?? ($override->company_id === null ? 'Semua company' : null),
                'directorate_id' => $override->directorate_id,
                'directorate_name' => $override->directorate?->name,
                'department_id' => $override->department_id,
                'department_name' => $override->department?->name,
                'scope_label' => $override->company_id === null
                    ? 'Semua company'
                    : collect([
                        $override->company?->name,
                        $override->directorate?->name,
                        $override->department?->name,
                    ])->filter()->implode(' / '),
                'calendar_date' => $override->calendar_date->toDateString(),
                'name' => $override->name,
                'is_holiday_pay' => $override->is_holiday_pay,
                'schedule_day_type' => $override->schedule_day_type,
                'schedule_day_type_label' => $override->schedule_day_type
                    ? (CalendarOverride::DAY_TYPES[$override->schedule_day_type] ?? $override->schedule_day_type)
                    : null,
                'has_work_schedule_override' => $override->workSchedules->isNotEmpty(),
                'notes' => $override->notes,
                'sync_uuid' => $override->sync_uuid,
                'sync_revision' => $override->sync_revision,
                'synced_from_tenant' => $override->synced_from_tenant,
                'last_synced_at' => $override->last_synced_at?->toIso8601String(),
            ]);
        $attendanceExemptions = PayrollAttendanceExemption::query()
            ->with('karyawan:id,nip,nama,metode_penggajian,status_karyawan')
            ->orderByDesc('is_active')
            ->orderByDesc('starts_on')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PayrollAttendanceExemption $exemption): array => [
                'id' => $exemption->id,
                'employee' => [
                    'id' => $exemption->karyawan->id,
                    'nip' => $exemption->karyawan->nip,
                    'name' => $exemption->karyawan->nama,
                ],
                'starts_on' => $exemption->starts_on->toDateString(),
                'ends_on' => $exemption->ends_on?->toDateString(),
                'is_active' => $exemption->is_active,
                'reason' => $exemption->reason,
                'notes' => $exemption->notes,
            ])
            ->all();
        $applicationSettings = [
            'company_name' => Setting::query()->where('key', 'company_name')->value('value')
                ?? config('payroll.tenant_name'),
            'jp_salary_cap' => (int) (
                Setting::query()->where('key', 'jp_salary_cap')->value('value')
                ?? config('payroll.settings.payroll.jp_salary_cap.value')
            ),
            'jkk_company_rate' => (float) (
                Setting::query()->where('key', 'jkk_company_rate')->value('value')
                ?? config('payroll.settings.payroll.jkk_company_rate.value')
            ),
            'employee_migration_enabled' => (bool) filter_var(
                Setting::query()
                    ->where('group', 'general')
                    ->where('key', 'employee_migration_enabled')
                    ->value('value')
                    ?? config('employee_migrations.enabled', false),
                FILTER_VALIDATE_BOOLEAN,
            ),
        ];
        $annualLeavePolicies = AnnualLeavePolicy::query()
            ->withCount('balances')
            ->orderByDesc('year')
            ->get()
            ->map(fn (AnnualLeavePolicy $policy): array => [
                'id' => $policy->id,
                'year' => $policy->year,
                'entitlement_days' => (float) $policy->entitlement_days,
                'carry_over_max_days' => (float) $policy->carry_over_max_days,
                'notes' => $policy->notes,
                'balances_count' => $policy->balances_count,
            ])
            ->all();
        $activeEmployees = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'));
        $activeEmployeeCount = (clone $activeEmployees)->count();
        $assignedManagerNips = (clone $activeEmployees)
            ->whereNotNull('leave_manager_nip')
            ->distinct()
            ->pluck('leave_manager_nip');
        $assignedSupervisorNips = (clone $activeEmployees)
            ->whereNotNull('leave_supervisor_nip')
            ->distinct()
            ->pluck('leave_supervisor_nip');
        $bulkLeaveAssignment = [
            'manager_nip' => $assignedManagerNips->count() === 1 ? (int) $assignedManagerNips->first() : null,
            'supervisor_nip' => $assignedSupervisorNips->count() === 1 ? (int) $assignedSupervisorNips->first() : null,
            'manager_count' => $assignedManagerNips->count(),
            'supervisor_count' => $assignedSupervisorNips->count(),
        ];

        return Inertia::render('DeveloperSettings/Index', [
            'resource' => $resource,
            'config' => $config,
            'resources' => collect(MasterDataResources::all())
                ->map(fn (array $item, string $key): array => [
                    'value' => $key,
                    'label' => $item['title'],
                ])
                ->values()
                ->all(),
            'records' => $records,
            'filters' => ['search' => $search, 'perPage' => $perPage],
            'preview' => $preview,
            'sourceDatabase' => $sourceDatabase,
            'migrationResult' => session('migration_result'),
            'masterCopyResult' => session('master_copy_result'),
            'attendanceCleanupMonths' => $attendanceCleanupService->monthOptions(),
            'attendanceCleanupResult' => session('attendance_cleanup_result'),
            'payrollAdjustmentImportResult' => session('payroll_adjustment_import_result'),
            'legacySalaryHistoryResult' => session('legacy_salary_history_result'),
            'calendarOverrides' => $calendarOverrides,
            'attendanceExemptions' => $attendanceExemptions,
            'applicationSettings' => $applicationSettings,
            'employeeIdCardEnabled' => $employeeIdCardSettings->enabled(),
            'leavePolicySettings' => $leavePolicySettings->values(),
            'annualLeavePolicies' => $annualLeavePolicies,
            'activeEmployeeCount' => $activeEmployeeCount,
            'bulkLeaveAssignment' => $bulkLeaveAssignment,
            'leaveApproverAssignments' => $this->leaveApproverAssignments(),
            'blacklistRecoveryEmployees' => $blacklistRecovery->candidates(),
            'specialWorkSchedules' => $specialWorkSchedules,
            'regularWorkSchedules' => $regularWorkSchedules,
            'scheduleGuide' => [
                'filename' => AttendanceScheduleGuideController::TemplateFilename,
                'downloadAvailable' => AttendanceScheduleGuideController::templateAvailable(),
                'ramadanFilename' => AttendanceScheduleGuideController::RamadanTemplateFilename,
                'ramadanDownloadAvailable' => AttendanceScheduleGuideController::ramadanTemplateAvailable(),
            ],
            'attendanceBulkOptions' => [
                'companies' => $companyOptions,
                'directorates' => $directorateOptions,
                'departments' => $departmentOptions,
                'jabatans' => $jabatanOptions,
                'statuses' => collect(AttendanceRecord::STATUSES)
                    ->map(fn (string $label, string $value): array => compact('value', 'label'))
                    ->values()
                    ->all(),
                'shifts' => [
                    ['value' => 'day', 'label' => 'Shift pagi'],
                    ['value' => 'night', 'label' => 'Shift malam'],
                ],
                'profiles' => collect((array) config('attendance.profiles'))
                    ->map(fn (array $profile, string $value): array => [
                        'value' => $value,
                        'label' => (string) ($profile['label'] ?? $value),
                    ])
                    ->values()
                    ->all(),
                'conditions' => collect(AttendanceBulkCorrectionService::CONDITIONS)
                    ->map(fn (string $label, string $value): array => compact('value', 'label'))
                    ->values()
                    ->all(),
            ],
            'initialSection' => $initialSection,
            'workCalendarOptions' => [
                'companies' => $companyOptions,
                'profiles' => collect(SpecialWorkSchedule::PROFILES)
                    ->map(fn (string $label, string $value): array => compact('value', 'label'))
                    ->values()
                    ->all(),
                'dayTypes' => collect(SpecialWorkSchedule::DAY_TYPES)
                    ->map(fn (string $label, string $value): array => compact('value', 'label'))
                    ->values()
                    ->all(),
                'shifts' => collect(SpecialWorkSchedule::SHIFTS)
                    ->map(fn (string $label, string $value): array => compact('value', 'label'))
                    ->values()
                    ->all(),
                'syncTargets' => collect($calendarSyncTenants->options())
                    ->map(fn (string $label, string $value): array => compact('value', 'label'))
                    ->values()
                    ->all(),
            ],
            'adminSalaryLimit' => $salaryVisibility->limit(),
            'attendanceToleranceMinutes' => $attendancePolicySettings->toleranceMinutes(),
            'attendanceRequiredPunchCount' => $attendancePolicySettings->requiredPunchCount(),
            'counts' => [
                'employees' => Karyawan::query()->count(),
                'activeEmployees' => Karyawan::query()
                    ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
                    ->count(),
            ],
        ]);
    }

    public function updateAdminSalaryLimit(
        Request $request,
        AdminSalaryVisibility $salaryVisibility,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $validated = $request->validate([
            'admin_salary_limit' => ['required', 'integer', 'min:0', 'max:999999999999'],
        ]);

        $salaryVisibility->updateLimit($validated['admin_salary_limit']);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Batas gaji Admin diperbarui',
            'message' => 'Role Admin sekarang hanya dapat melihat gaji pokok dan gaji tetap sampai batas gaji yang baru.',
        ]);
    }

    public function updateAttendanceTolerance(
        Request $request,
        AttendancePolicySettings $attendancePolicySettings,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $validated = $request->validate([
            'attendance_tolerance_minutes' => ['required', 'integer', 'between:0,120'],
        ]);

        $attendancePolicySettings->updateToleranceMinutes(
            $validated['attendance_tolerance_minutes'],
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Toleransi attendance diperbarui',
            'message' => 'Toleransi keterlambatan punch masuk berhasil diubah.',
        ]);
    }

    public function updateAttendanceRequiredPunchCount(
        Request $request,
        AttendancePolicySettings $attendancePolicySettings,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $validated = $request->validate([
            'attendance_required_punch_count' => ['required', 'integer', Rule::in([2, 4])],
        ]);

        $attendancePolicySettings->updateRequiredPunchCount(
            $validated['attendance_required_punch_count'],
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Ketentuan punch attendance diperbarui',
            'message' => 'Jumlah punch minimum karyawan reguler berhasil diubah.',
        ]);
    }

    public function updateApplicationSettings(
        Request $request,
        PayrollAuditService $payrollAuditService,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $validated = $request->validate([
            'company_name' => ['required', 'string', 'max:100'],
            'jp_salary_cap' => ['required', 'integer', 'between:0,999999999999'],
            'jkk_company_rate' => ['required', 'numeric', 'between:0,100'],
            'employee_migration_enabled' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($validated, $request, $payrollAuditService): void {
            Setting::putMany('general', [
                'company_name' => $validated['company_name'],
                ...(array_key_exists('employee_migration_enabled', $validated)
                    ? ['employee_migration_enabled' => $validated['employee_migration_enabled']]
                    : []),
            ]);
            Setting::putMany('payroll', [
                'jp_salary_cap' => $validated['jp_salary_cap'],
                'jkk_company_rate' => $validated['jkk_company_rate'],
            ]);
            Cache::forget('app.company_name');
            $payrollAuditService->record(
                eventType: 'payroll_setting_updated',
                subjectType: 'application_settings',
                subjectId: null,
                subjectLabel: 'Parameter organisasi dan payroll',
                changes: collect($validated)
                    ->map(fn (mixed $value, string $field): array => [
                        'field' => $field,
                        'label' => $field,
                        'old' => null,
                        'new' => $value,
                    ])
                    ->values()
                    ->all(),
                actor: $request->user(),
            );
        });

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Parameter aplikasi diperbarui',
            'message' => 'Nama organisasi, batas JP, dan tarif JKK berhasil disimpan.',
        ]);
    }

    public function updateEmployeeIdCardSettings(
        Request $request,
        EmployeeIdCardSettings $settings,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);
        $enabled = (bool) $validated['enabled'];
        $settings->updateEnabled($enabled);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Pengaturan ID Card diperbarui',
            'message' => $enabled
                ? 'Tombol cetak ID Card karyawan sekarang aktif.'
                : 'Tombol cetak ID Card karyawan sekarang nonaktif.',
        ]);
    }

    public function updateLeavePolicy(
        Request $request,
        LeavePolicySettings $settings,
        PayrollAuditService $audit,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');
        $validated = $request->validate([
            'employee_request_enabled' => ['required', 'boolean'],
            'approval_mode' => ['required', 'in:direct_manager,supervisor_then_manager'],
            'payroll_methods' => ['required', 'in:monthly,monthly_hourly'],
        ]);
        $settings->update($validated);
        $audit->record(
            eventType: 'leave_policy_updated',
            subjectType: 'leave_policy',
            subjectId: null,
            subjectLabel: 'Kebijakan kelayakan cuti',
            metadata: $validated,
            actor: $request->user(),
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Kebijakan cuti diperbarui',
            'message' => 'Mode approval dan metode penggajian yang berhak telah disimpan.',
        ]);
    }

    public function updateBulkLeaveAssignment(
        Request $request,
        KaryawanEmploymentService $employment,
        PayrollAuditService $audit,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');
        $validated = $request->validate([
            'manager_nip' => ['nullable', 'integer', 'min:1', 'different:supervisor_nip'],
            'supervisor_nip' => ['nullable', 'integer', 'min:1'],
        ]);
        $managerNip = isset($validated['manager_nip']) ? (int) $validated['manager_nip'] : null;
        $supervisorNip = isset($validated['supervisor_nip']) ? (int) $validated['supervisor_nip'] : null;
        $activeStatuses = KaryawanStatus::valuesForFilter('active');
        $manager = $managerNip === null
            ? null
            : Karyawan::query()->where('nip', $managerNip)->whereIn('status_karyawan', $activeStatuses)->first();
        $supervisor = $supervisorNip === null
            ? null
            : Karyawan::query()->where('nip', $supervisorNip)->whereIn('status_karyawan', $activeStatuses)->first();

        if ($managerNip !== null && $manager === null) {
            throw ValidationException::withMessages([
                'manager_nip' => 'NIP Manager tidak ditemukan sebagai karyawan aktif pada tenant ini.',
            ]);
        }

        if ($supervisorNip !== null && $supervisor === null) {
            throw ValidationException::withMessages([
                'supervisor_nip' => 'NIP Supervisor tidak ditemukan sebagai karyawan aktif pada tenant ini.',
            ]);
        }

        $activeQuery = Karyawan::query()->whereIn('status_karyawan', $activeStatuses);

        if (! (clone $activeQuery)->exists()) {
            throw ValidationException::withMessages([
                'manager_nip' => 'Tidak ada karyawan aktif pada tenant ini.',
            ]);
        }

        $result = DB::transaction(function () use (
            $activeQuery,
            $activeStatuses,
            $managerNip,
            $supervisorNip,
            $employment,
            $request,
            $audit,
        ): array {
            $oldManagerNips = (clone $activeQuery)
                ->whereNotNull('leave_manager_nip')
                ->distinct()
                ->pluck('leave_manager_nip')
                ->map(fn ($nip): int => (int) $nip);
            $oldSupervisorNips = (clone $activeQuery)
                ->whereNotNull('leave_supervisor_nip')
                ->distinct()
                ->pluck('leave_supervisor_nip')
                ->map(fn ($nip): int => (int) $nip);
            $employeeCount = (clone $activeQuery)->count();

            (clone $activeQuery)->update(['leave_manager_nip' => $managerNip]);
            (clone $activeQuery)->update(['leave_supervisor_nip' => $supervisorNip]);

            if ($managerNip !== null) {
                (clone $activeQuery)
                    ->where('nip', $managerNip)
                    ->update(['leave_manager_nip' => null]);
            }

            if ($supervisorNip !== null) {
                (clone $activeQuery)
                    ->where('nip', $supervisorNip)
                    ->update(['leave_supervisor_nip' => null]);
            }

            $roles = [];

            if ($managerNip !== null) {
                $roles[$managerNip] = 4;
            }

            if ($supervisorNip !== null) {
                $roles[$supervisorNip] = 3;
            }

            foreach ($oldManagerNips->merge($oldSupervisorNips)->unique() as $oldNip) {
                if (! isset($roles[$oldNip])) {
                    $roles[$oldNip] = 1;
                }
            }

            $employment->syncBulkLeaveApproverRoles(
                collect($roles)
                    ->map(fn (int $role, int $nip): array => compact('nip', 'role'))
                    ->values()
                    ->all(),
            );
            $audit->record(
                eventType: 'leave_approver_assignment_bulk_updated',
                subjectType: 'karyawan',
                subjectId: null,
                subjectLabel: 'Penugasan atasan cuti massal',
                metadata: [
                    'employee_count' => $employeeCount,
                    'manager_nip' => $managerNip,
                    'supervisor_nip' => $supervisorNip,
                    'previous_manager_nips' => $oldManagerNips->all(),
                    'previous_supervisor_nips' => $oldSupervisorNips->all(),
                ],
                actor: $request->user(),
            );

            return [
                'employee_count' => $employeeCount,
            ];
        });

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Penugasan atasan cuti diperbarui',
            'message' => "{$result['employee_count']} karyawan aktif berhasil diperbarui.",
        ]);
    }

    public function reassignLeaveApprover(
        Request $request,
        KaryawanEmploymentService $employment,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');
        $data = $request->validate([
            'role_type' => ['required', 'in:manager,supervisor'],
            'old_nip' => ['required', 'integer', 'min:1'],
            'replacement_nip' => ['required', 'integer', 'min:1', 'different:old_nip'],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $oldApprover = Karyawan::query()
            ->where('nip', $data['old_nip'])
            ->first();

        if ($oldApprover === null) {
            throw ValidationException::withMessages([
                'old_nip' => 'NIP approver lama tidak ditemukan pada tenant ini.',
            ]);
        }

        $result = $employment->reassignLeaveApprover(
            oldApprover: $oldApprover,
            roleType: $data['role_type'],
            replacementNip: (int) $data['replacement_nip'],
            actor: $request->user(),
            reason: $data['reason'] ?? null,
        );
        $roleLabel = $result['role_type'] === 'manager' ? 'Manager' : 'Supervisor';

        return back()->with('toast', [
            'type' => 'success',
            'title' => "{$roleLabel} cuti berhasil dipindahkan",
            'message' => "{$result['assigned_employee_count']} assignment karyawan dan "
                ."{$result['pending_request_count']} request pending dipindahkan ke NIP {$result['replacement_nip']}.",
        ]);
    }

    public function leaveApproverOptions(Request $request): JsonResponse
    {
        Gate::authorize('access-developer-settings');
        $search = trim((string) $request->query('search', ''));
        $employees = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('nama', 'like', "%{$search}%")
                        ->orWhere('nip', 'like', "%{$search}%");
                });
            })
            ->orderBy('nama')
            ->limit(20)
            ->get(['nip', 'nama'])
            ->map(fn (Karyawan $employee): array => [
                'value' => (int) $employee->nip,
                'label' => "{$employee->nip} - {$employee->nama}",
                'nip' => (int) $employee->nip,
                'name' => $employee->nama,
            ]);

        return response()->json($employees);
    }

    /**
     * @return array{manager: list<array<string, mixed>>, supervisor: list<array<string, mixed>>}
     */
    private function leaveApproverAssignments(): array
    {
        $managerCounts = Karyawan::query()
            ->whereNotNull('leave_manager_nip')
            ->selectRaw('leave_manager_nip as nip, COUNT(*) as aggregate')
            ->groupBy('leave_manager_nip')
            ->pluck('aggregate', 'nip');
        $supervisorCounts = Karyawan::query()
            ->whereNotNull('leave_supervisor_nip')
            ->selectRaw('leave_supervisor_nip as nip, COUNT(*) as aggregate')
            ->groupBy('leave_supervisor_nip')
            ->pluck('aggregate', 'nip');
        $managerPending = LeaveRequest::query()
            ->where('status', 'pending_manager')
            ->whereNotNull('manager_nip')
            ->selectRaw('manager_nip as nip, COUNT(*) as aggregate')
            ->groupBy('manager_nip')
            ->pluck('aggregate', 'nip');
        $supervisorPending = LeaveRequest::query()
            ->where('status', 'pending_supervisor')
            ->whereNotNull('supervisor_nip')
            ->selectRaw('supervisor_nip as nip, COUNT(*) as aggregate')
            ->groupBy('supervisor_nip')
            ->pluck('aggregate', 'nip');
        $nips = $managerCounts->keys()
            ->merge($supervisorCounts->keys())
            ->merge($managerPending->keys())
            ->merge($supervisorPending->keys())
            ->map(fn ($nip): int => (int) $nip)
            ->unique()
            ->values();
        $employees = Karyawan::query()
            ->whereIn('nip', $nips)
            ->get(['nip', 'nama'])
            ->keyBy(fn (Karyawan $employee): int => (int) $employee->nip);

        $manager = $nips
            ->filter(fn (int $nip): bool => $managerCounts->has($nip) || $managerPending->has($nip))
            ->map(fn (int $nip): array => [
                'nip' => $nip,
                'name' => $employees->get($nip)?->nama ?? "NIP {$nip}",
                'assigned_employee_count' => (int) ($managerCounts->get($nip) ?? 0),
                'pending_request_count' => (int) ($managerPending->get($nip) ?? 0),
                'also_supervisor' => $supervisorCounts->has($nip) || $supervisorPending->has($nip),
            ])
            ->sortBy('name')
            ->values()
            ->all();
        $supervisor = $nips
            ->filter(fn (int $nip): bool => $supervisorCounts->has($nip) || $supervisorPending->has($nip))
            ->map(fn (int $nip): array => [
                'nip' => $nip,
                'name' => $employees->get($nip)?->nama ?? "NIP {$nip}",
                'assigned_employee_count' => (int) ($supervisorCounts->get($nip) ?? 0),
                'pending_request_count' => (int) ($supervisorPending->get($nip) ?? 0),
                'also_manager' => $managerCounts->has($nip) || $managerPending->has($nip),
            ])
            ->sortBy('name')
            ->values()
            ->all();

        return compact('manager', 'supervisor');
    }

    public function copy(
        KaryawanMigrationService $migrationService,
        PayrollAuditService $payrollAuditService,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        try {
            $result = $migrationService->copy();
            $payrollAuditService->record(
                eventType: 'employee_migrated',
                subjectType: 'database_migration',
                subjectId: null,
                subjectLabel: 'Copy karyawan dari '.config('database.source_database'),
                changes: [],
                metadata: [
                    'statistics' => $result['statistics'],
                    'source_database' => config('database.source_database'),
                ],
            );
            $iuranAirAdjustmentsCreated = (int) (
                $result['statistics']['iuran_air_adjustments_created'] ?? 0
            );
            $iuranAirAdjustmentsUpdated = (int) (
                $result['statistics']['iuran_air_adjustments_updated'] ?? 0
            );
            $iuranAirAdjustmentsDeactivated = (int) (
                $result['statistics']['iuran_air_adjustments_deactivated'] ?? 0
            );

            return redirect()
                ->route('admin.developer-settings.index', ['resource' => 'companies'])
                ->with('migration_result', $result)
                ->with('toast', [
                    'type' => 'success',
                    'title' => 'Sinkronisasi karyawan selesai',
                    'message' => $result['statistics']['inserted']
                        .' karyawan baru ditambahkan, '
                        .$result['statistics']['updated']
                        .' karyawan diperbarui, dan '
                        .($result['statistics']['retained_target_only'] ?? 0)
                        .' data target-only dipertahankan. '
                        .$iuranAirAdjustmentsCreated
                        .' Iuran Air baru, '
                        .$iuranAirAdjustmentsUpdated
                        .' disinkronkan, dan '
                        .$iuranAirAdjustmentsDeactivated
                        .' dinonaktifkan. Tidak ada data karyawan, attendance, atau payroll yang dihapus.',
                ]);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('toast', [
                'type' => 'error',
                'title' => 'Copy karyawan gagal',
                'message' => trim((string) config('database.source_database', '')) === ''
                    ? 'DB_SOURCE_DATABASE belum diisi di file .env.'
                    : 'Transaksi dibatalkan. Periksa nama database dan akses koneksi database.',
            ]);
        }
    }

    public function copyMasterData(KaryawanMigrationService $migrationService): RedirectResponse
    {
        Gate::authorize('access-developer-settings');

        try {
            $result = $migrationService->copyMasterData();

            return redirect()
                ->route('admin.developer-settings.index', ['resource' => 'companies'])
                ->with('master_copy_result', $result)
                ->with('toast', [
                    'type' => 'success',
                    'title' => 'Copy master data selesai',
                    'message' => $result['totals']['deleted_rows']
                        .' data lama dihapus dan '
                        .$result['totals']['created_rows']
                        .' data source berhasil disalin.',
                ]);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('toast', [
                'type' => 'error',
                'title' => 'Copy master data gagal',
                'message' => trim((string) config('database.source_database', '')) === ''
                    ? 'DB_SOURCE_DATABASE belum diisi di file .env.'
                    : 'Transaksi dibatalkan. Periksa nama database dan akses koneksi database.',
            ]);
        }
    }

    public function previewLegacySalaryHistory(
        LegacySalaryHistoryImportService $importService,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        try {
            return back()->with('legacy_salary_history_result', [
                'mode' => 'preview',
                ...$importService->preview(),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors([
                'legacy_salary_history' => trim((string) config('database.source_database', '')) === ''
                    ? 'DB_SOURCE_DATABASE belum diisi.'
                    : 'Preview riwayat gaji lama gagal dibaca. Periksa database source dan tabel payrolls.',
            ]);
        }
    }

    public function importLegacySalaryHistory(
        Request $request,
        LegacySalaryHistoryImportService $importService,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        try {
            $result = $importService->import($request->user());

            return back()->with('legacy_salary_history_result', [
                'mode' => 'import',
                ...$result,
            ])->with('toast', [
                'type' => 'success',
                'title' => 'Riwayat gaji lama diimport',
                'message' => $result['created'].' riwayat dibuat, '
                    .$result['updated'].' diperbarui, dan '
                    .$result['unchanged'].' tidak berubah.',
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors([
                'legacy_salary_history' => 'Import riwayat gaji gagal. Periksa database source, tabel payrolls, dan data NIP.',
            ]);
        }
    }
}
