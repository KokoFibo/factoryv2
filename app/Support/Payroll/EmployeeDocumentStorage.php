<?php

namespace App\Support\Payroll;

use App\Models\Karyawan;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class EmployeeDocumentStorage
{
    private const CacheLayoutVersion = 'employees-v1';

    /**
     * @var array<string, string>
     */
    private const FilenameTypeAliases = [
        'kartu-keluarga' => 'kk',
        'kartu_keluarga' => 'kk',
        'pas-foto' => 'pasfoto',
        'pas_foto' => 'pasfoto',
        'transkrip-nilai' => 'nilai',
        'transkrip_nilai' => 'nilai',
    ];

    /**
     * @return list<array{
     *     id: string,
     *     type: string,
     *     type_label: string,
     *     original_name: string,
     *     mime_type: string,
     *     file_size: int|null,
     *     url: string|null,
     *     source: string,
     *     editable: bool
     * }>
     */
    public function listFor(Karyawan $employee): array
    {
        $reference = $this->requireReference($employee);

        return Cache::remember(
            $this->cacheKey($reference),
            now()->addMinutes(5),
            function () use ($reference): array {
                $paths = [];

                foreach ($this->readDisks() as $source => $disk) {
                    $directories = $source === 'tenant_bucket'
                        ? $this->tenantDirectories($reference)
                        : $this->sourceDirectories($reference);

                    foreach ($directories as $directory) {
                        foreach ($disk->allFiles($directory) as $path) {
                            $relativePath = $this->relativePathInDirectory($directory, $path);

                            if ($relativePath === null || isset($paths[$relativePath])) {
                                continue;
                            }

                            $paths[$relativePath] = [$disk, $source, $path];
                        }
                    }
                }

                $documents = collect($paths)
                    ->map(fn (array $entry): array => $this->documentMetadata(
                        $entry[0],
                        $entry[2],
                        $entry[1],
                    ))
                    ->values()
                    ->all();
                usort(
                    $documents,
                    fn (array $left, array $right): int => [$left['type'], $left['original_name']]
                        <=> [$right['type'], $right['original_name']],
                );

                return $documents;
            },
        );
    }

    public function countByType(Karyawan $employee, string $type): int
    {
        return collect($this->listFor($employee))
            ->where('type', $type)
            ->count();
    }

    public function forgetFor(Karyawan $employee): void
    {
        $reference = $this->referenceFor($employee);

        if ($reference === null) {
            return;
        }

        Cache::forget($this->cacheKey($reference));
    }

    public function deleteFor(Karyawan $employee, string $path): bool
    {
        $reference = $this->referenceFor($employee);

        if ($reference === null) {
            return false;
        }

        $relativePath = $this->relativePathForEmployee($reference, $path);

        if ($relativePath === null) {
            return false;
        }

        $found = false;

        foreach ($this->mutationDisks() as $source => $disk) {
            $directories = $source === 'tenant_bucket'
                ? $this->tenantDirectories($reference)
                : $this->sourceDirectories($reference);

            foreach ($directories as $directory) {
                $candidate = "{$directory}/{$relativePath}";

                if (! $disk->exists($candidate)) {
                    continue;
                }

                $found = true;

                if (! $disk->delete($candidate)) {
                    return false;
                }
            }
        }

        if (! $found) {
            return false;
        }

        $this->forgetFor($employee);

        return true;
    }

    /**
     * @return array{
     *     id: string,
     *     type: string,
     *     type_label: string,
     *     original_name: string,
     *     mime_type: string,
     *     file_size: int|null,
     *     url: string|null,
     *     source: string,
     *     editable: bool
     * }
     */
    public function store(
        UploadedFile $upload,
        string $type,
        Karyawan $employee,
    ): array {
        $reference = $this->requireReference($employee);
        $extension = mb_strtolower($upload->extension() ?: 'bin');
        $sequence = $this->nextSequence($employee, $type);
        $filename = sprintf('%s-%02d.%s', $type, $sequence, $extension);
        $directory = $this->uploadDirectory($reference);
        $path = $this->disk()->putFileAs(
            $directory,
            $upload,
            $filename,
            ['visibility' => config('payroll.files.visibility', 'private')],
        );

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('Dokumen karyawan gagal disimpan ke bucket tenant.');
        }

        Cache::forget($this->cacheKey($reference));

        return $this->documentMetadata($this->disk(), $path, 'tenant_bucket');
    }

    private function nextSequence(Karyawan $employee, string $type): int
    {
        $sequences = collect($this->listFor($employee))
            ->where('type', $type)
            ->map(function (array $document): int {
                $stem = pathinfo($document['original_name'], PATHINFO_FILENAME);

                return preg_match('/-(\d+)$/', $stem, $matches) === 1
                    ? (int) $matches[1]
                    : 0;
            });

        return max(1, ((int) $sequences->max()) + 1);
    }

    /**
     * @return list<string>
     */
    private function directories(string $reference): array
    {
        return $this->allDirectories($reference);
    }

    private function uploadDirectory(string $reference): string
    {
        return $this->canonicalDirectory($reference);
    }

    /**
     * @return list<string>
     */
    public function canonicalDirectoryFor(Karyawan $employee): string
    {
        return $this->canonicalDirectory($this->requireReference($employee));
    }

    /**
     * @return array<string, list<string>> Relative document path with all matching source paths.
     */
    public function sourceDocumentPathsFor(Karyawan $employee): array
    {
        $reference = $this->requireReference($employee);
        $paths = [];

        foreach ($this->sourceDirectories($reference) as $directory) {
            foreach (Storage::disk('payroll_s3')->allFiles($directory) as $path) {
                $relativePath = $this->relativePathInDirectory($directory, $path);

                if ($relativePath !== null) {
                    $paths[$relativePath][] = $path;
                }
            }
        }

        return $paths;
    }

    public function referenceFor(Karyawan $employee): ?string
    {
        $reference = preg_replace(
            '/[^A-Za-z0-9_-]/',
            '_',
            trim((string) $employee->id_file_karyawan),
        );

        return $reference === null || $reference === '' ? null : $reference;
    }

    /**
     * @return array{reference: string, relative_path: string}|null
     */
    public function locationFromPath(string $path): ?array
    {
        $tenantCode = trim((string) config('payroll.tenant_code', 'factory'), '/');
        $legacyPrefix = trim((string) config('payroll.files.legacy_prefix', 'Applicants'), '/');

        if (
            $tenantCode === ''
            || $legacyPrefix === ''
            || $path === ''
            || str_starts_with($path, '/')
            || str_contains($path, '\\')
        ) {
            return null;
        }

        foreach (array_values(array_unique([
            "employees/{$tenantCode}/",
            "{$legacyPrefix}/{$tenantCode}/",
            "{$legacyPrefix}/",
        ])) as $prefix) {
            if (! str_starts_with($path, $prefix)) {
                continue;
            }

            $segments = explode('/', substr($path, strlen($prefix)));

            if (count($segments) < 2) {
                continue;
            }

            $reference = array_shift($segments);
            $relativePath = implode('/', $segments);

            if (
                preg_match('/^[A-Za-z0-9_-]+$/', $reference) !== 1
                || ! $this->isSafeRelativePath($relativePath)
            ) {
                continue;
            }

            return [
                'reference' => $reference,
                'relative_path' => $relativePath,
            ];
        }

        return null;
    }

    public function documentTypeForPath(string $path): string
    {
        return $this->documentType(basename($path));
    }

    private function relativePathForEmployee(string $reference, string $path): ?string
    {
        foreach ($this->directories($reference) as $directory) {
            $relativePath = $this->relativePathInDirectory($directory, $path);

            if ($relativePath !== null) {
                return $relativePath;
            }
        }

        return null;
    }

    private function relativePathInDirectory(string $directory, string $path): ?string
    {
        $prefix = "{$directory}/";

        if (! str_starts_with($path, $prefix)) {
            return null;
        }

        $relativePath = substr($path, strlen($prefix));

        if (! $this->isSafeRelativePath($relativePath)) {
            return null;
        }

        return $relativePath;
    }

    private function isSafeRelativePath(string $relativePath): bool
    {
        if ($relativePath === '' || str_contains($relativePath, '\\')) {
            return false;
        }

        $segments = explode('/', $relativePath);

        return ! in_array('', $segments, true)
            && ! in_array('.', $segments, true)
            && ! in_array('..', $segments, true);
    }

    private function canonicalDirectory(string $reference): string
    {
        $companyCode = trim((string) config('payroll.tenant_code', 'factory'), '/');

        return "employees/{$companyCode}/{$reference}";
    }

    /**
     * @return list<string>
     */
    private function legacyDirectories(string $reference): array
    {
        $prefix = trim((string) config('payroll.files.legacy_prefix', 'Applicants'), '/');
        $companyCode = trim((string) config('payroll.tenant_code', 'factory'), '/');

        return [
            "{$prefix}/{$reference}",
            "{$prefix}/{$companyCode}/{$reference}",
        ];
    }

    /**
     * @return list<string>
     */
    private function sourceDirectories(string $reference): array
    {
        return array_values(array_unique([
            ...$this->legacyDirectories($reference),
            $this->canonicalDirectory($reference),
        ]));
    }

    /**
     * @return list<string>
     */
    private function tenantDirectories(string $reference): array
    {
        return array_values(array_unique([
            $this->canonicalDirectory($reference),
            ...$this->legacyDirectories($reference),
        ]));
    }

    /**
     * @return list<string>
     */
    private function allDirectories(string $reference): array
    {
        return array_values(array_unique([
            ...$this->tenantDirectories($reference),
            ...$this->sourceDirectories($reference),
        ]));
    }

    /**
     * @return array{
     *     id: string,
     *     type: string,
     *     type_label: string,
     *     original_name: string,
     *     mime_type: string,
     *     file_size: int|null,
     *     url: string|null,
     *     source: string,
     *     editable: bool
     * }
     */
    private function documentMetadata(Filesystem $disk, string $path, string $source = 'legacy_bucket'): array
    {
        $filename = basename($path);
        $extension = mb_strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $type = $this->documentType($filename);
        $url = null;

        try {
            $url = config('payroll.files.visibility', 'private') === 'private'
                ? $disk->temporaryUrl(
                    $path,
                    now()->addMinutes((int) config('payroll.files.url_ttl_minutes', 10)),
                )
                : $disk->url($path);
        } catch (Throwable $exception) {
            report($exception);
        }

        try {
            $size = $disk->size($path);
        } catch (Throwable) {
            $size = null;
        }

        return [
            'id' => $path,
            'type' => $type,
            'type_label' => (string) config(
                "payroll.applicant_document_labels.{$type}",
                $type === 'lainnya' ? 'Dokumen Lainnya' : ucfirst($type),
            ),
            'original_name' => $filename,
            'mime_type' => $this->mimeType($extension),
            'file_size' => $size,
            'url' => $url,
            'source' => $source,
            'editable' => false,
        ];
    }

    private function documentType(string $filename): string
    {
        $stem = mb_strtolower(pathinfo($filename, PATHINFO_FILENAME));
        $type = null;

        foreach (self::FilenameTypeAliases as $alias => $canonicalType) {
            if (
                $stem === $alias
                || str_starts_with($stem, "{$alias}-")
                || str_starts_with($stem, "{$alias}_")
            ) {
                $type = $canonicalType;

                break;
            }
        }

        if ($type === null) {
            $type = str_contains($stem, '-') ? strstr($stem, '-', true) : $stem;
            $type = $type ?: $stem;
            $type = self::FilenameTypeAliases[$type] ?? $type;
        }

        return array_key_exists($type, (array) config('payroll.employee_documents', []))
            ? $type
            : 'lainnya';
    }

    private function mimeType(string $extension): string
    {
        return match ($extension) {
            'pdf' => 'application/pdf',
            'webp' => 'image/webp',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'application/octet-stream',
        };
    }

    private function requireReference(Karyawan $employee): string
    {
        $reference = $this->referenceFor($employee);

        if ($reference === null) {
            throw new RuntimeException('id_file_karyawan karyawan belum tersedia.');
        }

        return $reference;
    }

    private function cacheKey(string $reference): string
    {
        return 'employee_documents:'.sha1(
            config('filesystems.disks.tenant_s3.bucket')
                .'|'.config('filesystems.disks.payroll_s3.bucket')
                .'|'.$reference
                .'|'.($this->sourceFallbackEnabled() ? 'fallback' : 'tenant-only')
                .'|'.self::CacheLayoutVersion,
        );
    }

    private function disk(): Filesystem
    {
        return Storage::disk('tenant_s3');
    }

    /**
     * @return array<string, Filesystem>
     */
    private function readDisks(): array
    {
        $disks = ['tenant_bucket' => $this->disk()];

        if ($this->sourceFallbackEnabled()) {
            $disks['legacy_bucket'] = Storage::disk('payroll_s3');
        }

        return $disks;
    }

    /**
     * @return array<string, Filesystem>
     */
    private function mutationDisks(): array
    {
        return [
            'tenant_bucket' => $this->disk(),
            'legacy_bucket' => Storage::disk('payroll_s3'),
        ];
    }

    private function sourceFallbackEnabled(): bool
    {
        return (bool) config('payroll.files.employee_document_source_fallback', true);
    }
}
