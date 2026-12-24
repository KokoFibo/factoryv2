<?php

namespace App\Support\Payroll;

use App\Models\EmployeeMigrationOperation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class EmployeeMigrationRetentionService
{
    public function purgeExpired(): int
    {
        $purged = 0;

        EmployeeMigrationOperation::query()
            ->where('status', 'completed')
            ->whereNotNull('purge_after_at')
            ->where('purge_after_at', '<=', now())
            ->orderBy('id')
            ->each(function (EmployeeMigrationOperation $operation) use (&$purged): void {
                $employee = DB::table('karyawans')
                    ->where('id', $operation->source_karyawan_id)
                    ->where('migration_operation_id', $operation->operation_id)
                    ->first();

                if ($employee === null) {
                    $operation->update(['status' => 'purged']);

                    return;
                }

                $sharedReference = DB::table('karyawans')
                    ->where('id', '!=', $employee->id)
                    ->where('id_file_karyawan', $employee->id_file_karyawan)
                    ->exists();

                DB::transaction(function () use ($operation, $employee): void {
                    DB::table('karyawans')->where('id', $employee->id)->delete();
                    $operation->update(['status' => 'purged']);
                });

                $this->purgeFiles($operation, $employee, $sharedReference);
                $purged++;
            });

        return $purged;
    }

    private function purgeFiles(
        EmployeeMigrationOperation $operation,
        object $employee,
        bool $sharedReference,
    ): void {
        foreach ((array) ($operation->file_manifest ?? []) as $entry) {
            $type = $entry['type'] ?? null;
            $sourceDisk = (string) ($entry['source_disk'] ?? '');
            $sourcePath = (string) ($entry['source_path'] ?? '');

            if ($sourcePath === '' || ! in_array($sourceDisk, ['tenant_s3', 'payroll_s3'], true)) {
                continue;
            }

            if ($type === 'employee_document' && $sharedReference) {
                continue;
            }

            if (
                $type === 'leave_attachment'
                && DB::table('leave_requests')->where('attachment_path', $sourcePath)->exists()
            ) {
                continue;
            }

            try {
                $disk = Storage::disk($sourceDisk);

                if ($disk->exists($sourcePath)) {
                    $disk->delete($sourcePath);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
