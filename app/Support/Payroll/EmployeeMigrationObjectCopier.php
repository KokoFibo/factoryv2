<?php

namespace App\Support\Payroll;

use App\Models\Karyawan;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class EmployeeMigrationObjectCopier
{
    /**
     * @return array{manifest: list<array<string, mixed>>, fingerprint: string}
     */
    public function copy(Karyawan $employee, string $targetTenantCode, Filesystem $target): array
    {
        $manifest = [];
        $reference = $this->reference($employee);

        if ($reference !== null) {
            foreach ($this->employeeDocumentCandidates($reference, $targetTenantCode) as $targetPath => $candidates) {
                $checksums = [];

                foreach ($candidates as $candidate) {
                    $checksums[$this->checksum($candidate['disk'], $candidate['path'])] = true;
                }

                if (count($checksums) > 1) {
                    throw new RuntimeException("Dokumen {$reference} memiliki isi berbeda pada path yang sama.");
                }

                $candidate = $candidates[0];
                $checksum = array_key_first($checksums);
                $size = (int) $candidate['disk']->size($candidate['path']);
                $created = $this->copyObject($candidate['disk'], $candidate['path'], $target, $targetPath, $checksum);
                $manifest[] = [
                    'type' => 'employee_document',
                    'source_disk' => $candidate['disk_name'],
                    'source_path' => $candidate['path'],
                    'target_path' => $targetPath,
                    'checksum' => $checksum,
                    'size' => $size,
                    'created' => $created,
                ];
            }
        }

        $attachments = DB::table('leave_requests')
            ->where('karyawan_id', $employee->id)
            ->whereNotNull('attachment_path')
            ->where('attachment_path', '!=', '')
            ->pluck('attachment_path');

        foreach ($attachments->unique() as $path) {
            $candidates = $this->attachmentCandidates((string) $path);

            if ($candidates === []) {
                throw new RuntimeException("Lampiran cuti {$path} tidak ditemukan pada storage sumber.");
            }

            $checksums = [];

            foreach ($candidates as $candidate) {
                $checksums[$this->checksum($candidate['disk'], $candidate['path'])] = true;
            }

            if (count($checksums) > 1) {
                throw new RuntimeException("Lampiran cuti {$path} memiliki isi berbeda antar-storage sumber.");
            }

            $candidate = $candidates[0];
            $checksum = array_key_first($checksums);
            $size = (int) $candidate['disk']->size($candidate['path']);
            $created = $this->copyObject($candidate['disk'], $candidate['path'], $target, (string) $path, $checksum);
            $manifest[] = [
                'type' => 'leave_attachment',
                'source_disk' => $candidate['disk_name'],
                'source_path' => $candidate['path'],
                'target_path' => (string) $path,
                'checksum' => $checksum,
                'size' => $size,
                'created' => $created,
            ];
        }

        return [
            'manifest' => $manifest,
            'fingerprint' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $manifest
     */
    public function cleanupCreatedFiles(array $manifest, Filesystem $target): void
    {
        foreach ($manifest as $entry) {
            if (($entry['created'] ?? false) === true && $target->exists((string) $entry['target_path'])) {
                $target->delete((string) $entry['target_path']);
            }
        }
    }

    /**
     * @return array<string, list<array{disk_name: string, disk: Filesystem, path: string}>>
     */
    private function employeeDocumentCandidates(string $reference, string $targetTenantCode): array
    {
        $sourceDisks = $this->sourceDisks();
        $sourcePrefix = trim((string) config('payroll.files.legacy_prefix', 'Applicants'), '/');
        $sourceTenant = trim((string) config('payroll.tenant_code', 'factoryv2'), '/');
        $directories = array_values(array_unique([
            "employees/{$sourceTenant}/{$reference}",
            "{$sourcePrefix}/{$reference}",
            "{$sourcePrefix}/{$sourceTenant}/{$reference}",
        ]));
        $candidates = [];

        foreach ($sourceDisks as $diskName => $disk) {
            foreach ($directories as $directory) {
                foreach ($disk->allFiles($directory) as $path) {
                    $relative = ltrim(substr($path, strlen($directory)), '/');

                    if ($relative === '' || str_contains($relative, '..')) {
                        continue;
                    }

                    $targetPath = "employees/{$targetTenantCode}/{$reference}/{$relative}";
                    $candidates[$targetPath][] = [
                        'disk_name' => $diskName,
                        'disk' => $disk,
                        'path' => $path,
                    ];
                }
            }
        }

        return $candidates;
    }

    /**
     * @return list<array{disk_name: string, disk: Filesystem, path: string}>
     */
    private function attachmentCandidates(string $path): array
    {
        $candidates = [];

        foreach ($this->sourceDisks() as $diskName => $disk) {
            if ($disk->exists($path)) {
                $candidates[] = [
                    'disk_name' => $diskName,
                    'disk' => $disk,
                    'path' => $path,
                ];
            }
        }

        return $candidates;
    }

    /**
     * @return array<string, Filesystem>
     */
    private function sourceDisks(): array
    {
        $disks = ['tenant_s3' => Storage::disk('tenant_s3')];

        try {
            $disks['payroll_s3'] = Storage::disk('payroll_s3');
        } catch (Throwable) {
            //
        }

        return $disks;
    }

    private function copyObject(
        Filesystem $source,
        string $sourcePath,
        Filesystem $target,
        string $targetPath,
        string $expectedChecksum,
    ): bool {
        if ($target->exists($targetPath)) {
            if ($this->checksum($target, $targetPath) !== $expectedChecksum) {
                throw new RuntimeException("File tujuan {$targetPath} sudah ada dengan isi berbeda.");
            }

            return false;
        }

        $stream = $source->readStream($sourcePath);

        if (! is_resource($stream)) {
            throw new RuntimeException("File sumber {$sourcePath} tidak dapat dibaca.");
        }

        try {
            if (! $target->writeStream($targetPath, $stream)) {
                throw new RuntimeException("File {$targetPath} gagal disalin.");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($this->checksum($target, $targetPath) !== $expectedChecksum) {
            $target->delete($targetPath);

            throw new RuntimeException("Verifikasi checksum file {$targetPath} gagal.");
        }

        return true;
    }

    private function checksum(Filesystem $disk, string $path): string
    {
        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException("File {$path} tidak dapat dibaca untuk verifikasi.");
        }

        $context = hash_init('sha256');

        try {
            hash_update_stream($context, $stream);
        } finally {
            fclose($stream);
        }

        return hash_final($context);
    }

    private function reference(Karyawan $employee): ?string
    {
        $reference = preg_replace('/[^A-Za-z0-9_-]/', '_', trim((string) $employee->id_file_karyawan));

        return $reference === null || $reference === '' ? null : $reference;
    }
}
