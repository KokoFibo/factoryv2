<?php

namespace App\Support\Payroll;

use Aws\S3\S3Client;
use Aws\S3\S3ClientInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use Throwable;

class EmployeeDocumentObjectCopier
{
    private ?S3ClientInterface $client = null;

    private bool $clientResolved = false;

    public function copy(string $sourcePath, string $targetPath): bool
    {
        $source = Storage::disk('payroll_s3');
        $target = Storage::disk('tenant_s3');

        if ($this->supportsServerSideCopy($source, $target)) {
            try {
                $this->s3Client()->copy(
                    (string) config('filesystems.disks.payroll_s3.bucket'),
                    $sourcePath,
                    (string) config('filesystems.disks.tenant_s3.bucket'),
                    $this->targetKey($targetPath),
                    config('payroll.files.visibility', 'private') === 'public'
                        ? 'public-read'
                        : 'private',
                );

                return true;
            } catch (Throwable) {
                return $this->streamCopy($source, $target, $sourcePath, $targetPath);
            }
        }

        return $this->streamCopy($source, $target, $sourcePath, $targetPath);
    }

    private function streamCopy(
        FilesystemAdapter $source,
        FilesystemAdapter $target,
        string $sourcePath,
        string $targetPath,
    ): bool {
        $stream = $source->readStream($sourcePath);

        if (! is_resource($stream)) {
            return false;
        }

        try {
            return $target->writeStream($targetPath, $stream, [
                'visibility' => config('payroll.files.visibility', 'private'),
            ]);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function supportsServerSideCopy(
        FilesystemAdapter $source,
        FilesystemAdapter $target,
    ): bool {
        if (
            ! $source->getAdapter() instanceof AwsS3V3Adapter
            || ! $target->getAdapter() instanceof AwsS3V3Adapter
        ) {
            return false;
        }

        $sourceConfig = (array) config('filesystems.disks.payroll_s3', []);
        $targetConfig = (array) config('filesystems.disks.tenant_s3', []);

        return trim((string) ($sourceConfig['bucket'] ?? '')) !== ''
            && trim((string) ($targetConfig['bucket'] ?? '')) !== ''
            && trim((string) ($sourceConfig['region'] ?? '')) === trim((string) ($targetConfig['region'] ?? ''))
            && trim((string) ($sourceConfig['endpoint'] ?? '')) === trim((string) ($targetConfig['endpoint'] ?? ''));
    }

    private function s3Client(): S3ClientInterface
    {
        if ($this->clientResolved) {
            return $this->client;
        }

        $config = (array) config('filesystems.disks.tenant_s3', []);
        $arguments = [
            'version' => 'latest',
            'region' => (string) ($config['region'] ?? 'ap-southeast-1'),
            'use_path_style_endpoint' => (bool) ($config['use_path_style_endpoint'] ?? false),
        ];

        if (filled($config['key'] ?? null) && filled($config['secret'] ?? null)) {
            $arguments['credentials'] = [
                'key' => (string) $config['key'],
                'secret' => (string) $config['secret'],
            ];
        }

        if (filled($config['endpoint'] ?? null)) {
            $arguments['endpoint'] = (string) $config['endpoint'];
        }

        $this->client = new S3Client($arguments);
        $this->clientResolved = true;

        return $this->client;
    }

    private function targetKey(string $path): string
    {
        $root = trim((string) config('filesystems.disks.tenant_s3.root', ''), '/');

        return $root === '' ? $path : "{$root}/{$path}";
    }
}
