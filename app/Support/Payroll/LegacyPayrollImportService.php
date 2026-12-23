<?php

namespace App\Support\Payroll;

use App\Jobs\ImportLegacyPayrollGroupJob;
use App\Models\LegacyPayrollBatch;
use App\Models\LegacyPayrollImportGroup;
use App\Models\LegacyPayrollRecord;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LegacyPayrollImportService
{
    public function __construct(
        private readonly LegacyPayrollExcelParser $parser,
    ) {}

    /**
     * @param  list<UploadedFile>  $files
     */
    public function queueFiles(array $files, User $actor): LegacyPayrollImportGroup
    {
        $plans = [];
        $seenChecksums = [];

        foreach ($files as $index => $file) {
            $checksum = hash_file('sha256', $file->getRealPath());

            if ($checksum === false) {
                throw ValidationException::withMessages([
                    "files.{$index}" => "File {$file->getClientOriginalName()} tidak dapat dibaca.",
                ]);
            }

            if (isset($seenChecksums[$checksum])) {
                throw ValidationException::withMessages([
                    "files.{$index}" => "File {$file->getClientOriginalName()} duplikat dalam unggahan.",
                ]);
            }

            $seenChecksums[$checksum] = true;
            $existing = LegacyPayrollBatch::query()
                ->where('file_checksum', $checksum)
                ->first();

            if ($existing !== null && $existing->status !== LegacyPayrollBatch::STATUS_FAILED) {
                throw ValidationException::withMessages([
                    "files.{$index}" => "File {$file->getClientOriginalName()} sudah pernah diimport.",
                ]);
            }

            $plans[] = [
                'index' => $index,
                'file' => $file,
                'checksum' => $checksum,
                'failed_batch' => $existing,
            ];
        }

        $storedPaths = [];
        $storedPlans = [];

        try {
            foreach ($plans as $plan) {
                /** @var UploadedFile $file */
                $file = $plan['file'];
                $storedName = Str::uuid()->toString().'.xlsx';
                $storedPath = Storage::disk('local')->putFileAs(
                    'legacy-payroll-imports',
                    $file,
                    $storedName,
                );

                if ($storedPath === false) {
                    throw new RuntimeException('File payroll gagal disimpan ke storage.');
                }

                $storedPaths[] = $storedPath;
                $plan['stored_path'] = $storedPath;
                $storedPlans[] = $plan;
            }

            $group = DB::transaction(function () use ($storedPlans, $actor): LegacyPayrollImportGroup {
                $group = LegacyPayrollImportGroup::query()->create([
                    'imported_by' => $actor->id,
                    'total_files' => count($storedPlans),
                    'status' => LegacyPayrollImportGroup::STATUS_QUEUED,
                    'progress_percent' => 0,
                    'progress_message' => 'Menunggu queue worker.',
                ]);

                foreach ($storedPlans as $plan) {
                    /** @var LegacyPayrollBatch|null $failedBatch */
                    $failedBatch = $plan['failed_batch'];

                    if ($failedBatch !== null) {
                        $failedBatch->delete();
                    }

                    LegacyPayrollBatch::query()->create([
                        'legacy_payroll_import_group_id' => $group->id,
                        'original_filename' => $plan['file']->getClientOriginalName(),
                        'stored_path' => $plan['stored_path'],
                        'file_checksum' => $plan['checksum'],
                        'source_sheet' => LegacyPayrollExcelParser::SourceSheet,
                        'status' => LegacyPayrollBatch::STATUS_QUEUED,
                        'progress_percent' => 0,
                        'processed_rows' => 0,
                        'progress_message' => 'Menunggu antrean',
                        'imported_by' => $actor->id,
                    ]);
                }

                return $group;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);

            throw $exception;
        }

        foreach ($plans as $plan) {
            if ($plan['failed_batch'] !== null) {
                Storage::disk('local')->delete($plan['failed_batch']->stored_path);
            }
        }

        ImportLegacyPayrollGroupJob::dispatch($group->id);

        return $group->load('batches');
    }

    public function processGroup(int $groupId): LegacyPayrollImportGroup
    {
        $group = LegacyPayrollImportGroup::query()->findOrFail($groupId);

        if (in_array($group->status, [
            LegacyPayrollImportGroup::STATUS_COMPLETED,
            LegacyPayrollImportGroup::STATUS_PARTIAL,
            LegacyPayrollImportGroup::STATUS_FAILED,
        ], true)) {
            return $group;
        }

        $group->update([
            'status' => LegacyPayrollImportGroup::STATUS_PROCESSING,
            'started_at' => now(),
            'completed_at' => null,
            'error_message' => null,
            'progress_message' => 'Memulai proses import.',
        ]);
        $batches = $group->batches()->orderBy('id')->get();
        $totalFiles = $batches->count();
        $completedFiles = 0;
        $failedFiles = 0;
        $processedFiles = 0;
        $lastError = null;

        foreach ($batches as $batch) {
            if (in_array($batch->status, [
                LegacyPayrollBatch::STATUS_COMPLETED,
                LegacyPayrollBatch::STATUS_SUPERSEDED,
            ], true)) {
                $completedFiles++;
                $processedFiles++;
                $this->finishGroupFile(
                    $group,
                    $processedFiles,
                    $completedFiles,
                    $failedFiles,
                    $batch->original_filename,
                );

                continue;
            }

            $this->updateGroupProgress(
                $group,
                $processedFiles,
                0,
                $batch->original_filename,
            );

            try {
                $this->process($batch->id, $group, $processedFiles);
                $completedFiles++;
            } catch (Throwable $exception) {
                $failedFiles++;
                $lastError = $exception->getMessage();
            }

            $processedFiles++;
            $this->finishGroupFile(
                $group,
                $processedFiles,
                $completedFiles,
                $failedFiles,
                $batch->original_filename,
            );
        }

        $status = match (true) {
            $totalFiles > 0 && $failedFiles === 0 => LegacyPayrollImportGroup::STATUS_COMPLETED,
            $completedFiles > 0 => LegacyPayrollImportGroup::STATUS_PARTIAL,
            default => LegacyPayrollImportGroup::STATUS_FAILED,
        };
        $message = match ($status) {
            LegacyPayrollImportGroup::STATUS_COMPLETED => $totalFiles === 1
                ? 'Excel berhasil diimport.'
                : "Bulk import selesai: {$completedFiles} file berhasil diimport.",
            LegacyPayrollImportGroup::STATUS_PARTIAL => "Import selesai: {$completedFiles} file berhasil, {$failedFiles} gagal.",
            default => 'Import gagal: seluruh file gagal diproses.',
        };

        $group->update([
            'processed_files' => $processedFiles,
            'completed_files' => $completedFiles,
            'failed_files' => $failedFiles,
            'progress_percent' => 100,
            'status' => $status,
            'current_filename' => null,
            'progress_message' => $message,
            'error_message' => $lastError !== null ? Str::limit($lastError, 2000) : null,
            'completed_at' => now(),
        ]);

        return $group->refresh();
    }

    public function process(
        int $batchId,
        ?LegacyPayrollImportGroup $group = null,
        int $finishedFiles = 0,
    ): LegacyPayrollBatch {
        $batch = LegacyPayrollBatch::query()->findOrFail($batchId);

        if (in_array($batch->status, [
            LegacyPayrollBatch::STATUS_COMPLETED,
            LegacyPayrollBatch::STATUS_SUPERSEDED,
        ], true)) {
            return $batch;
        }

        $batch->update([
            'status' => LegacyPayrollBatch::STATUS_PROCESSING,
            'progress_percent' => 5,
            'processed_rows' => 0,
            'progress_message' => 'Membaca workbook',
            'started_at' => now(),
            'completed_at' => null,
            'error_message' => null,
        ]);

        if ($group !== null) {
            $this->updateGroupProgress($group, $finishedFiles, 5, $batch->original_filename);
        }

        try {
            $path = Storage::disk('local')->path($batch->stored_path);
            $parsed = $this->parser->parse(
                $path,
                function (int $processedRows, int $totalRows) use (
                    $batch,
                    $group,
                    $finishedFiles,
                ): void {
                    $progress = 5 + (int) floor(($processedRows / max(1, $totalRows)) * 45);
                    LegacyPayrollBatch::query()
                        ->whereKey($batch->id)
                        ->where('status', LegacyPayrollBatch::STATUS_PROCESSING)
                        ->update([
                            'progress_percent' => $progress,
                            'processed_rows' => $processedRows,
                            'progress_message' => "Membaca baris {$processedRows} dari {$totalRows}",
                            'updated_at' => now(),
                        ]);

                    if ($group !== null) {
                        $this->updateGroupProgress(
                            $group,
                            $finishedFiles,
                            $progress,
                            $batch->original_filename,
                        );
                    }
                },
            );
            LegacyPayrollBatch::query()
                ->whereKey($batch->id)
                ->where('status', LegacyPayrollBatch::STATUS_PROCESSING)
                ->update([
                    'progress_percent' => 60,
                    'processed_rows' => $parsed['row_count'],
                    'progress_message' => 'Menyimpan data payroll',
                    'updated_at' => now(),
                ]);

            if ($group !== null) {
                $this->updateGroupProgress($group, $finishedFiles, 60, $batch->original_filename);
            }

            $removedStoredPaths = Cache::lock('legacy-payroll-period:'.$parsed['period_month'], 120)
                ->block(30, function () use ($batch, $parsed): array {
                    return DB::transaction(function () use ($batch, $parsed): array {
                        $lockedBatch = LegacyPayrollBatch::query()
                            ->lockForUpdate()
                            ->findOrFail($batch->id);

                        if ($lockedBatch->status === LegacyPayrollBatch::STATUS_COMPLETED) {
                            return [];
                        }

                        $replacedBatches = LegacyPayrollBatch::query()
                            ->where('period_month', $parsed['period_month'])
                            ->where('id', '!=', $lockedBatch->id)
                            ->whereIn('status', [
                                LegacyPayrollBatch::STATUS_COMPLETED,
                                LegacyPayrollBatch::STATUS_SUPERSEDED,
                            ])
                            ->get(['id', 'stored_path']);
                        $removedStoredPaths = $replacedBatches
                            ->pluck('stored_path')
                            ->filter()
                            ->values()
                            ->all();

                        if ($replacedBatches->isNotEmpty()) {
                            LegacyPayrollBatch::query()
                                ->whereIn('id', $replacedBatches->pluck('id')->all())
                                ->delete();
                        }

                        LegacyPayrollRecord::query()
                            ->where('legacy_payroll_batch_id', $lockedBatch->id)
                            ->delete();

                        $timestamp = now();
                        $rows = [];

                        foreach ($parsed['records'] as $record) {
                            $rows[] = [
                                'legacy_payroll_batch_id' => $lockedBatch->id,
                                'source_row_number' => $record['source_row_number'],
                                'legacy_employee_id' => $record['legacy_employee_id'],
                                'employee_name' => $record['employee_name'],
                                'bank_name' => $record['bank_name'],
                                'bank_account_number' => $this->encryptNullable(
                                    $record['bank_account_number'],
                                ),
                                'position_name' => $record['position_name'],
                                'company_name' => $record['company_name'],
                                'directorate_name' => $record['directorate_name'],
                                'department_name' => $record['department_name'],
                                'payroll_method' => $record['payroll_method'],
                                'employment_status' => $record['employment_status'],
                                'ptkp' => $record['ptkp'],
                                'ter' => $record['ter'],
                                'rate_percent' => $record['rate_percent'],
                                'taxable_income' => $record['taxable_income'],
                                'source_pph21' => $record['source_pph21'],
                                'summary_pph21' => $record['summary_pph21'],
                                'calculated_pph21' => $record['calculated_pph21'],
                                'pph21_difference' => $record['pph21_difference'],
                                'net_total' => $record['net_total'],
                                'validation_status' => $record['validation_status'],
                                'validation_notes' => $record['validation_notes'],
                                'nik' => $this->encryptNullable($record['nik']),
                                'npwp' => $this->encryptNullable($record['npwp']),
                                'payload' => json_encode($record['payload'], JSON_THROW_ON_ERROR),
                                'created_at' => $timestamp,
                                'updated_at' => $timestamp,
                            ];
                        }

                        foreach (array_chunk($rows, 500) as $chunk) {
                            DB::table('legacy_payroll_records')->insert($chunk);
                        }

                        $paidAt = now();
                        $lockedBatch->update([
                            'period_month' => $parsed['period_month'],
                            'status' => LegacyPayrollBatch::STATUS_COMPLETED,
                            'is_paid' => true,
                            'paid_at' => $paidAt,
                            'row_count' => $parsed['row_count'],
                            'employee_count' => $parsed['employee_count'],
                            'total_salary' => $parsed['total_salary'],
                            'pph21_total' => $parsed['pph21_total'],
                            'calculated_pph21_total' => $parsed['calculated_pph21_total'],
                            'progress_percent' => 100,
                            'processed_rows' => $parsed['row_count'],
                            'progress_message' => 'Selesai / Dibayar',
                            'error_message' => null,
                            'completed_at' => $paidAt,
                        ]);

                        return $removedStoredPaths;
                    });
                });

            if ($removedStoredPaths !== []) {
                Storage::disk('local')->delete($removedStoredPaths);
            }

            return $batch->refresh();
        } catch (Throwable $exception) {
            $this->markFailed($batchId, $exception);

            throw $exception;
        }
    }

    public function markGroupFailed(int $groupId, Throwable $exception): void
    {
        LegacyPayrollImportGroup::query()
            ->whereKey($groupId)
            ->whereNotIn('status', [
                LegacyPayrollImportGroup::STATUS_COMPLETED,
                LegacyPayrollImportGroup::STATUS_PARTIAL,
                LegacyPayrollImportGroup::STATUS_FAILED,
            ])
            ->update([
                'status' => LegacyPayrollImportGroup::STATUS_FAILED,
                'progress_message' => 'Import gagal.',
                'error_message' => Str::limit($exception->getMessage(), 2000),
                'current_filename' => null,
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function markFailed(int $batchId, Throwable $exception): void
    {
        LegacyPayrollBatch::query()
            ->whereKey($batchId)
            ->where('status', '!=', LegacyPayrollBatch::STATUS_COMPLETED)
            ->update([
                'status' => LegacyPayrollBatch::STATUS_FAILED,
                'progress_message' => 'Gagal diproses',
                'error_message' => Str::limit($exception->getMessage(), 2000),
                'completed_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function updateGroupProgress(
        LegacyPayrollImportGroup $group,
        int $processedFiles,
        int $batchProgress,
        string $filename,
    ): void {
        $totalFiles = max(1, (int) $group->total_files);
        $progress = (int) floor(
            (($processedFiles + ($batchProgress / 100)) / $totalFiles) * 100,
        );

        LegacyPayrollImportGroup::query()
            ->whereKey($group->id)
            ->where('status', LegacyPayrollImportGroup::STATUS_PROCESSING)
            ->update([
                'progress_percent' => min(100, $progress),
                'current_filename' => $filename,
                'progress_message' => "Memproses {$filename} ({$batchProgress}%)",
                'updated_at' => now(),
            ]);
    }

    private function finishGroupFile(
        LegacyPayrollImportGroup $group,
        int $processedFiles,
        int $completedFiles,
        int $failedFiles,
        string $filename,
    ): void {
        $totalFiles = max(1, (int) $group->total_files);
        $progress = min(100, (int) floor(($processedFiles / $totalFiles) * 100));

        LegacyPayrollImportGroup::query()
            ->whereKey($group->id)
            ->update([
                'processed_files' => $processedFiles,
                'completed_files' => $completedFiles,
                'failed_files' => $failedFiles,
                'progress_percent' => $progress,
                'current_filename' => $filename,
                'progress_message' => "{$processedFiles} dari {$totalFiles} file selesai diproses.",
                'updated_at' => now(),
            ]);
    }

    private function encryptNullable(?string $value): ?string
    {
        return $value === null || $value === ''
            ? null
            : Crypt::encryptString($value);
    }
}
