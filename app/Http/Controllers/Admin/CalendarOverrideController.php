<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CalendarOverride;
use App\Models\Company;
use App\Models\SpecialWorkSchedule;
use App\Support\Attendance\AttendanceCalendarRecalculator;
use App\Support\Attendance\CalendarOverrideWorkSchedulePreview;
use App\Support\Attendance\CalendarOverrideWorkScheduleSynchronizer;
use App\Support\CalendarSync\CalendarOverrideSyncService;
use App\Support\CalendarSync\CalendarTenantConnectionRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CalendarOverrideController extends Controller
{
    public function store(
        Request $request,
        AttendanceCalendarRecalculator $calendarRecalculator,
        CalendarOverrideWorkScheduleSynchronizer $workScheduleSynchronizer,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $validated = $this->validatedStoreData($request);
        $companyIds = $validated['company_ids'];
        $isGlobal = $companyIds === [];
        if ($isGlobal) {
            $validated['directorate_id'] = null;
            $validated['department_id'] = null;
        }
        [$workHoursEnabled, $workScheduleOverrides] = $this->extractWorkScheduleOverrides(
            $validated,
            $companyIds,
            $isGlobal,
        );
        unset(
            $validated['company_ids'],
            $validated['override_work_hours'],
            $validated['work_schedule_overrides'],
        );
        $calendarDate = CarbonImmutable::parse($validated['calendar_date']);
        $recalculatedCount = 0;

        DB::transaction(function () use (
            $companyIds,
            $isGlobal,
            $validated,
            $workHoursEnabled,
            $workScheduleOverrides,
            $calendarDate,
            $request,
            $calendarRecalculator,
            $workScheduleSynchronizer,
            &$recalculatedCount,
        ): void {
            if ($isGlobal) {
                $calendarOverride = CalendarOverride::query()->updateOrCreate(
                    [
                        'company_id' => null,
                        'directorate_id' => null,
                        'department_id' => null,
                        'calendar_date' => $validated['calendar_date'],
                    ],
                    $validated,
                );
                $workScheduleSynchronizer->sync(
                    $calendarOverride,
                    $workHoursEnabled ? $workScheduleOverrides : [],
                );
            } else {
                foreach ($companyIds as $companyId) {
                    $companyId = (int) $companyId;
                    $calendarOverride = CalendarOverride::query()->updateOrCreate(
                        [
                            'company_id' => $companyId,
                            'directorate_id' => $validated['directorate_id'] ?? null,
                            'department_id' => $validated['department_id'] ?? null,
                            'calendar_date' => $validated['calendar_date'],
                        ],
                        $validated,
                    );
                    $workScheduleSynchronizer->sync(
                        $calendarOverride,
                        $workHoursEnabled
                            ? array_values(array_filter(
                                $workScheduleOverrides,
                                fn (array $row): bool => $row['company_id'] === $companyId,
                            ))
                            : [],
                    );
                }
            }

            $recalculatedCount = $calendarRecalculator->recalculateDateRange(
                $calendarDate,
                $calendarDate,
                $isGlobal ? null : $companyIds,
                $request->user()->id,
            );
        });

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Pengecualian kalender ditambahkan',
            'message' => ($isGlobal ? 'Aturan global untuk semua company' : count($companyIds).' company')
                .' berhasil diperbarui kalendernya. '
                .$recalculatedCount.' attendance dihitung ulang.',
        ]);
    }

    public function update(
        Request $request,
        CalendarOverride $calendarOverride,
        AttendanceCalendarRecalculator $calendarRecalculator,
        CalendarOverrideWorkScheduleSynchronizer $workScheduleSynchronizer,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $validated = $this->validatedUpdateData($request);
        $companyIds = isset($validated['company_id'])
            ? [(int) $validated['company_id']]
            : [];
        $isGlobal = $companyIds === [];
        [$workHoursEnabled, $workScheduleOverrides] = $this->extractWorkScheduleOverrides(
            $validated,
            $companyIds,
            $isGlobal,
        );
        unset(
            $validated['override_work_hours'],
            $validated['work_schedule_overrides'],
        );
        $oldCompanyId = $calendarOverride->company_id;
        $newCompanyId = $validated['company_id'] ?? null;
        if ($newCompanyId === null) {
            $validated['directorate_id'] = null;
            $validated['department_id'] = null;
        }
        $oldCalendarDate = $calendarOverride->calendar_date->toImmutable();
        $newCalendarDate = CarbonImmutable::parse($validated['calendar_date']);
        $recalculatedCount = 0;

        DB::transaction(function () use (
            $calendarOverride,
            $validated,
            $workHoursEnabled,
            $workScheduleOverrides,
            $oldCompanyId,
            $newCompanyId,
            $oldCalendarDate,
            $newCalendarDate,
            $request,
            $calendarRecalculator,
            $workScheduleSynchronizer,
            &$recalculatedCount,
        ): void {
            $calendarOverride->update($validated);
            if ($calendarOverride->sync_uuid !== null) {
                $calendarOverride->increment('sync_revision');
                $calendarOverride->refresh();
            }
            $workScheduleSynchronizer->sync(
                $calendarOverride,
                $workHoursEnabled ? $workScheduleOverrides : [],
            );

            if ($oldCalendarDate->toDateString() === $newCalendarDate->toDateString()) {
                $recalculationCompanyIds = $oldCompanyId === null || $newCompanyId === null
                    ? null
                    : array_values(array_unique([
                        (int) $oldCompanyId,
                        (int) $newCompanyId,
                    ]));
                $recalculatedCount += $calendarRecalculator->recalculateDateRange(
                    $newCalendarDate,
                    $newCalendarDate,
                    $recalculationCompanyIds,
                    $request->user()->id,
                );
            } else {
                $recalculatedCount += $calendarRecalculator->recalculateDateRange(
                    $oldCalendarDate,
                    $oldCalendarDate,
                    $oldCompanyId === null ? null : [(int) $oldCompanyId],
                    $request->user()->id,
                );
                $recalculatedCount += $calendarRecalculator->recalculateDateRange(
                    $newCalendarDate,
                    $newCalendarDate,
                    $newCompanyId === null ? null : [(int) $newCompanyId],
                    $request->user()->id,
                );
            }
        });

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Pengecualian kalender diperbarui',
            'message' => 'Perubahan kalender kerja perusahaan berhasil disimpan. '
                .$recalculatedCount.' attendance dihitung ulang.',
        ]);
    }

    public function workSchedulePreview(
        Request $request,
        CalendarOverrideWorkSchedulePreview $workSchedulePreview,
    ): JsonResponse {
        Gate::authorize('access-developer-settings');

        $validated = $request->validate([
            'company_ids' => ['nullable', 'array', 'max:100'],
            'company_ids.*' => ['required', 'integer', 'distinct', 'exists:companies,id'],
            'calendar_date' => ['required', 'date'],
            'schedule_day_type' => [
                'required',
                Rule::in(array_keys(CalendarOverride::DAY_TYPES)),
            ],
            'calendar_override_id' => ['nullable', 'integer', 'exists:calendar_overrides,id'],
        ]);
        $companyIds = array_values(array_unique(array_map(
            'intval',
            $validated['company_ids'] ?? [],
        )));
        $global = $companyIds === [];
        $previewCompanyIds = $global
            ? Company::query()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all()
            : $companyIds;
        $calendarOverride = isset($validated['calendar_override_id'])
            ? CalendarOverride::query()->find($validated['calendar_override_id'])
            : null;

        return response()->json([
            'schedules' => $workSchedulePreview->for(
                $previewCompanyIds,
                CarbonImmutable::parse($validated['calendar_date']),
                $validated['schedule_day_type'],
                $calendarOverride,
                $global,
            ),
        ]);
    }

    public function syncToTenants(
        Request $request,
        CalendarTenantConnectionRegistry $tenants,
        CalendarOverrideSyncService $syncService,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $validated = $request->validate([
            'calendar_override_ids' => ['required', 'array', 'min:1', 'max:100'],
            'calendar_override_ids.*' => [
                'required',
                'integer',
                'distinct',
                'exists:calendar_overrides,id',
            ],
            'target_tenants' => ['required', 'array', 'min:1'],
            'target_tenants.*' => [
                'required',
                'string',
                'distinct',
                Rule::in(array_keys($tenants->options())),
            ],
        ]);
        $overrides = CalendarOverride::query()
            ->whereIn('id', $validated['calendar_override_ids'])
            ->orderBy('id')
            ->get();
        $results = [];

        foreach ($overrides as $override) {
            $results = [
                ...$results,
                ...$syncService->sync(
                    $override,
                    array_values($validated['target_tenants']),
                    (int) $request->user()->id,
                ),
            ];
        }

        $successful = collect($results)->where('status', 'synced')->count();
        $failed = collect($results)->where('status', 'failed')->count();
        $firstFailure = collect($results)->firstWhere('status', 'failed');
        $failureMessage = is_array($firstFailure)
            ? ($firstFailure['message'] ?? null)
            : null;

        return back()->with('toast', [
            'type' => $failed === 0 ? 'success' : ($successful === 0 ? 'error' : 'warn'),
            'title' => $failed === 0
                ? 'Pengecualian kalender dikirim'
                : 'Sebagian pengiriman gagal',
            'message' => $successful.' pengiriman berhasil, '.$failed.' gagal.'
                .($failureMessage ? ' '.$failureMessage : ''),
        ]);
    }

    public function destroy(
        Request $request,
        CalendarOverride $calendarOverride,
        AttendanceCalendarRecalculator $calendarRecalculator,
    ): RedirectResponse {
        Gate::authorize('access-developer-settings');

        $companyId = $calendarOverride->company_id;
        $calendarDate = $calendarOverride->calendar_date->toImmutable();
        $recalculatedCount = 0;

        DB::transaction(function () use (
            $calendarOverride,
            $companyId,
            $calendarDate,
            $request,
            $calendarRecalculator,
            &$recalculatedCount,
        ): void {
            $calendarOverride->delete();
            $recalculatedCount = $calendarRecalculator->recalculateDateRange(
                $calendarDate,
                $calendarDate,
                $companyId === null ? null : [(int) $companyId],
                $request->user()->id,
            );
        });

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Pengecualian kalender dihapus',
            'message' => ($companyId === null ? 'Semua company' : 'Karyawan pada scope tersebut')
                .' kembali memakai kalender global. '
                .$recalculatedCount.' attendance dihitung ulang.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedStoreData(Request $request): array
    {
        $validated = $request->validate([
            'company_ids' => ['nullable', 'array', 'max:100'],
            'company_ids.*' => ['required', 'integer', 'distinct', 'exists:companies,id'],
            ...$this->calendarRules(),
        ]);
        $validated['company_ids'] = array_values(array_unique(array_map(
            'intval',
            $validated['company_ids'] ?? [],
        )));

        $this->validateWorkScheduleCompanies(
            $validated,
            $validated['company_ids'],
            $validated['company_ids'] === [],
        );

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedUpdateData(Request $request): array
    {
        $validated = $request->validate([
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            ...$this->calendarRules(),
        ]);
        $validated['company_id'] = $validated['company_id'] ?? null;

        $companyIds = isset($validated['company_id'])
            ? [(int) $validated['company_id']]
            : [];
        $this->validateWorkScheduleCompanies($validated, $companyIds, $companyIds === []);

        return $validated;
    }

    /**
     * @return array<string, mixed>
     */
    private function calendarRules(): array
    {
        return [
            'directorate_id' => ['nullable', 'integer', 'exists:directorates,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'calendar_date' => ['required', 'date'],
            'name' => ['nullable', 'string', 'max:150'],
            'is_holiday_pay' => ['required', 'boolean'],
            'schedule_day_type' => [
                'nullable',
                Rule::in(array_keys(CalendarOverride::DAY_TYPES)),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
            'override_work_hours' => ['sometimes', 'boolean'],
            'work_schedule_overrides' => [
                'nullable',
                'array',
                'max:100',
            ],
            'work_schedule_overrides.*.company_id' => [
                'nullable',
                'integer',
                'exists:companies,id',
            ],
            'work_schedule_overrides.*.schedule_profile' => [
                'required',
                Rule::in(array_keys(SpecialWorkSchedule::PROFILES)),
            ],
            'work_schedule_overrides.*.scope_type' => [
                'required',
                Rule::in(['company', 'directorate', 'department']),
            ],
            'work_schedule_overrides.*.directorate_id' => [
                'nullable',
                'integer',
                'exists:directorates,id',
            ],
            'work_schedule_overrides.*.department_id' => [
                'nullable',
                'integer',
                'exists:departments,id',
            ],
            'work_schedule_overrides.*.shift' => [
                'required',
                Rule::in(array_keys(SpecialWorkSchedule::SHIFTS)),
            ],
            'work_schedule_overrides.*.check_in' => ['required', 'date_format:H:i'],
            'work_schedule_overrides.*.check_out' => ['required', 'date_format:H:i'],
            'work_schedule_overrides.*.check_out_day_offset' => [
                'required',
                'integer',
                'between:0,2',
            ],
            'work_schedule_overrides.*.standard_work_hours' => [
                'required',
                'numeric',
                'min:0.5',
                'max:24',
            ],
            'work_schedule_overrides.*.expected_punch_count' => [
                'required',
                'integer',
                'between:0,6',
            ],
            'work_schedule_overrides.*.overtime_starts_at' => [
                'nullable',
                'date_format:H:i',
            ],
            'work_schedule_overrides.*.overtime_ends_at' => [
                'nullable',
                'date_format:H:i',
            ],
            'work_schedule_overrides.*.notes' => ['nullable', 'string', 'max:1000'],
            'work_schedule_overrides.*.breaks' => ['nullable', 'array', 'max:12'],
            'work_schedule_overrides.*.breaks.*.break_out' => [
                'required',
                'date_format:H:i',
            ],
            'work_schedule_overrides.*.breaks.*.break_in' => [
                'required',
                'date_format:H:i',
            ],
            'work_schedule_overrides.*.breaks.*.break_out_day_offset' => [
                'nullable',
                'integer',
                'between:0,2',
            ],
            'work_schedule_overrides.*.breaks.*.break_in_day_offset' => [
                'nullable',
                'integer',
                'between:0,2',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  list<int>|null  $companyIds
     */
    private function validateWorkScheduleCompanies(
        array $validated,
        ?array $companyIds,
        bool $isGlobal,
    ): void {
        foreach ($validated['work_schedule_overrides'] ?? [] as $index => $row) {
            $companyId = $row['company_id'] ?? null;

            if ($isGlobal) {
                if ($row['scope_type'] === 'company' && $companyId !== null) {
                    throw ValidationException::withMessages([
                        "work_schedule_overrides.{$index}.company_id" => 'Jadwal semua company tidak boleh terikat pada satu company.',
                    ]);
                }

                if ($row['scope_type'] !== 'company' && $companyId === null) {
                    throw ValidationException::withMessages([
                        "work_schedule_overrides.{$index}.company_id" => 'Company wajib diisi untuk scope directorate atau department.',
                    ]);
                }

                continue;
            }

            if ($companyId === null || ! in_array((int) $companyId, $companyIds ?? [], true)) {
                throw ValidationException::withMessages([
                    "work_schedule_overrides.{$index}.company_id" => 'Company jadwal harus termasuk company yang dipilih.',
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  list<int>  $companyIds
     * @return array{0: bool, 1: list<array<string, mixed>>}
     */
    private function extractWorkScheduleOverrides(
        array $validated,
        array $companyIds,
        bool $isGlobal,
    ): array {
        $enabled = (bool) ($validated['override_work_hours'] ?? false);

        if (! $enabled) {
            return [false, []];
        }

        if (empty($validated['schedule_day_type'])) {
            throw ValidationException::withMessages([
                'schedule_day_type' => 'Dasar tipe hari wajib dipilih jika jam kerja tanggal ini diubah.',
            ]);
        }

        $rows = [];
        $keys = [];

        foreach ($validated['work_schedule_overrides'] ?? [] as $index => $row) {
            $scopeType = (string) $row['scope_type'];
            $companyId = $row['company_id'] ?? null;
            if ($scopeType === 'company' && $isGlobal) {
                $companyId = null;
            } elseif ($companyId !== null) {
                $companyId = (int) $companyId;
            }
            $directorateId = $scopeType === 'directorate'
                ? ($row['directorate_id'] ?? null)
                : null;
            $departmentId = $scopeType === 'department'
                ? ($row['department_id'] ?? null)
                : null;

            if ($scopeType === 'directorate' && $directorateId === null) {
                throw ValidationException::withMessages([
                    "work_schedule_overrides.{$index}.directorate_id" => 'Directorate wajib dipilih untuk scope directorate.',
                ]);
            }

            if ($scopeType === 'department' && $departmentId === null) {
                throw ValidationException::withMessages([
                    "work_schedule_overrides.{$index}.department_id" => 'Department wajib dipilih untuk scope department.',
                ]);
            }

            if (! $isGlobal && ! in_array($companyId, $companyIds, true)) {
                throw ValidationException::withMessages([
                    "work_schedule_overrides.{$index}.company_id" => 'Company jadwal harus termasuk company yang dipilih.',
                ]);
            }

            $scopeKey = match ($scopeType) {
                'directorate' => 'directorate:'.$directorateId,
                'department' => 'department:'.$departmentId,
                default => 'company',
            };
            $key = implode(':', [
                $companyId ?? 'all',
                $row['schedule_profile'],
                $scopeKey,
                $row['shift'],
            ]);

            if (isset($keys[$key])) {
                throw ValidationException::withMessages([
                    "work_schedule_overrides.{$index}.shift" => 'Jadwal yang sama tidak boleh dikirim lebih dari sekali.',
                ]);
            }

            $keys[$key] = true;
            $rows[] = [
                'company_id' => $companyId,
                'schedule_profile' => $row['schedule_profile'],
                'scope_type' => $scopeType,
                'scope_key' => $scopeKey,
                'directorate_id' => $directorateId,
                'department_id' => $departmentId,
                'shift' => $row['shift'],
                'check_in' => $row['check_in'],
                'check_out' => $row['check_out'],
                'check_out_day_offset' => (int) $row['check_out_day_offset'],
                'standard_work_hours' => (float) $row['standard_work_hours'],
                'expected_punch_count' => (int) $row['expected_punch_count'],
                'overtime_starts_at' => $row['overtime_starts_at'] ?? null,
                'overtime_ends_at' => $row['overtime_ends_at'] ?? null,
                'notes' => $row['notes'] ?? null,
                'breaks' => array_map(
                    fn (array $break): array => [
                        'break_out' => $break['break_out'],
                        'break_in' => $break['break_in'],
                        'break_out_day_offset' => (int) ($break['break_out_day_offset'] ?? 0),
                        'break_in_day_offset' => (int) ($break['break_in_day_offset'] ?? 0),
                    ],
                    $row['breaks'] ?? [],
                ),
            ];
        }

        if ($rows === []) {
            throw ValidationException::withMessages([
                'work_schedule_overrides' => 'Pilih minimal satu jadwal yang akan diubah.',
            ]);
        }

        return [true, $rows];
    }
}
