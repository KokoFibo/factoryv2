<?php

namespace App\Support\Payroll;

use App\Enums\KaryawanStatus;
use App\Jobs\ScanEmployeeDocumentCompletenessJob;
use App\Models\Karyawan;
use App\Support\TenantScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class EmployeeDocumentCompletenessService
{
    private const CacheTtlSeconds = 604800;

    private const StaleAfterSeconds = 900;

    public const StatusNever = 'never';

    public const StatusQueued = 'queued';

    public const StatusScanning = 'scanning';

    public const StatusCompleted = 'completed';

    public const StatusFailed = 'failed';

    public function __construct(
        private readonly EmployeeDocumentStorage $documents,
    ) {}

    /**
     * @return list<array{key: string, label: string}>
     */
    public function requirements(): array
    {
        return collect((array) config('payroll.employee_documents', []))
            ->filter(fn (array $document): bool => (bool) ($document['required'] ?? false))
            ->map(fn (array $document, string $key): array => [
                'key' => $key,
                'label' => (string) ($document['label'] ?? ucfirst($key)),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function dashboardPayload(): array
    {
        $snapshot = $this->snapshot();
        $state = $this->scanState();
        $status = is_string($state['status'] ?? null)
            ? $state['status']
            : ($snapshot === null ? self::StatusNever : self::StatusCompleted);
        $active = in_array($status, [self::StatusQueued, self::StatusScanning], true);
        $stalled = $active && $this->stateIsStale($state);

        return [
            'status' => $status,
            'is_scanning' => $active && ! $stalled,
            'stalled' => $stalled,
            'started_at' => $state['started_at'] ?? null,
            'finished_at' => $state['finished_at'] ?? null,
            'scanned_at' => $snapshot['scanned_at'] ?? null,
            'error' => $state['error'] ?? null,
            'requirements' => $this->requirements(),
            'summary' => $snapshot['summary'] ?? $this->emptySummary(),
            'companies' => $this->companyOptions($snapshot),
        ];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function startScan(): array
    {
        if (trim((string) config('payroll.tenant_code')) === '') {
            throw ValidationException::withMessages([
                'employee_document_scan' => 'TENANT_CODE belum dikonfigurasi.',
            ]);
        }

        if ($this->scanLocations() === []) {
            throw ValidationException::withMessages([
                'employee_document_scan' => 'Bucket dokumen karyawan belum dikonfigurasi.',
            ]);
        }

        $lock = Cache::lock("employee_document_completeness:start:{$this->cacheScope()}", 15);

        return $lock->block(5, function (): array {
            $state = $this->scanState();

            if ($this->scanIsActive($state)) {
                throw ValidationException::withMessages([
                    'employee_document_scan' => 'Scan dokumen karyawan masih berjalan. Tunggu hingga selesai.',
                ]);
            }

            $operationId = (string) Str::uuid();
            $now = now()->toIso8601String();
            $state = [
                'operation_id' => $operationId,
                'status' => self::StatusQueued,
                'started_at' => $now,
                'updated_at' => $now,
                'finished_at' => null,
                'error' => null,
            ];

            Cache::put($this->stateCacheKey(), $state, self::CacheTtlSeconds);

            try {
                ScanEmployeeDocumentCompletenessJob::dispatch($operationId);
            } catch (Throwable $exception) {
                $this->markFailed($operationId, $exception);

                throw ValidationException::withMessages([
                    'employee_document_scan' => 'Scan dokumen gagal dijadwalkan: '.$exception->getMessage(),
                ]);
            }

            return $this->dashboardPayload();
        });
    }

    public function scan(string $operationId): void
    {
        $state = $this->scanState();

        if (! is_array($state) || ($state['operation_id'] ?? null) !== $operationId) {
            return;
        }

        $this->mutateState($operationId, function (array &$state): void {
            $state['status'] = self::StatusScanning;
        });

        $requirements = $this->requirements();
        $requiredKeys = array_column($requirements, 'key');
        $requiredLabels = array_column($requirements, 'label', 'key');
        $requiredLookup = array_fill_keys($requiredKeys, true);
        $employees = Karyawan::query()
            ->withoutGlobalScope(TenantScope::class)
            ->with(['company:id,name'])
            ->whereIn('status_karyawan', KaryawanStatus::valuesForFilter('active'))
            ->orderBy('id')
            ->get([
                'id',
                'uuid',
                'nama',
                'nip',
                'company_id',
                'status_karyawan',
                'id_file_karyawan',
                'tanggal_bergabung',
            ]);
        $employeeReferences = [];

        foreach ($employees as $employee) {
            $reference = $this->documents->referenceFor($employee);

            if ($reference !== null) {
                $employeeReferences[$reference] = true;
            }
        }

        $presentTypes = [];
        $locations = $this->scanLocations();

        if ($locations === []) {
            throw new RuntimeException('Bucket dokumen karyawan belum dikonfigurasi.');
        }

        foreach ($locations as $location) {
            $disk = Storage::disk($location['disk']);

            foreach ($location['prefixes'] as $prefix) {
                foreach ($disk->getDriver()->listContents($prefix, true) as $item) {
                    if (! $item->isFile()) {
                        continue;
                    }

                    $parsed = $this->documents->locationFromPath($item->path());

                    if (
                        $parsed === null
                        || ! isset($employeeReferences[$parsed['reference']])
                    ) {
                        continue;
                    }

                    $type = $this->documents->documentTypeForPath($parsed['relative_path']);

                    if (isset($requiredLookup[$type])) {
                        $presentTypes[$parsed['reference']][$type] = true;
                    }
                }
            }
        }

        $missingByType = array_fill_keys($requiredKeys, 0);
        $incompleteEmployees = [];
        $completeEmployees = 0;
        $partiallyCompleteEmployees = 0;
        $noDocumentsEmployees = 0;
        $employeesWithoutReference = 0;

        foreach ($employees as $employee) {
            $reference = $this->documents->referenceFor($employee);
            $present = $reference === null ? [] : ($presentTypes[$reference] ?? []);
            $presentKeys = array_keys($present);
            $missingKeys = array_values(array_diff($requiredKeys, $presentKeys));

            if ($missingKeys === []) {
                $completeEmployees++;

                continue;
            }

            if ($reference === null) {
                $employeesWithoutReference++;
            }

            if ($presentKeys === []) {
                $noDocumentsEmployees++;
            } else {
                $partiallyCompleteEmployees++;
            }

            foreach ($missingKeys as $missingKey) {
                $missingByType[$missingKey]++;
            }

            $incompleteEmployees[] = [
                'id' => $employee->id,
                'uuid' => $employee->uuid,
                'nama' => $employee->nama,
                'nip' => $employee->nip,
                'company_name' => $employee->company?->name ?? '-',
                'status_karyawan' => $employee->status_karyawan?->value,
                'status_label' => $employee->status_karyawan?->displayLabel(),
                'tanggal_bergabung' => $employee->tanggal_bergabung?->toDateString(),
                'id_file_karyawan' => $employee->id_file_karyawan,
                'has_file_reference' => $reference !== null,
                'present_count' => count($requiredKeys) - count($missingKeys),
                'missing_count' => count($missingKeys),
                'missing_keys' => $missingKeys,
                'missing_documents' => array_map(
                    fn (string $key): array => [
                        'key' => $key,
                        'label' => $requiredLabels[$key] ?? ucfirst($key),
                    ],
                    $missingKeys,
                ),
            ];
        }

        usort(
            $incompleteEmployees,
            fn (array $left, array $right): int => ($right['missing_count'] <=> $left['missing_count'])
                ?: strcasecmp((string) $left['nama'], (string) $right['nama']),
        );

        $totalEmployees = $employees->count();
        $incompleteCount = count($incompleteEmployees);
        $scannedAt = now()->toIso8601String();
        $snapshot = [
            'scanned_at' => $scannedAt,
            'requirements' => $requirements,
            'summary' => [
                'total_employees' => $totalEmployees,
                'complete_employees' => $completeEmployees,
                'partially_complete_employees' => $partiallyCompleteEmployees,
                'incomplete_employees' => $incompleteCount,
                'no_documents_employees' => $noDocumentsEmployees,
                'employees_without_reference' => $employeesWithoutReference,
                'completion_percentage' => $totalEmployees === 0
                    ? 0.0
                    : round(($completeEmployees / $totalEmployees) * 100, 1),
                'missing_by_type' => array_map(
                    fn (array $requirement): array => [
                        ...$requirement,
                        'missing_count' => $missingByType[$requirement['key']] ?? 0,
                    ],
                    $requirements,
                ),
            ],
            'employees' => $incompleteEmployees,
        ];

        Cache::put($this->snapshotCacheKey(), $snapshot, self::CacheTtlSeconds);
        $this->mutateState($operationId, function (array &$state) use ($scannedAt): void {
            $state['status'] = self::StatusCompleted;
            $state['finished_at'] = $scannedAt;
            $state['error'] = null;
        });
    }

    public function markFailed(string $operationId, Throwable $exception): void
    {
        $this->mutateState($operationId, function (array &$state) use ($exception): void {
            $state['status'] = self::StatusFailed;
            $state['finished_at'] = now()->toIso8601String();
            $state['error'] = mb_substr($exception->getMessage(), 0, 500);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function employees(Request $request): array
    {
        $requiredKeys = array_column($this->requirements(), 'key');
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'company' => ['nullable', 'string', 'max:255'],
            'missing' => ['nullable', 'string', Rule::in($requiredKeys)],
            'condition' => ['nullable', 'string', Rule::in(['partial', 'none'])],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50])],
        ]);
        $startDate = (string) ($validated['start_date'] ?? '');
        $endDate = (string) ($validated['end_date'] ?? '');

        if ($startDate !== '' && $endDate !== '' && $endDate < $startDate) {
            throw ValidationException::withMessages([
                'end_date' => 'Tanggal akhir tidak boleh lebih awal dari tanggal mulai.',
            ]);
        }

        $snapshot = $this->snapshot();
        $employees = is_array($snapshot['employees'] ?? null) ? $snapshot['employees'] : [];
        $search = mb_strtolower(trim((string) ($validated['search'] ?? '')));
        $company = trim((string) ($validated['company'] ?? ''));
        $missing = trim((string) ($validated['missing'] ?? ''));
        $condition = trim((string) ($validated['condition'] ?? ''));
        $filtered = array_values(array_filter(
            $employees,
            function (array $employee) use (
                $search,
                $company,
                $missing,
                $condition,
                $startDate,
                $endDate,
            ): bool {
                if (
                    $search !== ''
                    && ! str_contains(mb_strtolower((string) $employee['nama']), $search)
                    && ! str_contains((string) $employee['nip'], $search)
                    && ! str_contains(mb_strtolower((string) ($employee['id_file_karyawan'] ?? '')), $search)
                ) {
                    return false;
                }

                if ($company !== '' && ($employee['company_name'] ?? '') !== $company) {
                    return false;
                }

                if (
                    $missing !== ''
                    && ! in_array($missing, (array) ($employee['missing_keys'] ?? []), true)
                ) {
                    return false;
                }

                if ($condition === 'none' && (int) ($employee['present_count'] ?? 0) !== 0) {
                    return false;
                }

                if ($condition === 'partial' && (int) ($employee['present_count'] ?? 0) === 0) {
                    return false;
                }

                if ($startDate !== '' || $endDate !== '') {
                    $joinedAt = $employee['tanggal_bergabung'] ?? null;

                    if (! is_string($joinedAt) || $joinedAt === '') {
                        return false;
                    }

                    if ($startDate !== '' && $joinedAt < $startDate) {
                        return false;
                    }

                    if ($endDate !== '' && $joinedAt > $endDate) {
                        return false;
                    }
                }

                return true;
            },
        ));
        $perPage = (int) ($validated['per_page'] ?? 10);
        $lastPage = max(1, (int) ceil(count($filtered) / $perPage));
        $page = min((int) ($validated['page'] ?? 1), $lastPage);

        return [
            'data' => array_slice($filtered, ($page - 1) * $perPage, $perPage),
            'page' => $page,
            'per_page' => $perPage,
            'total' => count($filtered),
            'last_page' => $lastPage,
            'scanned_at' => $snapshot['scanned_at'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function snapshot(): ?array
    {
        $snapshot = Cache::get($this->snapshotCacheKey());

        return is_array($snapshot) ? $snapshot : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function scanState(): ?array
    {
        $state = Cache::get($this->stateCacheKey());

        return is_array($state) ? $state : null;
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private function scanIsActive(?array $state): bool
    {
        return is_array($state)
            && in_array($state['status'] ?? null, [self::StatusQueued, self::StatusScanning], true)
            && ! $this->stateIsStale($state);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function stateIsStale(array $state): bool
    {
        $updatedAt = is_string($state['updated_at'] ?? null)
            ? strtotime($state['updated_at'])
            : false;

        return $updatedAt === false
            || $updatedAt < now()->subSeconds(self::StaleAfterSeconds)->timestamp;
    }

    /**
     * @param  callable(array<string, mixed>&): void  $mutator
     * @return array<string, mixed>|null
     */
    private function mutateState(string $operationId, callable $mutator): ?array
    {
        $key = $this->stateCacheKey();

        return Cache::lock("{$key}:lock", 15)->block(
            5,
            function () use ($key, $operationId, $mutator): ?array {
                $state = Cache::get($key);

                if (! is_array($state) || ($state['operation_id'] ?? null) !== $operationId) {
                    return null;
                }

                $mutator($state);
                $state['updated_at'] = now()->toIso8601String();
                Cache::put($key, $state, self::CacheTtlSeconds);

                return $state;
            },
        );
    }

    /**
     * @return list<array{disk: string, prefixes: list<string>}>
     */
    private function scanLocations(): array
    {
        $tenantCode = trim((string) config('payroll.tenant_code', 'factory'), '/');
        $legacyPrefix = trim((string) config('payroll.files.legacy_prefix', 'Applicants'), '/');
        $prefixes = array_values(array_unique(array_filter([
            "employees/{$tenantCode}",
            $legacyPrefix,
        ])));
        $locations = [];

        if (trim((string) config('filesystems.disks.tenant_s3.bucket')) !== '') {
            $locations[] = ['disk' => 'tenant_s3', 'prefixes' => $prefixes];
        }

        if (
            (bool) config('payroll.files.employee_document_source_fallback', true)
            && trim((string) config('filesystems.disks.payroll_s3.bucket')) !== ''
        ) {
            $locations[] = ['disk' => 'payroll_s3', 'prefixes' => $prefixes];
        }

        return $locations;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySummary(): array
    {
        return [
            'total_employees' => 0,
            'complete_employees' => 0,
            'partially_complete_employees' => 0,
            'incomplete_employees' => 0,
            'no_documents_employees' => 0,
            'employees_without_reference' => 0,
            'completion_percentage' => 0.0,
            'missing_by_type' => array_map(
                fn (array $requirement): array => [
                    ...$requirement,
                    'missing_count' => 0,
                ],
                $this->requirements(),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $snapshot
     * @return list<string>
     */
    private function companyOptions(?array $snapshot): array
    {
        return collect($snapshot['employees'] ?? [])
            ->pluck('company_name')
            ->filter(fn ($company): bool => filled($company) && $company !== '-')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function cacheScope(): string
    {
        return sha1((string) json_encode([
            'snapshot_version' => 2,
            'tenant_code' => config('payroll.tenant_code'),
            'source_bucket' => config('filesystems.disks.payroll_s3.bucket'),
            'target_bucket' => config('filesystems.disks.tenant_s3.bucket'),
            'target_root' => config('filesystems.disks.tenant_s3.root'),
            'legacy_prefix' => config('payroll.files.legacy_prefix'),
            'source_fallback' => (bool) config('payroll.files.employee_document_source_fallback', true),
            'requirements' => array_column($this->requirements(), 'key'),
        ]));
    }

    private function snapshotCacheKey(): string
    {
        return "employee_document_completeness:snapshot:{$this->cacheScope()}";
    }

    private function stateCacheKey(): string
    {
        return "employee_document_completeness:state:{$this->cacheScope()}";
    }
}
