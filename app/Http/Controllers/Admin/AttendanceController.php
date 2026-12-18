<?php

namespace App\Http\Controllers\Admin;

use App\Enums\KaryawanStatus;
use App\Enums\PayrollMethod;
use App\Http\Controllers\Controller;
use App\Models\AttendanceImport;
use App\Models\AttendanceRecord;
use App\Models\Company;
use App\Models\Department;
use App\Models\Directorate;
use App\Models\Jabatan;
use App\Models\Karyawan;
use App\Models\PayrollAttendanceExemption;
use App\Models\SpecialWorkSchedule;
use App\Support\Attendance\AttendanceAnomalyScanner;
use App\Support\Attendance\AttendanceManualHoursSettings;
use App\Support\Attendance\AttendanceMonthlySummaryService;
use App\Support\Attendance\AttendancePolicySettings;
use App\Support\Attendance\AttendanceRecordEditor;
use App\Support\Attendance\AttendanceScheduleGuideData;
use App\Support\Attendance\LeaveEligibilityService;
use App\Support\Attendance\NationalHolidayResolver;
use App\Support\FrontendTableColumnSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class AttendanceController extends Controller
{
    /** @var array<string, list<int>> */
    private array $exemptEmployeeIdsByDate = [];

    public function __construct(
        private AttendancePolicySettings $attendancePolicySettings,
        private readonly FrontendTableColumnSettings $tableColumns,
        private readonly LeaveEligibilityService $leaveEligibility,
    ) {}

    private const SORT_COLUMNS = [
        'employee.nip' => 'employees.nip',
        'employee.name' => 'employees.nama',
        'status' => 'attendance_records.status',
        'schedule_profile' => 'attendance_records.schedule_profile',
        'first_in' => 'attendance_records.first_in',
        'first_out' => 'attendance_records.first_out',
        'second_in' => 'attendance_records.second_in',
        'second_out' => 'attendance_records.second_out',
        'overtime_in' => 'attendance_records.overtime_in',
        'overtime_out' => 'attendance_records.overtime_out',
        'effective_punch_count' => 'attendance_records.effective_punch_count',
        'late_minutes' => 'attendance_records.late_minutes',
        'worked_hours' => 'attendance_records.worked_hours',
        'overtime_hours' => 'attendance_records.overtime_hours',
        'night_shift_allowance' => 'attendance_records.night_shift_allowance',
        'holiday_worked_hours' => 'attendance_records.holiday_worked_hours',
        'holiday_overtime_hours' => 'attendance_records.holiday_overtime_hours',
        'notes' => 'attendance_records.notes',
        'has_missing_punch' => 'attendance_records.has_missing_punch',
        'monthly_review_count' => 'monthly_review_count',
        'employee.company' => 'employee_companies.name',
        'employee.directorate' => 'employee_directorates.name',
        'employee.department' => 'employee_departments.name',
        'employee.position' => 'employee_jabatans.name',
        'payroll_method' => 'employees.metode_penggajian',
        'expected_check_in' => 'attendance_records.expected_check_in',
        'expected_check_out' => 'attendance_records.expected_check_out',
        'early_leave_minutes' => 'attendance_records.early_leave_minutes',
    ];

    public function index(
        Request $request,
        NationalHolidayResolver $holidayResolver,
        AttendanceScheduleGuideData $scheduleGuideData,
        AttendanceManualHoursSettings $manualHoursSettings,
    ): Response {
        Gate::authorize('manage-payroll');

        $latestAttendanceDate = AttendanceRecord::query()->max('attendance_date')
            ?? now()->toDateString();
        $attendanceDate = $this->validAttendanceDate(
            (string) $request->query('date', $latestAttendanceDate),
        );
        $status = (string) $request->query('status', '');
        $shift = (string) $request->query('shift', '');
        $shift = in_array($shift, ['day', 'night'], true) ? $shift : '';
        $payrollMethod = PayrollMethod::fromLegacy(
            (string) $request->query('payroll_method', ''),
        )?->value ?? '';
        $companyId = (string) $request->query('company_id', '');
        $directorateId = (string) $request->query('directorate_id', '');
        $departmentId = (string) $request->query('department_id', '');
        $jabatanId = (string) $request->query('jabatan_id', '');
        $search = trim((string) $request->query('search', ''));
        $lateOnly = $request->boolean('late_only');
        $reviewOnly = $request->boolean('review_only');
        $notAttendingOnly = $request->boolean('not_attending_only');
        $sort = (string) $request->query('sort', 'has_missing_punch');
        $direction = strtolower((string) $request->query('direction', 'desc')) === 'asc'
            ? 'asc'
            : 'desc';
        $sort = array_key_exists($sort, self::SORT_COLUMNS) ? $sort : 'has_missing_punch';

        if ($reviewOnly) {
            $sort = 'employee.nip';
            $direction = 'asc';
        }

        if ($notAttendingOnly) {
            $sort = 'employee.nip';
            $direction = 'asc';
        }

        $requestedPerPage = $request->integer('perPage', 5);
        $perPage = in_array($requestedPerPage, [5, 10, 15, 25, 50, 100], true)
            ? $requestedPerPage
            : 5;
        $attendanceDateValue = CarbonImmutable::parse($attendanceDate);
        $nationalHoliday = $holidayResolver->findFor($attendanceDateValue);

        $records = $notAttendingOnly
            ? $this->notAttendingPaginator(
                $request,
                $attendanceDate,
                $companyId,
                $directorateId,
                $departmentId,
                $jabatanId,
                $payrollMethod,
                $search,
                $sort,
                $direction,
                $perPage,
            )
            : $this->filteredQuery(
                $attendanceDate,
                $status,
                $shift,
                $companyId,
                $directorateId,
                $departmentId,
                $jabatanId,
                $payrollMethod,
                $search,
                $lateOnly,
                $reviewOnly,
                $sort,
                $direction,
            )
                ->paginate($perPage)
                ->withQueryString()
                ->through(fn (AttendanceRecord $record): array => $this->attendanceRow($record));

        $recentImports = AttendanceImport::query()
            ->with('importedBy:id,name')
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn (AttendanceImport $import): array => [
                'id' => $import->id,
                'filename' => $import->original_filename,
                'attendance_date' => $import->attendance_date->toDateString(),
                'imported_at' => $import->created_at?->toISOString(),
                'imported_by' => $import->importedBy?->name,
                'processed_employee_count' => $import->processed_employee_count,
                'skipped_without_punch_count' => $import->skipped_without_punch_count,
                'unmatched_employee_count' => $import->unmatched_employee_count,
                'missing_punch_count' => $import->missing_punch_count,
                'review_required_count' => AttendanceRecord::query()
                    ->where('attendance_import_id', $import->id)
                    ->where('requires_review', true)
                    ->count(),
                'late_count' => $import->late_count,
                'unmatched_user_ids' => array_slice($import->unmatched_user_ids ?? [], 0, 10),
            ]);
        $specialWorkSchedules = SpecialWorkSchedule::query()
            ->with(['company:id,name', 'breaks'])
            ->orderByDesc('starts_on')
            ->orderBy('name')
            ->orderBy('schedule_profile')
            ->orderBy('shift')
            ->get()
            ->map(fn (SpecialWorkSchedule $schedule): array => [
                'id' => $schedule->id,
                'name' => $schedule->name,
                'starts_on' => $schedule->starts_on->toDateString(),
                'ends_on' => $schedule->ends_on->toDateString(),
                'scope' => $schedule->company?->name ?? 'Semua company',
                'profile' => $schedule->schedule_profile
                    ? (SpecialWorkSchedule::PROFILES[$schedule->schedule_profile] ?? $schedule->schedule_profile)
                    : 'Semua profile',
                'day_type' => $schedule->day_type
                    ? (SpecialWorkSchedule::DAY_TYPES[$schedule->day_type] ?? $schedule->day_type)
                    : 'Semua hari',
                'shift' => $schedule->shift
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
                ])->values()->all(),
                'notes' => $schedule->notes,
            ]);
        $directorateOptions = $this->directorateOptions($companyId);
        $departmentOptions = $this->departmentOptions($companyId, $directorateId);
        $jabatanOptions = $this->jabatanOptions($companyId, $directorateId, $departmentId);

        return Inertia::render('Attendance/Index', [
            'records' => $records,
            'manualHoursEnabled' => $manualHoursSettings->enabled(),
            'recentImports' => $recentImports,
            'specialWorkSchedules' => $specialWorkSchedules,
            'scheduleGuide' => [
                'filename' => AttendanceScheduleGuideController::TemplateFilename,
                'downloadAvailable' => AttendanceScheduleGuideController::templateAvailable(),
                'profiles' => $scheduleGuideData->profiles(),
                'requirements' => $scheduleGuideData->requirements(),
            ],
            'filters' => [
                'date' => $attendanceDate,
                'status' => $status,
                'shift' => $shift,
                'payrollMethod' => $payrollMethod,
                'companyId' => $companyId,
                'directorateId' => $directorateId,
                'departmentId' => $departmentId,
                'jabatanId' => $jabatanId,
                'search' => $search,
                'perPage' => $perPage,
                'lateOnly' => $lateOnly,
                'reviewOnly' => $reviewOnly,
                'notAttendingOnly' => $notAttendingOnly,
                'sort' => $sort,
                'direction' => $direction,
            ],
            'options' => [
                'statuses' => collect(AttendanceRecord::STATUSES)
                    ->map(fn (string $label, string $value): array => compact('value', 'label'))
                    ->values()
                    ->all(),
                'shifts' => [
                    ['value' => 'day', 'label' => 'Shift pagi'],
                    ['value' => 'night', 'label' => 'Shift malam'],
                ],
                'payrollMethods' => [
                    ['value' => PayrollMethod::Hourly->value, 'label' => 'Per Jam'],
                    ['value' => PayrollMethod::Monthly->value, 'label' => 'Per Bulan'],
                ],
                'companies' => Company::query()
                    ->whereNotNull('name')
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->map(fn (Company $company): array => [
                        'value' => $company->id,
                        'label' => $company->name,
                    ])
                    ->all(),
                'directorates' => $directorateOptions,
                'departments' => $departmentOptions,
                'jabatans' => $jabatanOptions,
            ],
            'extraColumns' => $this->tableColumns->visibleColumns('attendance'),
            'dateInfo' => [
                'isSunday' => $attendanceDateValue->isSunday(),
                'isHoliday' => $nationalHoliday !== null,
                'holidayName' => $nationalHoliday?->name,
            ],
            'stats' => [
                'present' => $this->dayQuery($attendanceDate)->whereIn('status', ['present', 'remote'])->count(),
                'late' => $this->dayQuery($attendanceDate)->where('status', 'late')->count(),
                'leave' => $this->dayQuery($attendanceDate)->whereIn('status', ['leave', 'sick', 'permission'])->count(),
                'overtimeHours' => round(
                    (float) $this->dayQuery($attendanceDate)->sum('overtime_hours')
                    + (float) $this->dayQuery($attendanceDate)->sum('holiday_overtime_hours'),
                    1,
                ),
                'incomplete' => $this->dayQuery($attendanceDate)->where('has_missing_punch', true)->count(),
                'notAttending' => $this->notAttendingCount($attendanceDate),
            ],
        ]);
    }

    public function detail(
        AttendanceRecord $attendance,
        AttendanceMonthlySummaryService $summary,
    ): JsonResponse {
        Gate::authorize('manage-payroll');

        $karyawan = Karyawan::query()
            ->with('company:id,name')
            ->findOrFail($attendance->karyawan_id);

        return response()->json(
            $summary->build($karyawan, $attendance->attendance_date->toImmutable()),
        );
    }

    public function store(
        Request $request,
        AttendanceRecordEditor $recordEditor,
    ): RedirectResponse {
        Gate::authorize('manage-payroll');

        $validated = $this->validateRecord($request);
        $employee = Karyawan::query()->findOrFail($validated['karyawan_id']);
        $record = $recordEditor->save(
            $employee,
            CarbonImmutable::parse($validated['attendance_date'])->startOfDay(),
            $validated['status'],
            $this->legacySlotTimes($validated),
            $request->user()->id,
        );
        $record->update(['notes' => $validated['notes'] ?? null]);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Absensi disimpan',
            'message' => 'Catatan absensi berhasil ditambahkan.',
        ]);
    }

    public function scanAnomalies(
        Request $request,
        AttendanceAnomalyScanner $scanner,
    ): JsonResponse {
        Gate::authorize('manage-payroll');

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'short_work_minutes' => ['nullable', 'integer', 'between:0,1440'],
            'long_work_minutes' => ['nullable', 'integer', 'between:0,1440'],
            'overtime_threshold_hours' => ['nullable', 'numeric', 'between:0,24'],
        ]);
        $startsOn = CarbonImmutable::parse($validated['start_date'])->startOfDay();
        $endsOn = CarbonImmutable::parse($validated['end_date'])->startOfDay();
        $rangeDays = (int) $startsOn->diffInDays($endsOn) + 1;
        $maxRangeDays = (int) config('attendance.anomaly_scan.max_range_days', 31);

        if ($rangeDays > $maxRangeDays) {
            throw ValidationException::withMessages([
                'end_date' => "Rentang scan maksimal {$maxRangeDays} hari.",
            ]);
        }

        $exemptEmployeeIds = PayrollAttendanceExemption::query()
            ->overlapping($startsOn->toDateString(), $endsOn->toDateString())
            ->pluck('karyawan_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        return response()->json($scanner->scan($startsOn, $endsOn, [
            'short_work_minutes' => (int) (
                $validated['short_work_minutes']
                ?? config('attendance.anomaly_scan.short_work_minutes', 60)
            ),
            'long_work_minutes' => (int) (
                $validated['long_work_minutes']
                ?? config('attendance.anomaly_scan.long_work_minutes', 120)
            ),
            'overtime_threshold_hours' => (float) (
                $validated['overtime_threshold_hours']
                ?? config('attendance.anomaly_scan.overtime_threshold_hours', 4)
            ),
            'excluded_employee_ids' => $exemptEmployeeIds,
        ]));
    }

    public function update(
        Request $request,
        AttendanceRecord $attendance,
        AttendanceRecordEditor $recordEditor,
    ): RedirectResponse {
        Gate::authorize('manage-payroll');

        if ($attendance->leave_request_id !== null) {
            return back()->withErrors([
                'attendance' => 'Attendance ini berasal dari pengajuan Cuti, Sakit, atau Izin. Ubah melalui menu Cuti & Izin.',
            ]);
        }

        $validated = $this->validateRecord($request, $attendance);
        $employee = Karyawan::query()->findOrFail($validated['karyawan_id']);
        $record = $recordEditor->save(
            $employee,
            CarbonImmutable::parse($validated['attendance_date'])->startOfDay(),
            $validated['status'],
            $this->legacySlotTimes($validated),
            $request->user()->id,
            $attendance,
        );
        $record->update(['notes' => $validated['notes'] ?? null]);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Absensi diperbarui',
            'message' => 'Perubahan absensi berhasil disimpan.',
        ]);
    }

    public function destroy(AttendanceRecord $attendance): RedirectResponse
    {
        Gate::authorize('manage-payroll');

        if ($attendance->leave_request_id !== null) {
            return back()->withErrors([
                'attendance' => 'Attendance ini berasal dari pengajuan Cuti, Sakit, atau Izin. Hapus melalui menu Cuti & Izin.',
            ]);
        }

        $attendance->delete();

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Absensi dihapus',
            'message' => 'Catatan absensi berhasil dihapus.',
        ]);
    }

    public function destroyReview(
        Request $request,
        AttendanceRecord $attendance,
    ): RedirectResponse {
        Gate::authorize('manage-payroll');

        if (
            ! $attendance->requires_review
            && $attendance->review_resolved_at === null
            && $attendance->review_resolved_by === null
        ) {
            return back()->with('toast', [
                'type' => 'info',
                'title' => 'Review tidak ditemukan',
                'message' => 'Attendance ini tidak memiliki status atau riwayat review.',
            ]);
        }

        $attendance->loadMissing('karyawan:id,nama');
        $attendance->update([
            'requires_review' => false,
            'review_resolved_at' => null,
            'review_resolved_by' => null,
            'review_resolution_note' => null,
        ]);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Review dihapus',
            'message' => "Status review attendance {$attendance->karyawan->nama} berhasil dihapus tanpa ditandai sudah benar.",
        ]);
    }

    public function resolveReview(
        Request $request,
        AttendanceRecord $attendance,
    ): RedirectResponse {
        Gate::authorize('manage-payroll');

        if (! $attendance->requires_review) {
            return back()->with('toast', [
                'type' => 'info',
                'title' => 'Review sudah selesai',
                'message' => 'Attendance ini tidak memiliki status review aktif.',
            ]);
        }

        $attendance->loadMissing('karyawan:id,nama');
        $attendance->update([
            'requires_review' => false,
            'review_resolved_at' => now(),
            'review_resolved_by' => $request->user()->id,
            'review_resolution_note' => 'Data ditandai sudah benar oleh admin.',
        ]);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Review diselesaikan',
            'message' => "Data attendance {$attendance->karyawan->nama} ditandai sudah benar tanpa mengubah punch.",
        ]);
    }

    public function destroyDay(Request $request): RedirectResponse
    {
        Gate::authorize('manage-payroll');

        $validated = $request->validate([
            'attendance_date' => ['required', 'date'],
        ]);
        $records = $this->dayQuery($validated['attendance_date'])
            ->with('karyawan')
            ->get();

        if ($records->contains(fn (AttendanceRecord $record): bool => $record->leave_request_id !== null)) {
            return back()->withErrors([
                'attendance_date' => 'Tanggal ini memiliki attendance dari pengajuan Cuti, Sakit, atau Izin. Hapus pengajuannya terlebih dahulu.',
            ]);
        }

        $records->each->delete();
        $deletedCount = $records->count();

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Attendance harian dihapus',
            'message' => $deletedCount.' catatan attendance berhasil dihapus.',
        ]);
    }

    public function updateInline(
        Request $request,
        AttendanceRecordEditor $recordEditor,
    ): RedirectResponse {
        Gate::authorize('manage-payroll');

        $validated = $request->validate([
            'karyawan_id' => ['required', 'integer', 'exists:karyawans,id'],
            'attendance_date' => ['required', 'date'],
            'status' => ['required', Rule::in(array_keys(AttendanceRecord::STATUSES))],
            'first_in' => ['nullable', 'date_format:H:i'],
            'first_out' => ['nullable', 'date_format:H:i'],
            'second_in' => ['nullable', 'date_format:H:i'],
            'second_out' => ['nullable', 'date_format:H:i'],
            'overtime_in' => ['nullable', 'date_format:H:i'],
            'overtime_out' => ['nullable', 'date_format:H:i'],
        ]);
        $employee = Karyawan::query()
            ->with([
                'company:id,name',
                'directorate:id,name',
                'department:id,name',
                'jabatan:id,name',
            ])
            ->findOrFail($validated['karyawan_id']);
        $attendanceDate = CarbonImmutable::parse($validated['attendance_date'])->startOfDay();
        $this->leaveEligibility->assertAttendanceStatusEligible(
            $employee,
            $validated['status'],
            $attendanceDate,
        );
        $existingRecord = AttendanceRecord::query()
            ->where('karyawan_id', $employee->id)
            ->whereDate('attendance_date', $validated['attendance_date'])
            ->first();

        if ($existingRecord?->leave_request_id !== null) {
            return back()->withErrors([
                'attendance' => 'Attendance ini berasal dari pengajuan Cuti, Sakit, atau Izin. Ubah melalui menu Cuti & Izin.',
            ]);
        }

        $recordEditor->save(
            $employee,
            $attendanceDate,
            $validated['status'],
            $validated,
            $request->user()->id,
            $existingRecord,
        );

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Attendance diperbarui',
            'message' => "Attendance {$employee->nama} berhasil dihitung ulang.",
        ]);
    }

    public function updateManualHours(
        Request $request,
        AttendanceRecord $attendance,
        AttendanceManualHoursSettings $manualHoursSettings,
        AttendanceRecordEditor $recordEditor,
    ): RedirectResponse {
        Gate::authorize('manage-payroll');
        abort_unless($manualHoursSettings->enabled(), 403);

        if ($attendance->leave_request_id !== null) {
            return back()->withErrors([
                'attendance' => 'Attendance ini berasal dari pengajuan Cuti, Sakit, atau Izin. Ubah melalui menu Cuti & Izin.',
            ]);
        }

        $validated = $request->validate([
            'worked_hours' => ['required', 'numeric', 'min:0', 'max:24'],
            'overtime_hours' => ['required', 'numeric', 'min:0', 'max:24'],
            'holiday_worked_hours' => ['required', 'numeric', 'min:0', 'max:24'],
            'holiday_overtime_hours' => ['required', 'numeric', 'min:0', 'max:24'],
            'night_shift_allowance' => ['required', 'numeric', 'min:0', 'max:24'],
        ]);

        $attendance = $recordEditor->recalculate(
            $attendance,
            $request->user()->id,
            persist: false,
        );
        $attendance->update([
            'worked_hours' => round((float) $validated['worked_hours'], 1),
            'overtime_hours' => round((float) $validated['overtime_hours'], 1),
            'holiday_worked_hours' => round((float) $validated['holiday_worked_hours'], 1),
            'holiday_overtime_hours' => round((float) $validated['holiday_overtime_hours'], 1),
            'night_shift_allowance' => round((float) $validated['night_shift_allowance'], 1),
            'recorded_by' => $request->user()->id,
        ]);

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Jam attendance diperbarui',
            'message' => 'Jam kerja, lembur, libur, lembur libur, dan shift malam berhasil disimpan manual.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function attendanceRow(AttendanceRecord $record): array
    {
        $payrollMethod = $record->karyawan?->metode_penggajian;
        $row = [
            'id' => $record->id,
            'has_attendance' => true,
            'manual_hours_editable' => $record->leave_request_id === null,
            'attendance_date' => $record->attendance_date->toDateString(),
            'status' => $record->status,
            'status_label' => AttendanceRecord::STATUSES[$record->status] ?? $record->status,
            'payroll_method' => $payrollMethod?->value,
            'payroll_method_label' => $this->payrollMethodLabel($payrollMethod),
            'first_in' => $this->shortTime($record->first_in),
            'first_out' => $this->shortTime($record->first_out),
            'first_out_day_offset' => $record->first_out_day_offset,
            'second_in' => $this->shortTime($record->second_in),
            'second_out' => $this->shortTime($record->second_out),
            'overtime_in' => $this->shortTime($record->overtime_in),
            'overtime_out' => $this->shortTime($record->overtime_out),
            'second_in_day_offset' => $record->second_in_day_offset,
            'second_out_day_offset' => $record->second_out_day_offset,
            'overtime_in_day_offset' => $record->overtime_in_day_offset,
            'overtime_out_day_offset' => $record->overtime_out_day_offset,
            'last_out' => $this->shortTime(
                $record->overtime_out ?? $record->second_out ?? $record->first_out,
            ),
            'last_out_day_offset' => $record->last_out_day_offset,
            'clock_slots' => $this->clockSlots($record),
            'worked_hours' => (float) $record->worked_hours,
            'overtime_hours' => (float) $record->overtime_hours,
            'night_shift_allowance' => (float) $record->night_shift_allowance,
            'holiday_worked_hours' => (float) $record->holiday_worked_hours,
            'holiday_overtime_hours' => (float) $record->holiday_overtime_hours,
            'is_holiday_pay' => $record->is_holiday_pay,
            'calendar_override_id' => $record->calendar_override_id,
            'calendar_override_name' => $record->calendarOverride?->name,
            'shift' => $record->shift,
            'shift_label' => match ($record->shift) {
                'day' => 'Shift pagi',
                'night' => 'Shift malam',
                default => null,
            },
            'schedule_profile' => $record->schedule_profile,
            'schedule_label' => match ($record->schedule_profile) {
                'general' => 'Produksi / Umum',
                'security' => 'Security',
                'qc_aging' => 'QC Aging',
                default => null,
            },
            'expected_check_in' => $this->shortTime($record->expected_check_in),
            'expected_check_out' => $this->shortTime($record->expected_check_out),
            'raw_punch_count' => $record->raw_punch_count,
            'effective_punch_count' => $record->effective_punch_count,
            'duplicate_punch_count' => $record->duplicate_punch_count,
            'ignored_punch_count' => $record->ignored_punch_count,
            'late_minutes' => $record->late_minutes,
            'late_penalty_hours' => $record->late_penalty_hours,
            'late_fields' => $this->latePunchFields($record),
            'early_leave_minutes' => $record->early_leave_minutes,
            'has_missing_punch' => $record->has_missing_punch,
            'has_duplicate_punch' => $record->has_duplicate_punch,
            'requires_review' => $record->requires_review,
            'comparison_notes' => $record->comparison_notes,
            'review_resolved_at' => $record->review_resolved_at?->toISOString(),
            'review_resolved_by' => $record->reviewResolvedBy?->name,
            'review_resolution_note' => $record->review_resolution_note,
            'monthly_review_count' => (int) ($record->monthly_review_count ?? 0),
            'review_penalty_hours' => max(
                0,
                (int) ($record->monthly_review_count ?? 0) - 3,
            ),
            'notes' => $record->notes,
            'employee' => [
                'id' => $record->karyawan->id,
                'name' => $record->karyawan->nama,
                'nip' => $record->karyawan->nip,
                'hp' => $record->karyawan->hp,
                'company' => $record->karyawan->company?->name,
                'directorate' => $record->karyawan->directorate?->name,
                'department' => $record->karyawan->department?->name,
                'position' => $record->karyawan->jabatan?->name,
            ],
        ];
        $row['extra_values'] = $this->tableColumns->extraValues($row, 'attendance');

        return $row;
    }

    private function filteredQuery(
        string $attendanceDate,
        string $status,
        string $shift,
        string $companyId,
        string $directorateId,
        string $departmentId,
        string $jabatanId,
        string $payrollMethod,
        string $search,
        bool $lateOnly,
        bool $reviewOnly,
        string $sort,
        string $direction,
    ): Builder {
        $monthStart = CarbonImmutable::parse($attendanceDate)->startOfMonth()->toDateString();
        $monthEnd = CarbonImmutable::parse($attendanceDate)->endOfMonth()->toDateString();
        $monthlyReviewCount = AttendanceRecord::query()
            ->from('attendance_records as monthly_reviews')
            ->selectRaw('COUNT(*)')
            ->whereColumn('monthly_reviews.karyawan_id', 'attendance_records.karyawan_id')
            ->where(function (Builder $query): void {
                $query->where('monthly_reviews.requires_review', true)
                    ->orWhereNotNull('monthly_reviews.review_resolved_at');
            })
            ->whereBetween('monthly_reviews.attendance_date', [$monthStart, $monthEnd]);

        return $this->dayQuery($attendanceDate)
            ->leftJoin('karyawans as employees', 'employees.id', '=', 'attendance_records.karyawan_id')
            ->leftJoin('companies as employee_companies', 'employee_companies.id', '=', 'employees.company_id')
            ->leftJoin('directorates as employee_directorates', 'employee_directorates.id', '=', 'employees.directorate_id')
            ->leftJoin('departments as employee_departments', 'employee_departments.id', '=', 'employees.department_id')
            ->leftJoin('jabatans as employee_jabatans', 'employee_jabatans.id', '=', 'employees.jabatan_id')
            ->select('attendance_records.*')
            ->selectSub($monthlyReviewCount, 'monthly_review_count')
            ->with([
                'karyawan:id,nip,nama,hp,company_id,directorate_id,department_id,jabatan_id,metode_penggajian',
                'karyawan.company:id,name',
                'karyawan.directorate:id,name',
                'karyawan.department:id,name',
                'karyawan.jabatan:id,name',
                'calendarOverride:id,name',
                'reviewResolvedBy:id,name',
            ])
            ->when($status !== '', fn (Builder $query) => $query->where('attendance_records.status', $status))
            ->when($shift !== '', fn (Builder $query) => $query->where('attendance_records.shift', $shift))
            ->when($lateOnly, fn (Builder $query) => $query->where('attendance_records.late_minutes', '>', 3))
            ->when($reviewOnly, function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->where('attendance_records.requires_review', true)
                        ->orWhereNotNull('attendance_records.review_resolved_at');
                });
            })
            ->when($companyId !== '', fn (Builder $query) => $query->where('employees.company_id', $companyId))
            ->when($directorateId !== '', fn (Builder $query) => $query->where('employees.directorate_id', $directorateId))
            ->when($departmentId !== '', fn (Builder $query) => $query->where('employees.department_id', $departmentId))
            ->when($jabatanId !== '', fn (Builder $query) => $query->where('employees.jabatan_id', $jabatanId))
            ->when($payrollMethod !== '', fn (Builder $query) => $query->where('employees.metode_penggajian', $payrollMethod))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('employees.nama', 'like', "%{$search}%")
                        ->orWhere('employees.nip', 'like', "%{$search}%");
                });
            })
            ->when(
                $sort !== 'has_missing_punch',
                fn (Builder $query) => $query->orderBy(self::SORT_COLUMNS[$sort], $direction),
            )
            ->orderByRaw('CASE WHEN attendance_records.requires_review = 1 THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN attendance_records.requires_review = 1 THEN employees.nip END ASC')
            ->when(
                $sort === 'has_missing_punch',
                fn (Builder $query) => $query->orderBy(self::SORT_COLUMNS[$sort], $direction),
            )
            ->orderBy('attendance_records.id');
    }

    private function notAttendingPaginator(
        Request $request,
        string $attendanceDate,
        string $companyId,
        string $directorateId,
        string $departmentId,
        string $jabatanId,
        string $payrollMethod,
        string $search,
        string $sort,
        string $direction,
        int $perPage,
    ): LengthAwarePaginator {
        $exemptEmployeeIds = $this->exemptEmployeeIdsOn($attendanceDate);
        $employeeFilters = function (Builder $query) use (
            $attendanceDate,
            $exemptEmployeeIds,
            $companyId,
            $directorateId,
            $departmentId,
            $jabatanId,
            $payrollMethod,
            $search,
        ): void {
            $query
                ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
                ->where(function (Builder $query) use ($attendanceDate): void {
                    $query->whereNull('tanggal_bergabung')
                        ->orWhereDate('tanggal_bergabung', '<=', $attendanceDate);
                })
                ->when(
                    $exemptEmployeeIds !== [],
                    fn (Builder $query) => $query->whereNotIn('id', $exemptEmployeeIds),
                )
                ->when($companyId !== '', fn (Builder $query) => $query->where('company_id', $companyId))
                ->when($directorateId !== '', fn (Builder $query) => $query->where('directorate_id', $directorateId))
                ->when($departmentId !== '', fn (Builder $query) => $query->where('department_id', $departmentId))
                ->when($jabatanId !== '', fn (Builder $query) => $query->where('jabatan_id', $jabatanId))
                ->when($payrollMethod !== '', fn (Builder $query) => $query->where('metode_penggajian', $payrollMethod))
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        $query->where('nama', 'like', "%{$search}%")
                            ->orWhere('nip', 'like', "%{$search}%");
                    });
                });
        };

        $attendanceRows = $this->dayQuery($attendanceDate)
            ->whereIn('status', ['leave', 'sick', 'permission', 'absent'])
            ->whereHas('karyawan', $employeeFilters)
            ->with([
                'karyawan:id,nip,nama,hp,company_id,directorate_id,department_id,jabatan_id,metode_penggajian',
                'karyawan.company:id,name',
                'karyawan.directorate:id,name',
                'karyawan.department:id,name',
                'karyawan.jabatan:id,name',
                'calendarOverride:id,name',
                'reviewResolvedBy:id,name',
            ])
            ->get()
            ->map(fn (AttendanceRecord $record): array => $this->attendanceRow($record));
        $withoutRecords = Karyawan::query()
            ->where($employeeFilters)
            ->whereDoesntHave('attendanceRecords', function (Builder $query) use ($attendanceDate): void {
                $query->where('attendance_date', $attendanceDate);
            })
            ->with([
                'company:id,name',
                'directorate:id,name',
                'department:id,name',
                'jabatan:id,name',
            ])
            ->get()
            ->map(fn (Karyawan $employee): array => $this->notRecordedRow($employee, $attendanceDate));
        $rows = $attendanceRows
            ->concat($withoutRecords)
            ->sort(function (array $left, array $right) use ($sort, $direction): int {
                $leftValue = data_get($left, $sort);
                $rightValue = data_get($right, $sort);
                $comparison = is_numeric($leftValue) && is_numeric($rightValue)
                    ? ((float) $leftValue <=> (float) $rightValue)
                    : strnatcasecmp((string) $leftValue, (string) $rightValue);

                if ($comparison === 0) {
                    $comparison = strnatcasecmp(
                        (string) data_get($left, 'employee.nip'),
                        (string) data_get($right, 'employee.nip'),
                    );
                }

                return $direction === 'desc' ? -$comparison : $comparison;
            })
            ->values();
        $page = max(1, $request->integer('page', 1));

        return new LengthAwarePaginator(
            $rows->forPage($page, $perPage)->all(),
            $rows->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function notRecordedRow(Karyawan $employee, string $attendanceDate): array
    {
        $payrollMethod = $employee->metode_penggajian;
        $row = [
            'id' => null,
            'has_attendance' => false,
            'manual_hours_editable' => false,
            'attendance_date' => $attendanceDate,
            'status' => 'absent',
            'status_label' => 'Tanpa record',
            'payroll_method' => $payrollMethod?->value,
            'payroll_method_label' => $this->payrollMethodLabel($payrollMethod),
            'first_in' => null,
            'first_out' => null,
            'first_out_day_offset' => 0,
            'second_in' => null,
            'second_out' => null,
            'overtime_in' => null,
            'overtime_out' => null,
            'second_in_day_offset' => 0,
            'second_out_day_offset' => 0,
            'overtime_in_day_offset' => 0,
            'overtime_out_day_offset' => 0,
            'last_out' => null,
            'last_out_day_offset' => 0,
            'clock_slots' => [],
            'worked_hours' => 0.0,
            'overtime_hours' => 0.0,
            'night_shift_allowance' => 0.0,
            'holiday_worked_hours' => 0.0,
            'holiday_overtime_hours' => 0.0,
            'is_holiday_pay' => false,
            'calendar_override_id' => null,
            'calendar_override_name' => null,
            'shift' => null,
            'shift_label' => null,
            'schedule_profile' => null,
            'schedule_label' => null,
            'expected_check_in' => null,
            'expected_check_out' => null,
            'raw_punch_count' => 0,
            'effective_punch_count' => 0,
            'duplicate_punch_count' => 0,
            'ignored_punch_count' => 0,
            'late_minutes' => 0,
            'late_penalty_hours' => null,
            'late_fields' => [],
            'early_leave_minutes' => 0,
            'has_missing_punch' => true,
            'has_duplicate_punch' => false,
            'requires_review' => false,
            'comparison_notes' => null,
            'review_resolved_at' => null,
            'review_resolved_by' => null,
            'review_resolution_note' => null,
            'monthly_review_count' => 0,
            'review_penalty_hours' => 0,
            'notes' => null,
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->nama,
                'nip' => $employee->nip,
                'hp' => $employee->hp,
                'company' => $employee->company?->name,
                'directorate' => $employee->directorate?->name,
                'department' => $employee->department?->name,
                'position' => $employee->jabatan?->name,
            ],
        ];
        $row['extra_values'] = $this->tableColumns->extraValues($row, 'attendance');

        return $row;
    }

    private function notAttendingCount(string $attendanceDate): int
    {
        $exemptEmployeeIds = $this->exemptEmployeeIdsOn($attendanceDate);
        $records = $this->dayQuery($attendanceDate)
            ->whereIn('status', ['leave', 'sick', 'permission', 'absent'])
            ->count();
        $withoutRecords = Karyawan::query()
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->where(function (Builder $query) use ($attendanceDate): void {
                $query->whereNull('tanggal_bergabung')
                    ->orWhereDate('tanggal_bergabung', '<=', $attendanceDate);
            })
            ->when(
                $exemptEmployeeIds !== [],
                fn (Builder $query) => $query->whereNotIn('id', $exemptEmployeeIds),
            )
            ->whereDoesntHave('attendanceRecords', function (Builder $query) use ($attendanceDate): void {
                $query->where('attendance_date', $attendanceDate);
            })
            ->count();

        return $records + $withoutRecords;
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function directorateOptions(string $companyId): array
    {
        $employeeDirectorates = Karyawan::query()
            ->select('directorate_id')
            ->whereNotNull('directorate_id')
            ->when($companyId !== '', fn (Builder $query) => $query->where('company_id', $companyId));

        return Directorate::query()
            ->whereIn('id', $employeeDirectorates)
            ->whereNotNull('name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Directorate $directorate): array => [
                'value' => $directorate->id,
                'label' => $directorate->name,
            ])
            ->all();
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function departmentOptions(string $companyId, string $directorateId): array
    {
        $employeeDepartments = Karyawan::query()
            ->select('department_id')
            ->whereNotNull('department_id')
            ->when($companyId !== '', fn (Builder $query) => $query->where('company_id', $companyId))
            ->when($directorateId !== '', fn (Builder $query) => $query->where('directorate_id', $directorateId));

        return Department::query()
            ->whereIn('id', $employeeDepartments)
            ->whereNotNull('name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Department $department): array => [
                'value' => $department->id,
                'label' => $department->name,
            ])
            ->all();
    }

    /**
     * @return list<array{value: int, label: string}>
     */
    private function jabatanOptions(
        string $companyId,
        string $directorateId,
        string $departmentId,
    ): array {
        $employeePositions = Karyawan::query()
            ->select('jabatan_id')
            ->whereNotNull('jabatan_id')
            ->when($companyId !== '', fn (Builder $query) => $query->where('company_id', $companyId))
            ->when($directorateId !== '', fn (Builder $query) => $query->where('directorate_id', $directorateId))
            ->when($departmentId !== '', fn (Builder $query) => $query->where('department_id', $departmentId));

        return Jabatan::query()
            ->whereIn('id', $employeePositions)
            ->whereNotNull('name')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Jabatan $jabatan): array => [
                'value' => $jabatan->id,
                'label' => $jabatan->name,
            ])
            ->all();
    }

    private function dayQuery(string $attendanceDate): Builder
    {
        $exemptEmployeeIds = $this->exemptEmployeeIdsOn($attendanceDate);

        return AttendanceRecord::query()
            ->where('attendance_date', $attendanceDate)
            ->when(
                $exemptEmployeeIds !== [],
                fn (Builder $query) => $query->whereNotIn('karyawan_id', $exemptEmployeeIds),
            );
    }

    /**
     * @return list<int>
     */
    private function exemptEmployeeIdsOn(string $attendanceDate): array
    {
        if (! array_key_exists($attendanceDate, $this->exemptEmployeeIdsByDate)) {
            $this->exemptEmployeeIdsByDate[$attendanceDate] = PayrollAttendanceExemption::query()
                ->activeOn($attendanceDate)
                ->pluck('karyawan_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        return $this->exemptEmployeeIdsByDate[$attendanceDate];
    }

    private function validAttendanceDate(string $date): string
    {
        try {
            return CarbonImmutable::parse($date)->toDateString();
        } catch (Throwable) {
            return now()->toDateString();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validateRecord(Request $request, ?AttendanceRecord $attendance = null): array
    {
        $validated = $request->validate([
            'karyawan_id' => [
                'required',
                'integer',
                'exists:karyawans,id',
                Rule::unique('attendance_records')
                    ->where('attendance_date', $request->input('attendance_date'))
                    ->ignore($attendance?->id),
            ],
            'attendance_date' => ['required', 'date'],
            'status' => ['required', Rule::in(array_keys(AttendanceRecord::STATUSES))],
            'first_in' => ['nullable', 'date_format:H:i'],
            'first_out' => ['nullable', 'date_format:H:i'],
            'second_in' => ['nullable', 'date_format:H:i'],
            'second_out' => ['nullable', 'date_format:H:i'],
            'overtime_in' => ['nullable', 'date_format:H:i'],
            'overtime_out' => ['nullable', 'date_format:H:i'],
            'overtime_hours' => ['nullable', 'numeric', 'min:0', 'max:24'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $employee = Karyawan::query()->findOrFail($validated['karyawan_id']);
        $this->leaveEligibility->assertAttendanceStatusEligible(
            $employee,
            $validated['status'],
            CarbonImmutable::parse($validated['attendance_date'])->startOfDay(),
        );

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, string|null>
     */
    private function legacySlotTimes(array $validated): array
    {
        $slots = [
            'first_in' => $validated['first_in'] ?? null,
            'first_out' => $validated['first_out'] ?? null,
            'second_in' => $validated['second_in'] ?? null,
            'second_out' => $validated['second_out'] ?? null,
            'overtime_in' => $validated['overtime_in'] ?? null,
            'overtime_out' => $validated['overtime_out'] ?? null,
        ];

        if (
            $slots['second_in'] === null
            && $slots['second_out'] === null
            && $slots['overtime_in'] === null
            && $slots['overtime_out'] === null
            && $slots['first_out'] !== null
        ) {
            $slots['second_out'] = $slots['first_out'];
            $slots['first_out'] = null;
        }

        return $slots;
    }

    private function shortTime(?string $time): ?string
    {
        return $time ? substr($time, 0, 5) : null;
    }

    /**
     * @return list<string>
     */
    private function latePunchFields(AttendanceRecord $record): array
    {
        $notes = (string) $record->comparison_notes;
        $fields = [];
        $firstInMinutes = $this->timeInMinutes($record->first_in);
        $expectedCheckInMinutes = $this->timeInMinutes($record->expected_check_in);
        $toleranceMinutes = $this->attendancePolicySettings->toleranceMinutes();

        if (
            preg_match('/Terlambat masuk \d+ menit\./iu', $notes) === 1
            || (
                $firstInMinutes !== null
                && $expectedCheckInMinutes !== null
                && $firstInMinutes - $expectedCheckInMinutes > $toleranceMinutes
            )
        ) {
            $fields[] = 'first_in';
        }

        if (preg_match('/Keluar istirahat \d+ menit lebih awal\./iu', $notes) === 1) {
            $fields[] = 'first_out';
        }

        if (
            str_contains($notes, 'Terlambat masuk istirahat')
            || str_contains($notes, 'Terlambat second in')
        ) {
            $fields[] = 'second_in';
        }

        if (
            preg_match('/Checkout \d+ menit lebih awal\./iu', $notes) === 1
            || $this->secondOutIsEarly($record)
        ) {
            $fields[] = 'second_out';
        }

        return array_values(array_unique($fields));
    }

    private function secondOutIsEarly(AttendanceRecord $record): bool
    {
        $actualOut = $this->timeInMinutes($record->second_out);

        if ($actualOut === null) {
            return false;
        }

        $actualOffsetMinutes = ((int) ($record->second_out_day_offset ?? 0)) * 1440;
        $actualMinutes = $actualOut + $actualOffsetMinutes;

        if ($record->schedule_profile === 'qc_aging') {
            $cutoffMinutes = $record->shift === 'night' ? 23 * 60 : 16 * 60;

            return $actualMinutes < $cutoffMinutes;
        }

        $expectedOut = $this->timeInMinutes($record->expected_check_out);

        if ($expectedOut === null) {
            return false;
        }

        $expectedOffsetMinutes = $record->shift === 'night' ? 1440 : 0;

        return $actualMinutes
            < ($expectedOut + $expectedOffsetMinutes);
    }

    private function timeInMinutes(?string $time): ?int
    {
        if ($time === null || ! preg_match('/^(\d{1,2}):(\d{2})/', $time, $matches)) {
            return null;
        }

        return ((int) $matches[1] * 60) + (int) $matches[2];
    }

    private function payrollMethodLabel(?PayrollMethod $method): string
    {
        return match ($method) {
            PayrollMethod::Hourly => 'Per Jam',
            PayrollMethod::Monthly => 'Per Bulan',
            default => '-',
        };
    }

    /**
     * @return list<array{label: string, time: string, day_offset: int}>
     */
    private function clockSlots(AttendanceRecord $record): array
    {
        $slots = [
            ['label' => 'Masuk 1', 'time' => $this->shortTime($record->first_in), 'day_offset' => 0],
            ['label' => 'Keluar 1', 'time' => $this->shortTime($record->first_out), 'day_offset' => $record->first_out_day_offset],
            ['label' => 'Masuk 2', 'time' => $this->shortTime($record->second_in), 'day_offset' => $record->second_in_day_offset],
            ['label' => 'Keluar 2', 'time' => $this->shortTime($record->second_out), 'day_offset' => $record->second_out_day_offset],
            ['label' => 'Masuk OT', 'time' => $this->shortTime($record->overtime_in), 'day_offset' => $record->overtime_in_day_offset],
            ['label' => 'Keluar OT', 'time' => $this->shortTime($record->overtime_out), 'day_offset' => $record->overtime_out_day_offset],
        ];

        return array_values(array_filter(
            $slots,
            fn (array $slot): bool => $slot['time'] !== null,
        ));
    }
}
