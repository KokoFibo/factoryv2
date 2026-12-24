<?php

namespace App\Http\Controllers\Admin;

use App\Enums\KaryawanStatus;
use App\Enums\OutsourceType;
use App\Enums\PayrollMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\BulkEmployeeStatusRequest;
use App\Http\Requests\EmployeeFileRequest;
use App\Http\Requests\ReinstateEmployeeRequest;
use App\Http\Requests\SaveKaryawanRequest;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\Etnis;
use App\Models\Jabatan;
use App\Models\JobGrade;
use App\Models\Karyawan;
use App\Models\KaryawanEmploymentEvent;
use App\Support\AdminSalaryVisibility;
use App\Support\Attendance\LeaveEligibilityService;
use App\Support\DashboardMetricsService;
use App\Support\FrontendTableColumnSettings;
use App\Support\KaryawanOptions;
use App\Support\Payroll\EmployeeDocumentStorage;
use App\Support\Payroll\EmployeeIdCardSettings;
use App\Support\Payroll\KaryawanEmploymentService;
use App\Support\Payroll\KaryawanExcelExporter;
use App\Support\Payroll\KaryawanExcelKhususExporter;
use App\Support\Payroll\PayrollService;
use App\Support\Payroll\SalaryAdjustmentHistoryService;
use App\Support\TenantContext;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class EmployeeController extends Controller
{
    private const PER_PAGE_OPTIONS = [5, 10, 25, 50, 100];

    private const REQUIRED_EMPLOYEE_FIELDS = [
        'company_id',
        'directorate_id',
        'department_id',
        'jabatan_id',
        'metode_penggajian',
        'gaji_pokok',
        'gaji_overtime',
    ];

    private const SORTABLE_FIELDS = [
        'nip',
        'nama',
        'email',
        'status_karyawan',
        'company_id',
        'directorate_id',
        'department_id',
        'jabatan_id',
        'job_grade_id',
        'tanggal_bergabung',
        'tanggal_resigned',
        'gender',
        'pendidikan',
        'status_pernikahan',
        'no_npwp',
        'gaji_pokok',
        'metode_penggajian',
        'gaji_bpjs',
        'gaji_overtime',
        'tanggal_update',
    ];

    public function __construct(
        private readonly AdminSalaryVisibility $salaryVisibility,
        private readonly TenantContext $tenant,
        private readonly EmployeeDocumentStorage $documents,
        private readonly DashboardMetricsService $metrics,
        private readonly SalaryAdjustmentHistoryService $salaryHistory,
        private readonly PayrollService $payrollService,
        private readonly KaryawanEmploymentService $employment,
        private readonly FrontendTableColumnSettings $tableColumns,
        private readonly EmployeeIdCardSettings $idCardSettings,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Karyawan::class);

        $filters = $this->filterState($request);
        $employeeQuery = $this->filteredQuery($filters);
        $karyawans = (clone $employeeQuery)
            ->paginate($filters['perPage'])
            ->withQueryString()
            ->through(function (Karyawan $karyawan) use ($request): array {
                $maskSalary = $this->salaryVisibility->shouldMaskSalary($karyawan, $request->user());

                $row = [
                    'id' => $karyawan->id,
                    'uuid' => $karyawan->uuid,
                    'nip' => $karyawan->nip,
                    'nama' => $karyawan->nama,
                    'email' => $karyawan->email,
                    'hp' => $karyawan->hp,
                    'job_grade' => $karyawan->jobGrade ? [
                        'grade' => $karyawan->jobGrade->grade,
                        'name' => $karyawan->jobGrade->grade_name,
                    ] : null,
                    'company' => $karyawan->company?->name,
                    'directorate' => $karyawan->directorate?->name,
                    'department' => $karyawan->department?->name,
                    'jabatan' => $karyawan->jabatan?->name,
                    'etnis' => $karyawan->etnis?->name,
                    'status' => $karyawan->status_karyawan?->value,
                    'status_label' => $karyawan->status_karyawan?->displayLabel(),
                    'status_active' => $karyawan->status_karyawan?->usesActiveDot() ?? false,
                    'lama_bekerja' => $karyawan->lamaBekerja(),
                    'metode_penggajian' => $karyawan->metode_penggajian?->value,
                    'metode_penggajian_label' => $karyawan->metode_penggajian?->label(),
                    'salary_restricted' => $maskSalary,
                    'gaji_pokok' => $maskSalary ? null : $karyawan->gaji_pokok,
                    'gaji_bpjs' => $karyawan->gaji_bpjs,
                    'gaji_overtime' => $karyawan->gaji_overtime,
                    'tanggal_update' => $karyawan->tanggal_update?->format('Y-m-d'),
                    'is_incomplete' => $this->isIncomplete($karyawan),
                    'tanggal_bergabung' => $karyawan->tanggal_bergabung?->toDateString(),
                    'tanggal_resigned' => $karyawan->tanggal_resigned?->toDateString(),
                    'gender' => $karyawan->gender,
                    'pendidikan' => $karyawan->pendidikan,
                    'status_pernikahan' => $karyawan->status_pernikahan,
                    'no_npwp' => $karyawan->no_npwp,
                ];
                $row['extra_values'] = $this->tableColumns->extraValues($row, 'employees');

                return $row;
            });
        $incompleteEmployees = $this->whereIncomplete($employeeQuery)
            ->orderBy('nip')
            ->get(['uuid', 'nip', 'nama'])
            ->map(fn (Karyawan $employee): array => [
                'uuid' => $employee->uuid,
                'nip' => $employee->nip,
                'nama' => $employee->nama,
            ])
            ->all();
        $salaryMissingEmployees = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->where(function (Builder $query): void {
                $query->whereNull('gaji_pokok')
                    ->orWhere('gaji_pokok', '<=', 0);
            })
            ->orderBy('nip')
            ->get(['uuid', 'nip', 'nama'])
            ->map(fn (Karyawan $employee): array => [
                'uuid' => $employee->uuid,
                'nip' => $employee->nip,
                'nama' => $employee->nama,
            ])
            ->all();

        return Inertia::render('Employees/Index', [
            'karyawans' => $karyawans,
            'bankAccountAudit' => $this->metrics->bankAccountAudit(),
            'canManageSalaryAdjustment' => $request->user()->can('manage-salary-adjustments'),
            'canPrintIdCard' => $this->idCardSettings->enabled(),
            'incompleteEmployees' => $incompleteEmployees,
            'salaryMissingEmployees' => $salaryMissingEmployees,
            'extraColumns' => $this->tableColumns->visibleColumns('employees'),
            'filters' => $filters,
            'canSendNotifications' => $request->user()->can('send-employee-notifications'),
            'notificationCampaigns' => $request->user()->can('send-employee-notifications')
                ? EmployeeNotificationController::recentCampaigns()
                : [],
            'notificationAudienceOptions' => [
                'companies' => $this->companyOptions(),
            ],
            'filterOptions' => [
                'companies' => $this->companyOptions(),
                'directorates' => $this->relatedOptions(
                    Directorate::class,
                    'directorate_id',
                    $filters,
                    ['company_id' => 'companyId'],
                ),
                'departments' => $this->relatedOptions(
                    Department::class,
                    'department_id',
                    $filters,
                    ['company_id' => 'companyId', 'directorate_id' => 'directorateId'],
                ),
                'jabatans' => $this->relatedOptions(
                    Jabatan::class,
                    'jabatan_id',
                    $filters,
                    ['company_id' => 'companyId', 'directorate_id' => 'directorateId', 'department_id' => 'departmentId'],
                ),
                'statuses' => collect(KaryawanStatus::filterOptions())
                    ->map(fn (string $label, string $value): array => compact('value', 'label'))
                    ->values()
                    ->all(),
                'payrollMethods' => PayrollMethod::options(),
                'perPage' => self::PER_PAGE_OPTIONS,
            ],
        ]);
    }

    public function searchOptions(
        Request $request,
        LeaveEligibilityService $leaveEligibility,
    ): JsonResponse {
        Gate::authorize('viewAny', Karyawan::class);

        $search = trim((string) $request->query('search', ''));
        $payrollMethod = trim((string) $request->query('payroll_method', ''));
        $includeInactive = $request->boolean('include_inactive');
        $eligibleForLeaveOn = trim((string) $request->query('eligible_for_leave_on', ''));
        $eligibleDate = null;

        if ($eligibleForLeaveOn !== '') {
            try {
                $eligibleDate = CarbonImmutable::parse($eligibleForLeaveOn)->startOfDay();
            } catch (Throwable) {
                $eligibleDate = null;
            }
        }

        $employees = Karyawan::query()
            ->select(['id', 'nip', 'nama', 'tanggal_bergabung'])
            ->when(
                ! $includeInactive,
                fn (Builder $query) => $query->whereIn(
                    'status_karyawan',
                    KaryawanStatus::valuesForFilter('active'),
                ),
            )
            ->where('outsource', OutsourceType::NonOs->value)
            ->when(
                $payrollMethod === PayrollMethod::Monthly->value,
                fn (Builder $query) => $query->where('metode_penggajian', PayrollMethod::Monthly->value),
            )
            ->when(
                $eligibleDate !== null,
                fn (Builder $query) => $query->whereDate(
                    'tanggal_bergabung',
                    '<',
                    $leaveEligibility->latestJoiningDate($eligibleDate)->toDateString(),
                ),
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('nama', 'like', "%{$search}%")
                        ->orWhere('nip', 'like', "%{$search}%");
                });
            })
            ->orderBy('nama')
            ->limit(20)
            ->get()
            ->map(fn (Karyawan $employee): array => [
                'value' => $employee->id,
                'label' => "{$employee->nip} - {$employee->nama}",
                'nama' => $employee->nama,
                'nip' => $employee->nip,
                'leave_eligible_from' => $leaveEligibility->eligibleFrom($employee)?->toDateString(),
            ]);

        return response()->json($employees);
    }

    public function create(): Response
    {
        Gate::authorize('create', Karyawan::class);

        return Inertia::render('Employees/Form', [
            'employee' => null,
            'salaryRestricted' => false,
            'files' => [],
            'documentsError' => null,
            'options' => $this->formOptions(),
        ]);
    }

    public function store(SaveKaryawanRequest $request): RedirectResponse
    {
        $validated = $this->normalizedAttributes($request->validated());
        $karyawan = DB::transaction(function () use ($validated, $request): Karyawan {
            $karyawan = Karyawan::query()->create([
                ...$validated,
                'company_id' => $this->tenant->company()?->id ?? (int) $validated['company_id'],
                'nip' => karyawan_next_nip(),
                'tanggal_update' => now()->toDateString(),
            ]);
            $this->salaryHistory->recordInitialSalary($karyawan, $request->user());

            return $karyawan;
        });
        $this->employment->syncLeaveApproverRoles($karyawan, null, null);

        return redirect()
            ->route('admin.employees.index')
            ->with('toast', [
                'type' => 'success',
                'title' => 'Karyawan ditambahkan',
                'message' => "{$karyawan->nama} berhasil disimpan.",
            ]);
    }

    public function edit(Request $request, Karyawan $karyawan): Response
    {
        Gate::authorize('update', $karyawan);
        $salaryRestricted = $this->salaryVisibility->shouldMaskSalary($karyawan, $request->user());
        $employee = [
            'id' => $karyawan->id,
            'uuid' => $karyawan->uuid,
            ...$karyawan->only($karyawan->getFillable()),
            'tanggal_lahir' => $karyawan->tanggal_lahir?->toDateString(),
            'tanggal_bergabung' => $karyawan->tanggal_bergabung?->toDateString(),
            'tanggal_resigned' => $karyawan->tanggal_resigned?->toDateString(),
            'tanggal_blacklist' => $karyawan->tanggal_blacklist?->toDateString(),
            'status_karyawan' => $karyawan->status_karyawan?->value,
            'outsource' => $karyawan->outsource?->value,
            'metode_penggajian' => $karyawan->metode_penggajian?->value,
        ];

        if ($salaryRestricted) {
            foreach (AdminSalaryVisibility::RESTRICTED_PAYROLL_FIELDS as $field) {
                $employee[$field] = null;
            }
        }

        $documents = $this->employeeDocuments($karyawan);

        return Inertia::render('Employees/Form', [
            'employee' => $employee,
            'salaryRestricted' => $salaryRestricted,
            'files' => $documents['files'],
            'documentsError' => $documents['error'],
            'options' => $this->formOptions(),
        ]);
    }

    public function show(Request $request, Karyawan $karyawan): Response
    {
        Gate::authorize('view', $karyawan);
        $salaryRestricted = $this->salaryVisibility->shouldMaskSalary($karyawan, $request->user());
        $karyawan->load([
            'company:id,name,code',
            'directorate:id,name',
            'department:id,name',
            'jabatan:id,name',
            'jobGrade:id,grade,grade_name',
            'etnis:id,name',
        ]);

        $employee = [
            'id' => $karyawan->id,
            'uuid' => $karyawan->uuid,
            ...$karyawan->only($karyawan->getFillable()),
            'tanggal_lahir' => $karyawan->tanggal_lahir?->toDateString(),
            'tanggal_bergabung' => $karyawan->tanggal_bergabung?->toDateString(),
            'tanggal_resigned' => $karyawan->tanggal_resigned?->toDateString(),
            'tanggal_blacklist' => $karyawan->tanggal_blacklist?->toDateString(),
            'status_karyawan' => $karyawan->status_karyawan?->value,
            'status_label' => $karyawan->status_karyawan?->displayLabel(),
            'outsource' => $karyawan->outsource?->value,
            'metode_penggajian' => $karyawan->metode_penggajian?->value,
            'company' => $karyawan->company?->name,
            'directorate' => $karyawan->directorate?->name,
            'department' => $karyawan->department?->name,
            'jabatan' => $karyawan->jabatan?->name,
            'job_grade' => $karyawan->jobGrade ? [
                'grade' => $karyawan->jobGrade->grade,
                'name' => $karyawan->jobGrade->grade_name,
            ] : null,
            'etnis' => $karyawan->etnis?->name,
        ];

        if ($salaryRestricted) {
            foreach (AdminSalaryVisibility::RESTRICTED_PAYROLL_FIELDS as $field) {
                $employee[$field] = null;
            }
        }

        $documents = $this->employeeDocuments($karyawan);
        $events = $karyawan->employmentEvents()
            ->latest('changed_at')
            ->limit(30)
            ->get()
            ->map(fn (KaryawanEmploymentEvent $event): array => [
                'id' => $event->id,
                'event_type' => $event->event_type,
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'effective_at' => $event->effective_at?->toDateString(),
                'reason' => $event->reason,
                'changed_at' => $event->changed_at->toIso8601String(),
                'changed_by' => $event->changedBy?->name,
                'undo_deadline_at' => $event->undo_deadline_at?->toIso8601String(),
                'undone_at' => $event->undone_at?->toIso8601String(),
                'undone_by' => $event->undoneBy?->name,
                'snapshot' => $event->snapshot,
                'integration_status' => $event->integration_status,
            ]);

        return Inertia::render('Employees/Show', [
            'employee' => $employee,
            'salaryRestricted' => $salaryRestricted,
            'files' => $documents['files'],
            'documentsError' => $documents['error'],
            'employmentEvents' => $events,
            'canMutateEmployment' => $request->user()->can('update', $karyawan),
            'employeeMigration' => [
                'enabled' => app(\App\Support\Payroll\EmployeeMigrationDestinationRegistry::class)->enabled(),
                'canMigrate' => in_array((int) $request->user()->role, [5, 6, 7, 8], true),
                'destinations' => app(\App\Support\Payroll\EmployeeMigrationDestinationRegistry::class)->options(),
                'activeOperation' => $karyawan->archived_at === null
                    ? \App\Models\EmployeeMigrationOperation::query()
                        ->where('source_karyawan_id', $karyawan->id)
                        ->latest('id')
                        ->first(['operation_id', 'status', 'target_tenant_code', 'error_message'])
                    : null,
            ],
        ]);
    }

    public function printIdCard(Karyawan $karyawan): Response
    {
        Gate::authorize('view', $karyawan);
        abort_unless($this->idCardSettings->enabled(), 404);
        $karyawan->loadMissing(['department:id,name', 'jabatan:id,name']);

        return Inertia::render('Employees/IdCardPrint', [
            'nama' => filled($karyawan->nama) ? (string) $karyawan->nama : '-',
            'nip' => filled($karyawan->nip) ? (string) $karyawan->nip : '-',
            'department' => filled($karyawan->department?->name)
                ? $karyawan->department->name
                : '-',
            'jabatan' => filled($karyawan->jabatan?->name)
                ? $karyawan->jabatan->name
                : '-',
        ]);
    }

    public function update(SaveKaryawanRequest $request, Karyawan $karyawan): RedirectResponse
    {
        $previousStatus = $karyawan->status_karyawan;
        $previousJoinDate = $karyawan->tanggal_bergabung?->toImmutable();
        $previousResignedAt = $karyawan->tanggal_resigned?->toImmutable();
        $previousBlacklistedAt = $karyawan->tanggal_blacklist?->toImmutable();
        $previousEmail = $karyawan->email;
        $previousSupervisorNip = $karyawan->leave_supervisor_nip;
        $previousManagerNip = $karyawan->leave_manager_nip;
        $salaryBefore = $karyawan->only([
            'gaji_pokok',
            'gaji_overtime',
            'thr_amount',
            'thr_period',
        ]);
        $attributes = $this->normalizedAttributes($request->validated());
        $attributes['company_id'] = $this->tenant->company()?->id
            ?? (int) $attributes['company_id'];
        $newStatus = KaryawanStatus::from($attributes['status_karyawan']);
        $nextEmail = filled($attributes['email'] ?? null)
            ? mb_strtolower(trim((string) $attributes['email']))
            : null;
        $emailChanged = mb_strtolower(trim((string) $previousEmail)) !== ($nextEmail ?? '');
        $emailSync = null;

        $this->employment->assertStatusTransitionAllowed($karyawan, $newStatus);

        if (
            $emailChanged
            && (
                ! $previousStatus?->supportsEmailChange()
                || ! $newStatus->supportsEmailChange()
            )
        ) {
            throw ValidationException::withMessages([
                'email' => 'Email hanya dapat diubah untuk karyawan PKWT, PKWTT, atau Dirumahkan.',
            ]);
        }

        if ($this->salaryVisibility->shouldMaskSalary($karyawan, $request->user())) {
            $attributes = [
                ...$attributes,
                ...$karyawan->only(AdminSalaryVisibility::RESTRICTED_PAYROLL_FIELDS),
            ];
        }

        DB::transaction(function () use (
            $attributes,
            $karyawan,
            $request,
            $salaryBefore,
            $previousStatus,
            $previousJoinDate,
            $previousResignedAt,
            $previousBlacklistedAt,
            $previousEmail,
            $newStatus,
            $emailChanged,
            $previousSupervisorNip,
            $previousManagerNip,
            &$emailSync,
        ): void {
            $snapshot = $this->employment->snapshot($karyawan);
            $karyawan->update([
                ...$attributes,
                'tanggal_update' => now()->toDateString(),
            ]);
            $this->salaryHistory->recordEmployeeEdit(
                $karyawan->refresh(),
                $salaryBefore,
                $request->user(),
            );

            if ($emailChanged) {
                $emailSync = $this->employment->syncEmailChange(
                    $karyawan->refresh(),
                    $previousEmail,
                    (string) $karyawan->email,
                );
            }

            $this->employment->syncLeaveApproverRoles(
                $karyawan->refresh(),
                $previousSupervisorNip,
                $previousManagerNip,
            );

            if (
                $previousStatus !== $newStatus
                && in_array($newStatus, [KaryawanStatus::Resigned, KaryawanStatus::Blacklist], true)
            ) {
                if ($previousJoinDate === null) {
                    throw ValidationException::withMessages([
                        'tanggal_bergabung' => 'Tanggal bergabung wajib tersedia sebelum mengubah status.',
                    ]);
                }

                $this->employment->recordStatusChange(
                    employee: $karyawan->refresh(),
                    previousStatus: $previousStatus,
                    previousJoinDate: $previousJoinDate,
                    previousResignedAt: $previousResignedAt,
                    previousBlacklistedAt: $previousBlacklistedAt,
                    previousEmail: $previousEmail,
                    actor: $request->user(),
                    snapshot: $snapshot,
                );
            }
        });

        if ($karyawan->only(array_keys($salaryBefore)) !== $salaryBefore) {
            $this->payrollService->refreshDraftPeriods();
        }

        $toast = $emailSync !== null && ($emailSync['user_found'] ?? false) === false
            ? [
                'type' => 'warning',
                'title' => 'Data karyawan diperbarui',
                'message' => 'Email payroll berubah, tetapi akun Presensi tidak ditemukan.',
            ]
            : [
                'type' => 'success',
                'title' => 'Karyawan diperbarui',
                'message' => "Perubahan data {$karyawan->nama} berhasil disimpan.",
            ];

        return redirect()
            ->route('admin.employees.index')
            ->with('toast', $toast);
    }

    public function resign(Request $request, Karyawan $karyawan): RedirectResponse
    {
        return $this->terminateFromDashboard(
            $request,
            $karyawan,
            KaryawanStatus::Resigned,
        );
    }

    public function blacklist(Request $request, Karyawan $karyawan): RedirectResponse
    {
        return $this->terminateFromDashboard(
            $request,
            $karyawan,
            KaryawanStatus::Blacklist,
        );
    }

    private function terminateFromDashboard(
        Request $request,
        Karyawan $karyawan,
        KaryawanStatus $targetStatus,
    ): RedirectResponse {
        Gate::authorize('update', $karyawan);

        $effectiveDate = CarbonImmutable::today();
        $this->employment->terminateActiveEmployee(
            employee: $karyawan,
            targetStatus: $targetStatus,
            effectiveDate: $effectiveDate,
            actor: $request->user(),
            reason: 'Perubahan status melalui dashboard',
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => $targetStatus === KaryawanStatus::Blacklist
                ? 'Karyawan di-blacklist'
                : 'Karyawan di-resign',
            'message' => "{$karyawan->nama} ditandai {$targetStatus->value} per {$effectiveDate->format('d/m/Y')}.",
        ]);
    }

    public function bulkEmploymentStatus(BulkEmployeeStatusRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $employeeIds = $validated['employee_ids'];
        $employees = Karyawan::query()
            ->whereIn('uuid', $employeeIds)
            ->get()
            ->keyBy('uuid');

        if ($employees->count() !== count($employeeIds)) {
            throw ValidationException::withMessages([
                'employee_ids' => 'Sebagian karyawan yang dipilih tidak ditemukan.',
            ]);
        }

        foreach ($employees as $employee) {
            Gate::authorize('update', $employee);
        }

        $targetStatus = KaryawanStatus::from($validated['status']);
        $effectiveDate = CarbonImmutable::today();
        $succeeded = 0;
        $failed = [];
        $eligibleEmployees = [];

        foreach ($employeeIds as $employeeId) {
            $employee = $employees->get($employeeId);

            if (! in_array($employee->status_karyawan?->value, KaryawanStatus::valuesForFilter('active'), true)) {
                $failed[] = [
                    'uuid' => $employee->uuid,
                    'name' => $employee->nama,
                    'reason' => 'Hanya karyawan aktif yang dapat diproses dari dashboard.',
                ];

                continue;
            }

            try {
                $this->employment->assertStatusTransitionAllowed($employee, $targetStatus);
                $eligibleEmployees[] = $employee;
            } catch (ValidationException $exception) {
                $failed[] = [
                    'uuid' => $employee->uuid,
                    'name' => $employee->nama,
                    'reason' => $this->firstValidationMessage($exception),
                ];
            }
        }

        foreach ($eligibleEmployees as $employee) {
            try {
                $this->employment->terminateActiveEmployee(
                    employee: $employee,
                    targetStatus: $targetStatus,
                    effectiveDate: $effectiveDate,
                    actor: $request->user(),
                    reason: 'Perubahan status melalui dashboard (bulk)',
                );
                $succeeded++;
            } catch (ValidationException $exception) {
                $failed[] = [
                    'uuid' => $employee->uuid,
                    'name' => $employee->nama,
                    'reason' => $this->firstValidationMessage($exception),
                ];
            } catch (Throwable $exception) {
                report($exception);
                $failed[] = [
                    'uuid' => $employee->uuid,
                    'name' => $employee->nama,
                    'reason' => 'Status karyawan gagal diperbarui. Silakan coba kembali.',
                ];
            }
        }

        return back()->with('employment_bulk_feedback', [
            'type' => $failed === [] ? 'success' : ($succeeded > 0 ? 'warn' : 'error'),
            'title' => $targetStatus === KaryawanStatus::Blacklist
                ? 'Proses Blacklist selesai'
                : 'Proses Resign selesai',
            'message' => "{$succeeded} karyawan berhasil diproses, ".count($failed).' karyawan gagal.',
            'succeeded' => $succeeded,
            'failed' => count($failed),
            'failed_items' => $failed,
        ]);
    }

    private function firstValidationMessage(ValidationException $exception): string
    {
        return (string) (collect($exception->errors())->flatten()->first()
            ?? 'Status karyawan gagal diperbarui.');
    }

    public function reinstate(
        ReinstateEmployeeRequest $request,
        Karyawan $karyawan,
    ): RedirectResponse {
        $event = $this->employment->reinstate(
            $karyawan,
            $request->validated(),
            $request->user(),
        );

        return back()->with('employment_feedback', [
            'type' => 'success',
            'title' => 'Karyawan berhasil di-reinstate',
            'message' => 'Akun presensi '
                .($event->integration_response['email'] ?? $request->validated('new_email'))
                .' sudah aktif dan email berisi password sementara telah dikirim. NIP final: '
                .($event->integration_response['resolved_nip'] ?? $karyawan->refresh()->nip).'.',
        ]);
    }

    public function storeFile(EmployeeFileRequest $request, Karyawan $karyawan): RedirectResponse
    {
        Gate::authorize('manageFiles', $karyawan);

        $type = $request->string('type')->toString();
        $maximum = (int) config("payroll.employee_documents.{$type}.max_files", 1);
        $current = $this->documents->countByType($karyawan, $type);

        if ($current >= $maximum) {
            throw ValidationException::withMessages([
                'file' => "Jumlah dokumen {$type} sudah mencapai maksimum {$maximum}.",
            ]);
        }

        $companyCode = $this->tenant->tenantCode();
        abort_if($companyCode === null, 503, 'TENANT_CODE belum dikonfigurasi.');

        $file = $this->documents->store(
            $request->file('file'),
            $type,
            $karyawan,
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Dokumen diunggah',
            'message' => "{$file['original_name']} berhasil disimpan.",
        ]);
    }

    public function destroyFile(Request $request, Karyawan $karyawan): RedirectResponse
    {
        Gate::authorize('deleteFiles', $karyawan);

        $validated = $request->validate([
            'path' => ['required', 'string', 'max:2048'],
        ]);

        abort_unless($this->documents->deleteFor($karyawan, $validated['path']), 404);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Dokumen dihapus',
            'message' => basename($validated['path']).' berhasil dihapus.',
        ]);
    }

    public function destroy(Karyawan $karyawan): RedirectResponse
    {
        Gate::authorize('delete', $karyawan);

        $name = $karyawan->nama;

        $karyawan->delete();

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Karyawan dihapus',
            'message' => "{$name} berhasil dihapus.",
        ]);
    }

    public function export(Request $request, KaryawanExcelExporter $exporter): BinaryFileResponse
    {
        Gate::authorize('export-employees');

        $filename = 'karyawan-'.now()->format('Ymd-His').'.xlsx';
        $path = $exporter->export(
            $this->filteredQuery($this->filterState($request))->lazy(500),
            $filename,
            $request->user(),
        );

        return response()
            ->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    public function exportKhusus(
        Request $request,
        KaryawanExcelKhususExporter $exporter,
    ): BinaryFileResponse {
        Gate::authorize('export-employees-khusus');

        $validated = $request->validate([
            'semua_data' => ['required', 'boolean'],
            'bulan' => ['required', 'integer', 'between:1,12'],
            'tahun' => ['required', 'integer', 'between:2000,2100'],
        ]);

        $includeAll = (bool) $validated['semua_data'];
        $monthStart = Carbon::create(
            (int) $validated['tahun'],
            (int) $validated['bulan'],
            1,
        )->startOfMonth();

        $query = Karyawan::query()
            ->with([
                'company:id,name',
                'directorate:id,name',
                'department:id,name',
                'jabatan:id,name',
                'jobGrade:id,grade,grade_name',
                'etnis:id,name',
            ])
            ->where(function (Builder $query) use ($includeAll, $monthStart): void {
                $query->whereIn('status_karyawan', [
                    KaryawanStatus::Pkwt->value,
                    KaryawanStatus::Pkwtt->value,
                    KaryawanStatus::Dirumahkan->value,
                ]);

                if ($includeAll) {
                    $query->orWhereIn('status_karyawan', [
                        KaryawanStatus::Resigned->value,
                        KaryawanStatus::Blacklist->value,
                    ]);

                    return;
                }

                $query->orWhere(function (Builder $query) use ($monthStart): void {
                    $query->where('status_karyawan', KaryawanStatus::Resigned->value)
                        ->whereNotNull('tanggal_resigned')
                        ->whereDate('tanggal_resigned', '>=', $monthStart);
                })->orWhere(function (Builder $query) use ($monthStart): void {
                    $query->where('status_karyawan', KaryawanStatus::Blacklist->value)
                        ->whereNotNull('tanggal_blacklist')
                        ->whereDate('tanggal_blacklist', '>=', $monthStart);
                });
            })
            ->orderBy('nip');

        $title = $includeAll
            ? 'Data Seluruh Karyawan'
            : 'Data Karyawan Mulai '.$monthStart->locale('id')->translatedFormat('F Y');
        $filename = 'Data_Karyawan_Khusus_'.now()->format('Ymd_His').'.xlsx';
        $path = $exporter->export(
            $query->lazy(500),
            $title,
            $filename,
        );

        return response()
            ->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * @return array{
     *     search: string,
     *     status: string,
     *     companyId: string,
     *     directorateId: string,
     *     departmentId: string,
     *     jabatanId: string,
     *     payrollMethod: string,
     *     perPage: int,
     *     sortField: string,
     *     sortDirection: string
     * }
     */
    private function filterState(Request $request): array
    {
        $perPage = $request->integer('perPage', 10);
        $sortField = (string) $request->query('sortField', 'nip');
        $sortDirection = strtolower((string) $request->query('sortDirection', 'desc'));

        return [
            'search' => trim((string) $request->query('search', '')),
            'status' => (string) $request->query('status', 'active'),
            'companyId' => (string) $request->query('companyId', ''),
            'directorateId' => (string) $request->query('directorateId', ''),
            'departmentId' => (string) $request->query('departmentId', ''),
            'jabatanId' => (string) $request->query('jabatanId', ''),
            'payrollMethod' => (string) $request->query('payrollMethod', ''),
            'perPage' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : 10,
            'sortField' => in_array($sortField, self::SORTABLE_FIELDS, true) ? $sortField : 'nip',
            'sortDirection' => in_array($sortDirection, ['asc', 'desc'], true) ? $sortDirection : 'desc',
        ];
    }

    /**
     * @param  array<string, string|int>  $filters
     */
    private function filteredQuery(array $filters): Builder
    {
        return Karyawan::query()
            ->with(['company:id,name', 'directorate:id,name', 'department:id,name', 'jabatan:id,name', 'jobGrade:id,grade,grade_name', 'etnis:id,name'])
            ->when($filters['search'] !== '', function (Builder $query) use ($filters): void {
                $search = $filters['search'];

                $query->where(function (Builder $query) use ($search): void {
                    $query->where('nama', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('nip', 'like', "%{$search}%");
                });
            })
            ->when($filters['status'] !== '', function (Builder $query) use ($filters): void {
                $statusValues = KaryawanStatus::valuesForFilter((string) $filters['status']);

                if ($statusValues !== []) {
                    $query->whereIn('status_karyawan', $statusValues);
                }
            })
            ->when($filters['companyId'] !== '', fn (Builder $query) => $query->where('company_id', $filters['companyId']))
            ->when($filters['directorateId'] !== '', fn (Builder $query) => $query->where('directorate_id', $filters['directorateId']))
            ->when($filters['departmentId'] !== '', fn (Builder $query) => $query->where('department_id', $filters['departmentId']))
            ->when($filters['jabatanId'] !== '', fn (Builder $query) => $query->where('jabatan_id', $filters['jabatanId']))
            ->when($filters['payrollMethod'] !== '', fn (Builder $query) => $query->where('metode_penggajian', $filters['payrollMethod']))
            ->orderBy((string) $filters['sortField'], (string) $filters['sortDirection'])
            ->when(
                $filters['sortField'] !== 'nip',
                fn (Builder $query) => $query->orderBy('nip'),
            );
    }

    private function whereIncomplete(Builder $query): Builder
    {
        return $query->where(function (Builder $query): void {
            foreach (self::REQUIRED_EMPLOYEE_FIELDS as $field) {
                $query->orWhereNull($field);
            }
        });
    }

    private function isIncomplete(Karyawan $karyawan): bool
    {
        foreach (self::REQUIRED_EMPLOYEE_FIELDS as $field) {
            if ($karyawan->{$field} === null || $karyawan->{$field} === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'companies' => $this->companyOptions(),
            'directorates' => $this->options(Directorate::class),
            'departments' => $this->options(Department::class),
            'jabatans' => $this->options(Jabatan::class),
            'etnis' => $this->options(Etnis::class),
            'jobGrades' => JobGrade::query()
                ->orderBy('id')
                ->get(['id', 'grade', 'grade_name'])
                ->map(fn (JobGrade $grade): array => [
                    'value' => $grade->id,
                    'label' => "{$grade->grade} - {$grade->grade_name}",
                ])
                ->all(),
            'statuses' => collect(KaryawanStatus::cases())
                ->map(fn (KaryawanStatus $status): array => [
                    'value' => $status->value,
                    'label' => $status->label(),
                ])
                ->all(),
            'genders' => $this->simpleOptions(['Laki-laki', 'Perempuan']),
            'maritalStatuses' => $this->simpleOptions(KaryawanOptions::MARITAL_STATUSES),
            'bloodTypes' => $this->simpleOptions(['A', 'B', 'AB', 'O']),
            'identityTypes' => $this->simpleOptions(['KTP', 'SIM', 'Paspor']),
            'religions' => $this->simpleOptions(KaryawanOptions::AGAMA),
            'educations' => $this->simpleOptions(KaryawanOptions::PENDIDIKAN),
            'banks' => $this->simpleOptions(KaryawanOptions::BANKS),
            'payrollMethods' => PayrollMethod::options(),
            'outsourceTypes' => collect(OutsourceType::cases())
                ->map(fn (OutsourceType $type): array => [
                    'value' => $type->value,
                    'label' => $type->label(),
                ])
                ->all(),
            'ptkp' => KaryawanOptions::options(KaryawanOptions::PTKP),
            'documents' => collect(config('payroll.employee_documents', []))
                ->map(fn (array $document, string $key): array => [
                    'key' => $key,
                    ...$document,
                ])
                ->values()
                ->all(),
            'documentUploadMaxMb' => round(
                (int) config('payroll.employee_document_upload.max_size_kb', 10240) / 1024,
            ),
        ];
    }

    /**
     * @param  class-string<Company|Department|Directorate|Etnis|Jabatan>  $modelClass
     * @return list<array{value: int, label: string}>
     */
    private function options(string $modelClass): array
    {
        return $modelClass::query()
            ->whereNotNull('name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($record): array => ['value' => $record->id, 'label' => $record->name])
            ->all();
    }

    /**
     * @param  class-string<Department|Directorate|Etnis|Jabatan>  $modelClass
     * @param  array<string, string|int>  $filters
     * @param  array<string, string>  $relationships
     * @return list<array{value: int, label: string}>
     */
    private function relatedOptions(
        string $modelClass,
        string $foreignKey,
        array $filters,
        array $relationships,
    ): array {
        $employeeIds = Karyawan::query()
            ->select($foreignKey)
            ->whereNotNull($foreignKey)
            ->when(
                $relationships !== [],
                function (Builder $query) use ($filters, $relationships): void {
                    foreach ($relationships as $column => $filterKey) {
                        $query->when(
                            $filters[$filterKey] !== '',
                            fn (Builder $query) => $query->where($column, $filters[$filterKey]),
                        );
                    }
                },
            );

        return $modelClass::query()
            ->whereIn('id', $employeeIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($record): array => ['value' => $record->id, 'label' => $record->name])
            ->all();
    }

    /**
     * @param  list<string>  $values
     * @return list<array{value: string, label: string}>
     */
    private function simpleOptions(array $values): array
    {
        return collect($values)
            ->map(fn (string $value): array => ['value' => $value, 'label' => $value])
            ->all();
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function companyOptions(): array
    {
        $company = $this->tenant->company();

        if ($company !== null) {
            return [['value' => $company->id, 'label' => $company->name]];
        }

        return $this->options(Company::class);
    }

    /**
     * @return array{files: list<array<string, mixed>>, error: string|null}
     */
    private function employeeDocuments(Karyawan $karyawan): array
    {
        try {
            return [
                'files' => $this->documents->listFor($karyawan),
                'error' => null,
            ];
        } catch (Throwable $exception) {
            report($exception);

            return [
                'files' => [],
                'error' => 'Dokumen karyawan belum dapat dibaca: '.$exception->getMessage(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalizedAttributes(array $attributes): array
    {
        foreach ([
            'email', 'hp', 'telepon', 'status_pernikahan', 'golongan_darah',
            'agama', 'jenis_identitas', 'no_identitas', 'alamat_identitas',
            'alamat_tinggal_sekarang', 'nama_bank', 'nomor_rekening', 'no_npwp', 'ptkp',
            'nama_contact_darurat', 'nama_contact_darurat_2', 'contact_darurat_1',
            'contact_darurat_2', 'hubungan_1', 'hubungan_2', 'jurusan', 'nama_kampus',
            'thr_period',
            'leave_supervisor_nip',
            'leave_manager_nip',
        ] as $field) {
            if (isset($attributes[$field]) && trim((string) $attributes[$field]) === '') {
                $attributes[$field] = null;
            }
        }

        foreach ([
            'gaji_pokok', 'gaji_tetap', 'gaji_overtime', 'gaji_shift_malam_satpam',
            'thr_amount', 'tunjangan_jabatan', 'tunjangan_bahasa', 'tunjangan_skill',
            'tunjangan_lembur_sabtu', 'tunjangan_lama_kerja', 'tunjangan_housing',
            'gaji_bpjs',
        ] as $field) {
            $attributes[$field] = karyawan_money_to_int($attributes[$field] ?? null);
        }

        return $attributes;
    }
}
