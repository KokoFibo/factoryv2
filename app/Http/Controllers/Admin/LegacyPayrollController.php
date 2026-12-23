<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LegacyPayrollBatch;
use App\Models\LegacyPayrollImportGroup;
use App\Models\LegacyPayrollRecord;
use App\Support\Payroll\LegacyPayrollColumnCatalog;
use App\Support\Payroll\LegacyPayrollImportService;
use App\Support\Payroll\LegacyPayrollPph21ExcelExporter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;

class LegacyPayrollController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        Gate::authorize('access-payroll-history');

        $filters = [
            'period' => trim((string) $request->query('period', '')),
            'status' => trim((string) $request->query('status', '')),
        ];
        $batches = LegacyPayrollBatch::query()
            ->with('importer:id,name')
            ->when(
                $filters['period'] !== '',
                fn ($query) => $query->where('period_month', $filters['period']),
            )
            ->when(
                $filters['status'] !== '',
                fn ($query) => $query->where('status', $filters['status']),
            )
            ->orderByDesc('period_month')
            ->orderByDesc('completed_at')
            ->orderByDesc('id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (LegacyPayrollBatch $batch): array => $this->batchPayload($batch));
        $importGroups = LegacyPayrollImportGroup::query()
            ->with([
                'batches:id,legacy_payroll_import_group_id,status,employee_count,total_salary',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get();
        $activeGroups = $importGroups
            ->whereIn('status', [
                LegacyPayrollImportGroup::STATUS_QUEUED,
                LegacyPayrollImportGroup::STATUS_PROCESSING,
            ])
            ->values()
            ->map(fn (LegacyPayrollImportGroup $group): array => $this->importGroupPayload($group));
        $latestFinishedGroup = $importGroups->first(
            fn (LegacyPayrollImportGroup $group): bool => in_array($group->status, [
                LegacyPayrollImportGroup::STATUS_COMPLETED,
                LegacyPayrollImportGroup::STATUS_PARTIAL,
                LegacyPayrollImportGroup::STATUS_FAILED,
            ], true),
        );

        $range = LegacyPayrollBatch::query()
            ->where('status', LegacyPayrollBatch::STATUS_COMPLETED)
            ->whereNotNull('period_month')
            ->selectRaw('MIN(period_month) as start_month, MAX(period_month) as end_month')
            ->first();
        $currentMonth = now()->format('Y-m');

        return Inertia::render('PayrollHistory/Index', [
            'batches' => $batches,
            'filters' => $filters,
            'statusOptions' => collect(LegacyPayrollBatch::STATUS_LABELS)
                ->map(fn (string $label, string $value): array => compact('value', 'label'))
                ->values(),
            'activeGroups' => $activeGroups,
            'latestFinishedGroup' => $latestFinishedGroup instanceof LegacyPayrollImportGroup
                ? $this->importGroupPayload($latestFinishedGroup)
                : null,
            'stats' => [
                'activePeriods' => LegacyPayrollBatch::query()
                    ->where('status', LegacyPayrollBatch::STATUS_COMPLETED)
                    ->distinct()
                    ->count('period_month'),
                'pending' => LegacyPayrollBatch::query()
                    ->whereIn('status', [
                        LegacyPayrollBatch::STATUS_QUEUED,
                        LegacyPayrollBatch::STATUS_PROCESSING,
                    ])
                    ->count(),
                'failed' => LegacyPayrollBatch::query()
                    ->where('status', LegacyPayrollBatch::STATUS_FAILED)
                    ->count(),
                'totalSalary' => (float) LegacyPayrollBatch::query()
                    ->where('status', LegacyPayrollBatch::STATUS_COMPLETED)
                    ->sum('total_salary'),
            ],
            'defaultRange' => [
                'startMonth' => $range?->start_month ?: $currentMonth,
                'endMonth' => $range?->end_month ?: $currentMonth,
            ],
        ]);
    }

    public function store(
        Request $request,
        LegacyPayrollImportService $importService,
    ): RedirectResponse {
        Gate::authorize('access-payroll-history');

        $validated = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => [
                'required',
                'file',
                'extensions:xlsx',
                'max:10240',
            ],
        ], [
            'files.required' => 'Pilih minimal satu file Excel.',
            'files.max' => 'Maksimal 20 file dalam satu kali import.',
            'files.*.extensions' => 'Semua file harus menggunakan ekstensi .xlsx.',
            'files.*.mimes' => 'Semua file harus berupa workbook XLSX yang valid.',
            'files.*.max' => 'Ukuran setiap file maksimal 10 MB.',
        ]);

        $group = $importService->queueFiles($validated['files'], $request->user());

        return back()->with('toast', [
            'type' => 'success',
            'title' => 'Import payroll historis masuk antrean',
            'message' => $group->total_files.' file sedang diproses di queue.',
        ]);
    }

    public function show(
        Request $request,
        LegacyPayrollBatch $legacyPayrollBatch,
    ): InertiaResponse {
        Gate::authorize('access-payroll-history');

        abort_unless(
            in_array($legacyPayrollBatch->status, [
                LegacyPayrollBatch::STATUS_COMPLETED,
                LegacyPayrollBatch::STATUS_SUPERSEDED,
            ], true),
            404,
        );

        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'company' => trim((string) $request->query('company', '')),
            'department' => trim((string) $request->query('department', '')),
            'status' => trim((string) $request->query('status', '')),
            'ptkp' => trim((string) $request->query('ptkp', '')),
            'ter' => trim((string) $request->query('ter', '')),
        ];
        $baseQuery = LegacyPayrollRecord::query()
            ->where('legacy_payroll_batch_id', $legacyPayrollBatch->id);
        $records = (clone $baseQuery)
            ->when($filters['search'] !== '', function ($query) use ($filters): void {
                $query->where(function ($query) use ($filters): void {
                    $query->where('legacy_employee_id', 'like', "%{$filters['search']}%")
                        ->orWhere('employee_name', 'like', "%{$filters['search']}%");
                });
            })
            ->when($filters['company'] !== '', fn ($query) => $query->where('company_name', $filters['company']))
            ->when($filters['department'] !== '', fn ($query) => $query->where('department_name', $filters['department']))
            ->when($filters['status'] !== '', fn ($query) => $query->where('employment_status', $filters['status']))
            ->when($filters['ptkp'] !== '', fn ($query) => $query->where('ptkp', $filters['ptkp']))
            ->when($filters['ter'] !== '', fn ($query) => $query->where('ter', $filters['ter']))
            ->orderBy('source_row_number')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (LegacyPayrollRecord $record): array => [
                'id' => $record->id,
                'source_row_number' => $record->source_row_number,
                'validationStatus' => $record->validation_status,
                'validationNotes' => $record->validation_notes,
                'values' => $this->recordValues($record),
            ]);
        $columns = collect(LegacyPayrollColumnCatalog::columns())
            ->map(fn (array $column): array => [
                'key' => $column['key'],
                'letter' => $column['letter'],
                'header' => $column['display_header'],
                'type' => $column['type'],
                'width' => $column['width'],
            ])
            ->values()
            ->all();

        return Inertia::render('PayrollHistory/Show', [
            'batch' => $this->batchPayload($legacyPayrollBatch->loadMissing('importer:id,name')),
            'records' => $records,
            'columns' => $columns,
            'filters' => $filters,
            'filterOptions' => [
                'companies' => $this->distinctValues(clone $baseQuery, 'company_name'),
                'departments' => $this->distinctValues(clone $baseQuery, 'department_name'),
                'statuses' => $this->distinctValues(clone $baseQuery, 'employment_status'),
                'ptkps' => $this->distinctValues(clone $baseQuery, 'ptkp'),
                'ters' => $this->distinctValues(clone $baseQuery, 'ter'),
            ],
        ]);
    }

    public function exportBatch(
        LegacyPayrollBatch $legacyPayrollBatch,
    ): BinaryFileResponse {
        Gate::authorize('access-payroll-history');

        abort_unless(
            in_array($legacyPayrollBatch->status, [
                LegacyPayrollBatch::STATUS_COMPLETED,
                LegacyPayrollBatch::STATUS_SUPERSEDED,
            ], true),
            404,
        );
        abort_unless(Storage::disk('local')->exists($legacyPayrollBatch->stored_path), 404);

        $filename = 'Payroll_Lengkap_'
            .($legacyPayrollBatch->period_month ?: 'Historisd')
            .'_'.$legacyPayrollBatch->id
            .'.xlsx';

        return response()->download(
            Storage::disk('local')->path($legacyPayrollBatch->stored_path),
            $filename,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function exportPph21(
        Request $request,
        LegacyPayrollPph21ExcelExporter $exporter,
    ): BinaryFileResponse|RedirectResponse {
        Gate::authorize('access-payroll-history');

        $validated = $request->validate([
            'start_month' => ['required', 'date_format:Y-m'],
            'end_month' => ['required', 'date_format:Y-m'],
        ]);
        $startMonth = $validated['start_month'];
        $endMonth = $validated['end_month'];

        if ($startMonth > $endMonth) {
            throw ValidationException::withMessages([
                'start_month' => 'Start Month Year tidak boleh setelah End Month Year.',
            ]);
        }

        $records = LegacyPayrollRecord::query()
            ->join(
                'legacy_payroll_batches as batches',
                'batches.id',
                '=',
                'legacy_payroll_records.legacy_payroll_batch_id',
            )
            ->where('batches.status', LegacyPayrollBatch::STATUS_COMPLETED)
            ->where('batches.is_paid', true)
            ->whereBetween('batches.period_month', [$startMonth, $endMonth])
            ->select([
                'legacy_payroll_records.*',
                'batches.period_month as batch_period_month',
            ])
            ->orderBy('legacy_payroll_records.legacy_employee_id')
            ->orderBy('batch_period_month')
            ->orderBy('batches.id')
            ->get();

        if ($records->isEmpty()) {
            return redirect()
                ->route('admin.payroll-history.index')
                ->with('toast', [
                    'type' => 'error',
                    'title' => 'Tidak ada data PPh 21',
                    'message' => 'Belum ada payroll dibayar pada rentang periode yang dipilih.',
                ]);
        }

        $path = $exporter->export($records, $startMonth, $endMonth);

        return response()->download(
            $path,
            "Rekap_PPh21_Dibayar_{$startMonth}_{$endMonth}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function batchPayload(LegacyPayrollBatch $batch): array
    {
        $viewable = in_array($batch->status, [
            LegacyPayrollBatch::STATUS_COMPLETED,
            LegacyPayrollBatch::STATUS_SUPERSEDED,
        ], true);

        return [
            'id' => $batch->id,
            'period_month' => $batch->period_month,
            'period_label' => $this->periodLabel($batch->period_month),
            'original_filename' => $batch->original_filename,
            'status' => $batch->status,
            'status_label' => LegacyPayrollBatch::STATUS_LABELS[$batch->status] ?? $batch->status,
            'is_paid' => $batch->is_paid,
            'paid_at' => $batch->paid_at?->toIso8601String(),
            'row_count' => $batch->row_count,
            'employee_count' => $batch->employee_count,
            'total_salary' => (float) $batch->total_salary,
            'pph21_total' => $batch->pph21_total,
            'calculated_pph21_total' => $batch->calculated_pph21_total,
            'progress_percent' => $batch->progress_percent,
            'processed_rows' => $batch->processed_rows,
            'progress_message' => $batch->progress_message,
            'error_message' => $batch->error_message,
            'imported_by' => $batch->importer?->name,
            'created_at' => $batch->created_at?->toIso8601String(),
            'completed_at' => $batch->completed_at?->toIso8601String(),
            'can_view' => $viewable,
            'can_export' => $viewable,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function importGroupPayload(LegacyPayrollImportGroup $group): array
    {
        $completedBatches = $group->batches
            ->where('status', LegacyPayrollBatch::STATUS_COMPLETED)
            ->values();
        $employeeCount = (int) $completedBatches->sum('employee_count');
        $totalSalary = (float) $completedBatches->sum(
            fn (LegacyPayrollBatch $batch): float => (float) $batch->total_salary,
        );
        $message = match ($group->status) {
            LegacyPayrollImportGroup::STATUS_COMPLETED => $group->total_files === 1
                ? 'Excel berhasil diimport.'
                : "Bulk import selesai: {$group->completed_files} dari {$group->total_files} file berhasil diimport.",
            LegacyPayrollImportGroup::STATUS_PARTIAL => "Import selesai: {$group->completed_files} file berhasil, {$group->failed_files} gagal.",
            LegacyPayrollImportGroup::STATUS_FAILED => 'Import gagal: seluruh file gagal diproses.',
            default => $group->progress_message,
        };

        return [
            'id' => $group->id,
            'status' => $group->status,
            'status_label' => LegacyPayrollImportGroup::STATUS_LABELS[$group->status] ?? $group->status,
            'progress_percent' => $group->progress_percent,
            'total_files' => $group->total_files,
            'processed_files' => $group->processed_files,
            'completed_files' => $group->completed_files,
            'failed_files' => $group->failed_files,
            'current_filename' => $group->current_filename,
            'progress_message' => $group->progress_message,
            'error_message' => $group->error_message,
            'employee_count' => $employeeCount,
            'total_salary' => $totalSalary,
            'message' => $message,
            'started_at' => $group->started_at?->toIso8601String(),
            'completed_at' => $group->completed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function recordValues(LegacyPayrollRecord $record): array
    {
        $payload = $record->payload ?? [];
        $values = [];

        foreach (LegacyPayrollColumnCatalog::columns() as $column) {
            $key = $column['key'];
            $values[$key] = in_array($key, LegacyPayrollColumnCatalog::sensitiveKeys(), true)
                ? $record->{$key}
                : ($payload[$key] ?? null);
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function distinctValues(Builder $query, string $column): array
    {
        return (clone $query)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->orderBy($column)
            ->pluck($column)
            ->map(fn ($value): string => (string) $value)
            ->values()
            ->all();
    }

    private function periodLabel(?string $periodMonth): string
    {
        if ($periodMonth === null || trim($periodMonth) === '') {
            return '-';
        }

        return CarbonImmutable::createFromFormat('!Y-m', $periodMonth)
            ->locale('id')
            ->translatedFormat('F Y');
    }
}
