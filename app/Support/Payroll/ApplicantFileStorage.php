<?php

namespace App\Support\Payroll;

use App\Models\ApplicantData;
use App\Models\ApplicantFile;
use App\Models\Karyawan;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class ApplicantFileStorage
{
    /** @var array<string, string> */
    private const BUCKET_NAMES = [
        'officev2' => 'officeyfv2',
    ];

    /** @var array<string, Filesystem> */
    private array $sourceDisks = [];

    public function sourceUrl(ApplicantFile $file, string $tenantCode): ?string
    {
        try {
            $disk = $this->sourceDisk($tenantCode);

            if (config('filesystems.disks.applicant_s3.visibility', 'private') === 'private') {
                return $disk->temporaryUrl($file->filename, now()->addMinutes(10));
            }

            return $disk->url($file->filename);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @return Collection<int, array{file: ApplicantFile, path: string}>
     */
    public function copyApplicantFiles(ApplicantData $applicant, Karyawan $employee, string $tenantCode): Collection
    {
        $source = $this->sourceDisk($tenantCode);
        $destination = $this->tenantDisk();
        $copied = collect();

        foreach ($applicant->files()->orderBy('id')->get() as $applicantFile) {
            if (! $source->exists($applicantFile->filename)) {
                throw new RuntimeException("File applicant {$applicantFile->filename} tidak ditemukan.");
            }

            $extension = strtolower(pathinfo($applicantFile->filename, PATHINFO_EXTENSION)) ?: 'bin';
            $type = $applicantFile->type ?: 'lainnya';
            $path = $this->employeeFileDirectory($employee, $tenantCode)
                ."/{$type}-".Str::lower(Str::random(20)).".{$extension}";
            $stream = $source->readStream($applicantFile->filename);

            if (! is_resource($stream)) {
                throw new RuntimeException("File applicant {$applicantFile->filename} tidak dapat dibaca.");
            }

            try {
                $written = $destination->writeStream($path, $stream, [
                    'visibility' => config('payroll.files.visibility', 'private'),
                ]);
            } finally {
                fclose($stream);
            }

            if (! $written) {
                throw new RuntimeException("File applicant {$applicantFile->filename} gagal disalin.");
            }

            $copied->push(['file' => $applicantFile, 'path' => $path]);
        }

        return $copied;
    }

    public function deleteApplicantFiles(ApplicantData $applicant, string $tenantCode): void
    {
        $disk = $this->sourceDisk($tenantCode);
        $paths = $applicant->files()->pluck('filename')->all();
        $directory = "Applicants/{$tenantCode}/{$applicant->applicant_id}";

        if (! $disk->deleteDirectory($directory)) {
            throw new RuntimeException('Folder gambar applicant gagal dihapus dari bucket.');
        }

        foreach (array_filter($paths) as $path) {
            if ($disk->exists($path) && ! $disk->delete($path)) {
                throw new RuntimeException("File applicant {$path} gagal dihapus dari bucket.");
            }
        }
    }

    /**
     * @param  list<string>  $paths
     */
    public function deletePayrollPaths(array $paths): void
    {
        if ($paths === []) {
            return;
        }

        $this->tenantDisk()->delete($paths);
        Storage::disk('payroll_s3')->delete($paths);
    }

    private function sourceDisk(string $tenantCode): Filesystem
    {
        if (! isset($this->sourceDisks[$tenantCode])) {
            $name = "applicant_s3_{$tenantCode}";
            $config = config('filesystems.disks.applicant_s3');

            config(["filesystems.disks.{$name}" => array_merge($config, [
                'bucket' => self::BUCKET_NAMES[$tenantCode] ?? $tenantCode,
                'throw' => true,
            ])]);

            $this->sourceDisks[$tenantCode] = Storage::disk($name);
        }

        return $this->sourceDisks[$tenantCode];
    }

    private function employeeFileDirectory(Karyawan $employee, string $tenantCode): string
    {
        $reference = $this->employeeReference($employee);

        return "employees/{$tenantCode}/{$reference}";
    }

    private function employeeReference(Karyawan $employee): string
    {
        $reference = preg_replace(
            '/[^A-Za-z0-9_-]/',
            '_',
            trim((string) $employee->id_file_karyawan),
        );

        if ($reference === null || $reference === '') {
            throw new RuntimeException('id_file_karyawan karyawan belum tersedia.');
        }

        return $reference;
    }

    private function tenantDisk(): Filesystem
    {
        return Storage::disk('tenant_s3');
    }
}
