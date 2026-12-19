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
    public function sourceUrl(ApplicantFile $file): ?string
    {
        try {
            if (config('filesystems.disks.applicant_s3.visibility', 'private') === 'private') {
                return $this->sourceDisk()->temporaryUrl($file->filename, now()->addMinutes(10));
            }

            return $this->sourceDisk()->url($file->filename);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * @return Collection<int, array{file: ApplicantFile, path: string}>
     */
    public function copyApplicantFiles(ApplicantData $applicant, Karyawan $employee, string $companyCode): Collection
    {
        $source = $this->sourceDisk();
        $destination = $this->tenantDisk();
        $copied = collect();

        foreach ($applicant->files()->orderBy('id')->get() as $applicantFile) {
            if (! $source->exists($applicantFile->filename)) {
                throw new RuntimeException("File applicant {$applicantFile->filename} tidak ditemukan.");
            }

            $extension = strtolower(pathinfo($applicantFile->filename, PATHINFO_EXTENSION)) ?: 'bin';
            $type = $applicantFile->type ?: 'lainnya';
            $path = $this->employeeFileDirectory($employee, $companyCode)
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

    public function deleteApplicantFiles(ApplicantData $applicant, string $companyCode): void
    {
        $disk = $this->sourceDisk();
        $paths = $applicant->files()->pluck('filename')->all();
        $directory = "Applicants/{$companyCode}/{$applicant->applicant_id}";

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

    private function sourceDisk(): Filesystem
    {
        return Storage::disk('applicant_s3');
    }

    private function employeeFileDirectory(Karyawan $employee, string $companyCode): string
    {
        $reference = $this->employeeReference($employee);

        return "employees/{$companyCode}/{$reference}";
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
