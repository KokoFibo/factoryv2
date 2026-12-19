<?php

namespace App\Support\Payroll;

use App\Jobs\CopyEmployeeDocumentsJob;
use App\Models\Karyawan;
use App\Support\TenantScope;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class EmployeeDocumentCopyService
{
    private const CacheTtlSeconds = 604800;

    private const EmployeeChunkSize = 10;

    private const MaxFailureEntries = 50;

    private const StaleAfterSeconds = 900;

    public const StatusNever = 'never';

    public const StatusQueued = 'queued';

    public const StatusRunning = 'running';

    public const StatusCompleted = 'completed';

    public const StatusCompletedWithErrors = 'completed_with_errors';

    public const StatusFailed = 'failed';

    public function __construct(
        private readonly EmployeeDocumentStorage $documents,
        private readonly EmployeeDocumentObjectCopier $copier,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $configuration = $this->configuration();
        $cached = Cache::get($this->statusCacheKey($configuration));
        $status = array_replace(
            $this->defaultStatus($configuration),
            is_array($cached) ? $cached : [],
        );
        $status['configuration'] = $configuration;

        $active = in_array($status['status'], [
            self::StatusQueued,
            self::StatusRunning,
        ], true);
        $updatedAt = is_string($status['updated_at'] ?? null)
            ? strtotime($status['updated_at'])
            : false;
        $stalled = $active
            && ($updatedAt === false || $updatedAt < now()->subSeconds(self::StaleAfterSeconds)->timestamp);

        $status['stalled'] = $stalled;
        $status['is_active'] = $active && ! $stalled;

        return $status;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function start(): array
    {
        $configuration = $this->configuration();

        if (! $configuration['ready']) {
            throw ValidationException::withMessages([
                'employee_document_copy' => (string) $configuration['error'],
            ]);
        }

        $existing = $this->status();

        if ($existing['is_active']) {
            throw ValidationException::withMessages([
                'employee_document_copy' => 'Proses copy dokumen karyawan masih berjalan. Tunggu hingga selesai.',
            ]);
        }

        $employees = Karyawan::query()
            ->withoutGlobalScope(TenantScope::class)
            ->orderBy('id')
            ->get(['id', 'id_file_karyawan']);
        $eligibleIds = [];
        $seenReferences = [];
        $employeesWithoutReference = 0;
        $duplicateReferences = 0;

        foreach ($employees as $employee) {
            $reference = $this->documents->referenceFor($employee);

            if ($reference === null) {
                $employeesWithoutReference++;

                continue;
            }

            if (isset($seenReferences[$reference])) {
                $duplicateReferences++;

                continue;
            }

            $seenReferences[$reference] = true;
            $eligibleIds[] = (int) $employee->id;
        }

        $now = now()->toIso8601String();
        $operationId = (string) Str::uuid();
        $baselineProcessed = $employeesWithoutReference + $duplicateReferences;
        $status = array_replace($this->defaultStatus($configuration), [
            'operation_id' => $operationId,
            'status' => $eligibleIds === [] ? self::StatusCompleted : self::StatusQueued,
            'started_at' => $now,
            'finished_at' => $eligibleIds === [] ? $now : null,
            'updated_at' => $now,
            'total_employees' => $employees->count(),
            'eligible_employees' => count($eligibleIds),
            'processed_employees' => $baselineProcessed,
            'baseline_processed_employees' => $baselineProcessed,
            'employees_without_reference' => $employeesWithoutReference,
            'duplicate_references' => $duplicateReferences,
            'configuration' => $configuration,
        ]);

        Cache::put(
            $this->statusCacheKey($configuration),
            $status,
            self::CacheTtlSeconds,
        );

        if ($eligibleIds === []) {
            return $this->status();
        }

        $jobs = collect($eligibleIds)
            ->chunk(self::EmployeeChunkSize)
            ->map(fn ($ids): CopyEmployeeDocumentsJob => new CopyEmployeeDocumentsJob(
                $operationId,
                $ids->values()->map(fn ($id): int => (int) $id)->all(),
            ))
            ->all();

        try {
            $batch = Bus::batch($jobs)
                ->name("Copy dokumen karyawan {$configuration['tenant_code']}")
                ->allowFailures(function (Batch $batch, Throwable $exception) use ($operationId): void {
                    app(self::class)->recordBatchFailure($operationId, $exception);
                })
                ->finally(function (Batch $batch) use ($operationId): void {
                    app(self::class)->finishBatch($operationId, (int) $batch->failedJobs);
                })
                ->dispatch();

            $updated = $this->mutateStatus(
                $operationId,
                function (array &$status) use ($batch): void {
                    $status['batch_id'] = $batch->id;
                },
            );

            return $updated ?? $this->status();
        } catch (Throwable $exception) {
            $this->mutateStatus(
                $operationId,
                function (array &$status) use ($exception): void {
                    $status['status'] = self::StatusFailed;
                    $status['finished_at'] = now()->toIso8601String();
                    $this->pushFailure($status, [
                        'type' => 'job',
                        'path' => null,
                        'employee' => null,
                        'message' => mb_substr($exception->getMessage(), 0, 500),
                    ]);
                },
            );

            throw ValidationException::withMessages([
                'employee_document_copy' => 'Proses copy gagal dijadwalkan: '.$exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  list<int>  $employeeIds
     */
    public function copyEmployeeChunk(
        string $operationId,
        array $employeeIds,
    ): void {
        $configuration = $this->configuration();

        if (! $configuration['ready']) {
            throw new RuntimeException((string) $configuration['error']);
        }

        $current = Cache::get($this->statusCacheKey($configuration));

        if (! is_array($current) || ($current['operation_id'] ?? null) !== $operationId) {
            return;
        }

        $this->mutateStatus(
            $operationId,
            function (array &$status): void {
                $status['status'] = self::StatusRunning;
            },
        );

        $source = Storage::disk('payroll_s3');
        $target = Storage::disk('tenant_s3');
        $employees = Karyawan::query()
            ->withoutGlobalScope(TenantScope::class)
            ->whereIn('id', $employeeIds)
            ->orderBy('id')
            ->get(['id', 'nama', 'id_file_karyawan']);
        $metrics = [
            'processed_employees' => count($employeeIds),
            'employees_with_documents' => 0,
            'documents_found' => 0,
            'copied' => 0,
            'skipped' => 0,
            'conflicts' => 0,
            'failed' => 0,
            'failures' => [],
        ];

        foreach ($employees as $employee) {
            $reference = $this->documents->referenceFor($employee);

            if ($reference === null) {
                continue;
            }

            $paths = $this->documents->sourceDocumentPathsFor($employee);
            $targetDirectory = $this->documents->canonicalDirectoryFor($employee);

            if ($paths !== []) {
                $metrics['employees_with_documents']++;
            }

            foreach ($paths as $relativePath => $sourcePaths) {
                $targetPath = "{$targetDirectory}/{$relativePath}";
                $metrics['documents_found']++;
                $sourceSizes = collect($sourcePaths)
                    ->map(fn (string $sourcePath): int => (int) $source->size($sourcePath));

                if ($sourceSizes->unique()->count() > 1) {
                    $metrics['conflicts']++;
                    $metrics['failures'][] = [
                        'type' => 'conflict',
                        'path' => $targetPath,
                        'employee' => $employee->nama,
                        'message' => 'Nama file yang sama ditemukan di beberapa folder sumber dengan ukuran berbeda: '
                            .implode(', ', $sourcePaths)
                            .'. File tidak disalin.',
                    ];

                    continue;
                }

                $sourcePath = $sourcePaths[0];
                $sourceSize = $sourceSizes->first();

                if ($target->exists($targetPath)) {
                    $targetSize = (int) $target->size($targetPath);

                    if ($targetSize === $sourceSize) {
                        $metrics['skipped']++;
                    } else {
                        $metrics['conflicts']++;
                        $metrics['failures'][] = [
                            'type' => 'conflict',
                            'path' => $targetPath,
                            'employee' => $employee->nama,
                            'message' => "File tujuan sudah ada dengan ukuran berbeda dan tidak ditimpa. Sumber: {$sourcePath}.",
                        ];
                    }

                    continue;
                }

                try {
                    $copied = $this->copier->copy($sourcePath, $targetPath);
                } catch (Throwable $exception) {
                    $metrics['failed']++;
                    $metrics['failures'][] = [
                        'type' => 'copy',
                        'path' => $targetPath,
                        'employee' => $employee->nama,
                        'message' => mb_substr($exception->getMessage(), 0, 500),
                    ];

                    continue;
                }

                if (! $copied || ! $target->exists($targetPath)) {
                    $metrics['failed']++;
                    $metrics['failures'][] = [
                        'type' => 'copy',
                        'path' => $targetPath,
                        'employee' => $employee->nama,
                        'message' => 'File tidak ditemukan di bucket tenant setelah proses copy.',
                    ];

                    continue;
                }

                if ((int) $target->size($targetPath) !== $sourceSize) {
                    $metrics['failed']++;
                    $metrics['failures'][] = [
                        'type' => 'copy',
                        'path' => $targetPath,
                        'employee' => $employee->nama,
                        'message' => 'Ukuran file di bucket tenant berbeda dengan sumber.',
                    ];

                    continue;
                }

                $metrics['copied']++;
            }

            $this->documents->forgetFor($employee);
        }

        $this->recordChunkResult($operationId, $metrics);
    }

    public function recordBatchFailure(string $operationId, Throwable $exception): void
    {
        $this->mutateStatus(
            $operationId,
            function (array &$status) use ($exception): void {
                $status['batch_failed_jobs'] = (int) ($status['batch_failed_jobs'] ?? 0) + 1;
                $this->pushFailure($status, [
                    'type' => 'job',
                    'path' => null,
                    'employee' => null,
                    'message' => mb_substr($exception->getMessage(), 0, 500),
                ]);
            },
        );
    }

    public function finishBatch(string $operationId, int $failedJobs): void
    {
        $this->mutateStatus(
            $operationId,
            function (array &$status) use ($failedJobs): void {
                $status['batch_failed_jobs'] = max(
                    (int) ($status['batch_failed_jobs'] ?? 0),
                    $failedJobs,
                );

                if ($status['finished_at'] !== null) {
                    if (
                        $failedJobs > 0
                        && in_array($status['status'], [
                            self::StatusCompleted,
                            self::StatusCompletedWithErrors,
                        ], true)
                    ) {
                        $status['status'] = self::StatusCompletedWithErrors;
                    }

                    return;
                }

                $hasProgress = (int) $status['processed_employees'] > (int) $status['baseline_processed_employees']
                    || (int) $status['copied'] > 0
                    || (int) $status['skipped'] > 0;
                $hasErrors = $failedJobs > 0
                    || (int) $status['failed'] > 0
                    || (int) $status['conflicts'] > 0;

                $status['status'] = $hasErrors
                    ? ($hasProgress ? self::StatusCompletedWithErrors : self::StatusFailed)
                    : self::StatusCompleted;
                $status['finished_at'] = now()->toIso8601String();
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function configuration(): array
    {
        $tenantCode = trim((string) config('payroll.tenant_code'));
        $sourceBucket = trim((string) config('filesystems.disks.payroll_s3.bucket'));
        $targetBucket = trim((string) config('filesystems.disks.tenant_s3.bucket'));
        $targetRoot = trim((string) config('filesystems.disks.tenant_s3.root'), '/');
        $error = null;

        if ($tenantCode === '') {
            $error = 'TENANT_CODE belum dikonfigurasi.';
        } elseif ($sourceBucket === '') {
            $error = 'SOURCE_AWS_BUCKET belum dikonfigurasi.';
        } elseif ($targetBucket === '') {
            $error = 'TENANT_AWS_BUCKET belum dikonfigurasi.';
        } elseif ($sourceBucket === $targetBucket && $targetRoot === '') {
            $error = 'Bucket sumber dan tujuan tidak boleh sama tanpa prefix tenant.';
        }

        return [
            'tenant_code' => $tenantCode,
            'source_bucket' => $sourceBucket,
            'target_bucket' => $targetBucket,
            'target_prefix' => $targetRoot,
            'source_fallback_enabled' => (bool) config(
                'payroll.files.employee_document_source_fallback',
                true,
            ),
            'ready' => $error === null,
            'error' => $error,
        ];
    }

    /**
     * @param  array<string, mixed>  $configuration
     * @return array<string, mixed>
     */
    private function defaultStatus(array $configuration): array
    {
        return [
            'operation_id' => null,
            'batch_id' => null,
            'status' => self::StatusNever,
            'tenant_code' => $configuration['tenant_code'],
            'source_bucket' => $configuration['source_bucket'],
            'target_bucket' => $configuration['target_bucket'],
            'target_prefix' => $configuration['target_prefix'],
            'started_at' => null,
            'finished_at' => null,
            'updated_at' => null,
            'total_employees' => 0,
            'eligible_employees' => 0,
            'processed_employees' => 0,
            'baseline_processed_employees' => 0,
            'employees_without_reference' => 0,
            'duplicate_references' => 0,
            'employees_with_documents' => 0,
            'documents_found' => 0,
            'copied' => 0,
            'skipped' => 0,
            'conflicts' => 0,
            'failed' => 0,
            'batch_failed_jobs' => 0,
            'failures' => [],
            'configuration' => $configuration,
            'is_active' => false,
            'stalled' => false,
        ];
    }

    /**
     * @param  array<string, mixed>  $configuration
     */
    private function statusCacheKey(array $configuration): string
    {
        return 'employee_document_copy:'.sha1(implode('|', [
            (string) $configuration['tenant_code'],
            (string) $configuration['source_bucket'],
            (string) $configuration['target_bucket'],
            (string) $configuration['target_prefix'],
        ]));
    }

    /**
     * @param  callable(array<string, mixed>&): void  $mutator
     * @return array<string, mixed>|null
     */
    private function mutateStatus(string $operationId, callable $mutator): ?array
    {
        $key = $this->statusCacheKey($this->configuration());

        return Cache::lock("{$key}:lock", 30)->block(
            10,
            function () use ($key, $operationId, $mutator): ?array {
                $status = Cache::get($key);

                if (! is_array($status) || ($status['operation_id'] ?? null) !== $operationId) {
                    return null;
                }

                $mutator($status);
                $status['updated_at'] = now()->toIso8601String();
                Cache::put($key, $status, self::CacheTtlSeconds);

                return $status;
            },
        );
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function recordChunkResult(string $operationId, array $metrics): void
    {
        $this->mutateStatus(
            $operationId,
            function (array &$status) use ($metrics): void {
                $status['status'] = self::StatusRunning;

                foreach ([
                    'processed_employees',
                    'employees_with_documents',
                    'documents_found',
                    'copied',
                    'skipped',
                    'conflicts',
                    'failed',
                ] as $field) {
                    $status[$field] = (int) ($status[$field] ?? 0) + (int) ($metrics[$field] ?? 0);
                }

                foreach ($metrics['failures'] as $failure) {
                    $this->pushFailure($status, $failure);
                }

                if (
                    $status['finished_at'] === null
                    && (int) $status['processed_employees'] >= (int) $status['total_employees']
                ) {
                    $status['status'] = (
                        (int) $status['failed'] > 0
                        || (int) $status['conflicts'] > 0
                        || (int) $status['batch_failed_jobs'] > 0
                    )
                        ? self::StatusCompletedWithErrors
                        : self::StatusCompleted;
                    $status['finished_at'] = now()->toIso8601String();
                }
            },
        );
    }

    /**
     * @param  array<string, mixed>  $status
     * @param  array{type: string, path: string|null, employee: string|null, message: string}  $failure
     */
    private function pushFailure(array &$status, array $failure): void
    {
        $status['failures'] = array_slice(
            [
                ...(is_array($status['failures'] ?? null) ? $status['failures'] : []),
                $failure,
            ],
            0,
            self::MaxFailureEntries,
        );
    }
}
