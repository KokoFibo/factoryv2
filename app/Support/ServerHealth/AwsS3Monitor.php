<?php

namespace App\Support\ServerHealth;

use Aws\CloudWatch\CloudWatchClient;
use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Aws\S3\S3Client;
use Illuminate\Support\Facades\Cache;
use Throwable;

class AwsS3Monitor
{
    private const CACHE_KEY = 'server-health:aws-s3-monitor:v1';

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $ttl = max(60, (int) config('server_monitoring.cache.aws_s3_ttl_seconds', 300));

        return $this->cachedSnapshot($ttl, fn (): array => $this->collect());
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(): array
    {
        $checkedAt = now()->toIso8601String();
        $targets = $this->targets();

        if ($targets === []) {
            return [
                'status' => 'unavailable',
                'checked_at' => $checkedAt,
                'last_success_at' => null,
                'message' => 'Belum ada konfigurasi bucket S3 yang dapat dimonitor.',
                'region' => null,
                'summary' => [
                    'total_buckets' => 0,
                    'connected_buckets' => 0,
                    'error_buckets' => 0,
                    'total_objects' => null,
                    'total_size_bytes' => null,
                    'metrics_updated_at' => null,
                ],
                'buckets' => [],
            ];
        }

        $buckets = [];

        foreach ($targets as $target) {
            $buckets[] = $this->inspectBucket($target);
        }

        $connected = array_filter(
            $buckets,
            static fn (array $bucket): bool => $bucket['connected'] === true,
        );
        $status = $connected !== []
            ? 'connected'
            : (collect($buckets)->contains(fn (array $bucket): bool => $bucket['status'] === 'not_configured')
                ? 'unavailable'
                : 'disconnected');
        $objectsAvailable = collect($buckets)->every(
            static fn (array $bucket): bool => $bucket['object_count'] !== null,
        );
        $sizeAvailable = collect($buckets)->every(
            static fn (array $bucket): bool => $bucket['size_bytes'] !== null,
        );
        $metricTimestamps = collect($buckets)
            ->pluck('metrics_updated_at')
            ->filter()
            ->sort()
            ->values();

        return [
            'status' => $status,
            'checked_at' => $checkedAt,
            'last_success_at' => null,
            'message' => $connected === []
                ? 'Tidak ada bucket yang dapat dijangkau dengan kredensial monitoring saat ini.'
                : null,
            'region' => $buckets[0]['region'] ?? null,
            'summary' => [
                'total_buckets' => count($buckets),
                'connected_buckets' => count($connected),
                'error_buckets' => collect($buckets)->filter(
                    static fn (array $bucket): bool => in_array(
                        $bucket['status'],
                        ['error', 'disconnected', 'access_denied', 'degraded'],
                        true,
                    ),
                )->count(),
                'total_objects' => $objectsAvailable
                    ? collect($buckets)->sum('object_count')
                    : null,
                'total_size_bytes' => $sizeAvailable
                    ? collect($buckets)->sum('size_bytes')
                    : null,
                'metrics_updated_at' => $metricTimestamps->last(),
            ],
            'buckets' => $buckets,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function targets(): array
    {
        $targets = [];

        foreach ((array) config('server_monitoring.aws.filesystem_disks', []) as $diskName => $label) {
            $disk = (array) config("filesystems.disks.{$diskName}", []);

            if (($disk['driver'] ?? null) !== 's3' || blank($disk['bucket'] ?? null)) {
                continue;
            }

            $targets[] = [
                'key' => 'disk:'.$diskName,
                'label' => (string) $label,
                'bucket' => trim((string) $disk['bucket']),
                'region' => (string) ($disk['region'] ?? 'ap-southeast-1'),
                'endpoint' => filled($disk['endpoint'] ?? null) ? (string) $disk['endpoint'] : null,
                'use_path_style_endpoint' => (bool) ($disk['use_path_style_endpoint'] ?? false),
                'credentials' => filled($disk['key'] ?? null) && filled($disk['secret'] ?? null)
                    ? ['key' => (string) $disk['key'], 'secret' => (string) $disk['secret']]
                    : null,
                'profile' => null,
                'requires_credentials' => true,
            ];
        }

        $backup = (array) config('server_monitoring.aws.backup_bucket', []);

        if (filled($backup['bucket'] ?? null)) {
            $targets[] = [
                'key' => 'backup:database',
                'label' => (string) ($backup['label'] ?? 'Backup Database'),
                'bucket' => trim((string) $backup['bucket']),
                'region' => (string) ($backup['region'] ?? 'ap-southeast-1'),
                'endpoint' => null,
                'use_path_style_endpoint' => false,
                'credentials' => null,
                'profile' => filled($backup['profile'] ?? null) ? (string) $backup['profile'] : null,
                'requires_credentials' => true,
            ];
        }

        return collect($targets)
            ->unique(static fn (array $target): string => implode('|', [
                $target['bucket'],
                $target['region'],
                $target['endpoint'] ?? '',
                $target['profile'] ?? '',
            ]))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private function inspectBucket(array $target): array
    {
        $result = [
            'key' => $target['key'],
            'label' => $target['label'],
            'bucket' => $target['bucket'],
            'region' => $target['region'],
            'provider' => $target['endpoint'] === null ? 'aws_s3' : 's3_compatible',
            'status' => 'not_configured',
            'connected' => false,
            'auth_status' => 'unavailable',
            'region_accessible' => false,
            'object_count' => null,
            'size_bytes' => null,
            'metrics_updated_at' => null,
            'checked_at' => now()->toIso8601String(),
            'permissions' => [
                'list_bucket' => 'not_available',
                'get_object' => 'not_available',
                'put_object' => 'not_available',
                'delete_object' => 'not_available',
            ],
            'message' => null,
        ];

        if ($target['requires_credentials'] && $target['credentials'] === null && $target['profile'] === null) {
            $result['message'] = 'Kredensial bucket tidak dikonfigurasi pada proses aplikasi.';

            return $result;
        }

        try {
            $client = $this->s3Client($target);
            $listing = $client->listObjectsV2([
                'Bucket' => $target['bucket'],
                'MaxKeys' => 1,
            ]);
            $result['status'] = 'connected';
            $result['connected'] = true;
            $result['auth_status'] = 'authenticated';
            $result['region_accessible'] = true;
            $result['permissions']['list_bucket'] = 'success';
            $firstObject = $listing['Contents'][0]['Key'] ?? null;

            if (is_string($firstObject) && $firstObject !== '') {
                try {
                    $object = $client->getObject([
                        'Bucket' => $target['bucket'],
                        'Key' => $firstObject,
                        'Range' => 'bytes=0-0',
                    ]);
                    $object['Body']->close();
                    $result['permissions']['get_object'] = 'success';
                } catch (Throwable $exception) {
                    $failure = $this->classifyAwsFailure($exception);
                    $result['permissions']['get_object'] = $failure === 'access_denied' ? 'denied' : 'error';
                    $result['status'] = $failure === 'access_denied' ? 'degraded' : 'error';
                    $result['message'] = $failure === 'access_denied'
                        ? 'ListBucket berhasil, tetapi GetObject ditolak.'
                        : 'ListBucket berhasil, tetapi pembacaan objek gagal.';
                }
            } else {
                $result['permissions']['get_object'] = 'not_available';
            }
        } catch (Throwable $exception) {
            $failure = $this->classifyAwsFailure($exception);
            $result['status'] = match ($failure) {
                'access_denied' => 'access_denied',
                'bucket_not_found' => 'error',
                'auth_error', 'credentials_unavailable' => 'not_configured',
                'timeout', 'unavailable' => 'disconnected',
                default => 'error',
            };
            $result['connected'] = in_array($failure, ['access_denied', 'bucket_not_found'], true);
            $result['auth_status'] = match ($failure) {
                'access_denied', 'bucket_not_found' => 'authenticated',
                'auth_error' => 'error',
                default => 'unavailable',
            };
            $result['region_accessible'] = $result['connected'];
            $result['permissions']['list_bucket'] = $failure === 'access_denied' ? 'denied' : 'error';
            $result['message'] = match ($failure) {
                'access_denied' => 'Akses ListBucket ditolak.',
                'bucket_not_found' => 'Bucket tidak ditemukan.',
                'auth_error' => 'Autentikasi AWS gagal. Periksa profil atau kredensial server.',
                'credentials_unavailable' => 'Kredensial monitoring AWS tidak tersedia pada proses aplikasi.',
                'timeout' => 'Pemeriksaan AWS melewati batas waktu.',
                'unavailable' => 'AWS tidak dapat dijangkau.',
                default => 'Pemeriksaan bucket gagal tanpa membocorkan detail kredensial.',
            };
        }

        if ($result['connected'] && $result['status'] !== 'error') {
            $result['permissions']['put_object'] = 'not_verified';
            $result['permissions']['delete_object'] = 'not_verified';
            $this->attachCloudWatchMetrics($target, $result);
        }

        $result['checked_at'] = now()->toIso8601String();

        return $result;
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, mixed>  $result
     */
    private function attachCloudWatchMetrics(array $target, array &$result): void
    {
        if (
            ! config('server_monitoring.aws.cloudwatch_metrics_enabled', true)
            || $target['endpoint'] !== null
        ) {
            return;
        }

        try {
            $client = $this->cloudWatchClient($target);
            $end = now('UTC');
            $start = $end->copy()->subDays(3);
            $common = [
                'Namespace' => 'AWS/S3',
                'StartTime' => $start,
                'EndTime' => $end,
                'Period' => 86400,
                'Statistics' => ['Average'],
            ];
            $objects = $client->getMetricStatistics([
                ...$common,
                'MetricName' => 'NumberOfObjects',
                'Dimensions' => [
                    ['Name' => 'BucketName', 'Value' => $target['bucket']],
                    ['Name' => 'StorageType', 'Value' => 'AllStorageTypes'],
                ],
            ]);
            $size = $client->getMetricStatistics([
                ...$common,
                'MetricName' => 'BucketSizeBytes',
                'Dimensions' => [
                    ['Name' => 'BucketName', 'Value' => $target['bucket']],
                    ['Name' => 'StorageType', 'Value' => 'StandardStorage'],
                ],
            ]);
            $objectPoint = $this->latestDatapoint($objects['Datapoints'] ?? []);
            $sizePoint = $this->latestDatapoint($size['Datapoints'] ?? []);

            if (is_array($objectPoint)) {
                $result['object_count'] = (int) round((float) $objectPoint['Average']);
                $result['metrics_updated_at'] = $objectPoint['Timestamp'];
            }

            if (is_array($sizePoint)) {
                $result['size_bytes'] = (int) round((float) $sizePoint['Average']);
                $result['metrics_updated_at'] = $this->latestTimestamp([
                    $result['metrics_updated_at'],
                    $sizePoint['Timestamp'],
                ]);
            }
        } catch (Throwable) {
            // Count and size are optional daily CloudWatch metrics.
        }
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function s3Client(array $target): S3Client
    {
        return new S3Client($this->clientArguments($target));
    }

    /**
     * @param  array<string, mixed>  $target
     */
    private function cloudWatchClient(array $target): CloudWatchClient
    {
        return new CloudWatchClient($this->clientArguments($target));
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, mixed>
     */
    private function clientArguments(array $target): array
    {
        $arguments = [
            'version' => 'latest',
            'region' => $target['region'],
            'retries' => 1,
            'http' => [
                'connect_timeout' => (float) config('server_monitoring.aws.connect_timeout_seconds', 2),
                'timeout' => (float) config('server_monitoring.aws.request_timeout_seconds', 5),
            ],
        ];

        if ($target['profile'] !== null) {
            $arguments['profile'] = $target['profile'];
        } elseif (is_array($target['credentials'])) {
            $arguments['credentials'] = $target['credentials'];
        }

        if ($target['endpoint'] !== null) {
            $arguments['endpoint'] = $target['endpoint'];
            $arguments['use_path_style_endpoint'] = $target['use_path_style_endpoint'];
        }

        return $arguments;
    }

    private function classifyAwsFailure(Throwable $exception): string
    {
        if ($exception instanceof CredentialsException) {
            return 'credentials_unavailable';
        }

        $code = $exception instanceof AwsException
            ? (string) $exception->getAwsErrorCode()
            : '';
        $status = $exception instanceof AwsException
            ? (int) $exception->getStatusCode()
            : 0;

        if (in_array($code, ['AccessDenied', 'AllAccessDisabled', 'UnauthorizedOperation'], true)) {
            return 'access_denied';
        }

        if (in_array($code, ['NoSuchBucket', 'NotFound'], true) || $status === 404) {
            return 'bucket_not_found';
        }

        if (
            in_array($code, ['InvalidAccessKeyId', 'SignatureDoesNotMatch', 'InvalidToken', 'ExpiredToken'], true)
            || $status === 401
        ) {
            return 'auth_error';
        }

        if ($status === 403) {
            return 'access_denied';
        }

        $message = strtolower($exception->getMessage());

        if (str_contains($message, 'timed out') || str_contains($message, 'timeout') || $status === 408) {
            return 'timeout';
        }

        if ($status >= 500 || $status === 429 || str_contains($message, 'could not resolve host')) {
            return 'unavailable';
        }

        return 'error';
    }

    /**
     * @param  array<int, array<string, mixed>>  $datapoints
     * @return array<string, mixed>|null
     */
    private function latestDatapoint(array $datapoints): ?array
    {
        if ($datapoints === []) {
            return null;
        }

        usort(
            $datapoints,
            static fn (array $left, array $right): int => strtotime((string) $right['Timestamp'])
                <=> strtotime((string) $left['Timestamp']),
        );
        $latest = $datapoints[0];

        if (! is_numeric($latest['Average'] ?? null)) {
            return null;
        }

        $latest['Timestamp'] = $this->timestampString($latest['Timestamp'] ?? null);

        return $latest;
    }

    private function latestTimestamp(array $timestamps): ?string
    {
        $timestamps = array_values(array_filter($timestamps));

        if ($timestamps === []) {
            return null;
        }

        usort($timestamps, static fn (string $left, string $right): int => strtotime($right) <=> strtotime($left));

        return $timestamps[0];
    }

    private function timestampString(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param  callable(): array<string, mixed>  $producer
     * @return array<string, mixed>
     */
    private function cachedSnapshot(int $ttl, callable $producer): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && ($cached['_cache_expires_at'] ?? 0) > now()->timestamp) {
            return $this->withoutCacheMetadata($cached);
        }

        $lock = Cache::lock(self::CACHE_KEY.':refresh', 15);

        if (! $lock->get()) {
            return is_array($cached)
                ? [
                    ...$this->withoutCacheMetadata($cached),
                    'message' => 'Pemeriksaan AWS sedang diperbarui.',
                ]
                : $this->emptySnapshot('Pemeriksaan AWS sedang diperbarui.');
        }

        try {
            $cached = Cache::get(self::CACHE_KEY);

            if (is_array($cached) && ($cached['_cache_expires_at'] ?? 0) > now()->timestamp) {
                return $this->withoutCacheMetadata($cached);
            }

            $payload = $producer();
            $previousSuccess = is_array($cached) ? ($cached['last_success_at'] ?? null) : null;
            $payload['last_success_at'] = $payload['status'] === 'connected'
                ? ($payload['checked_at'] ?? now()->toIso8601String())
                : $previousSuccess;
            $payload['_cache_expires_at'] = now()->addSeconds($ttl)->timestamp;
            Cache::put(
                self::CACHE_KEY,
                $payload,
                max(3600, (int) config('server_monitoring.cache.stale_retention_seconds', 86400)),
            );

            return $this->withoutCacheMetadata($payload);
        } catch (Throwable) {
            $previous = is_array($cached) ? $cached : [];
            $payload = [
                ...$this->withoutCacheMetadata($previous),
                'status' => 'error',
                'checked_at' => now()->toIso8601String(),
                'last_success_at' => $previous['last_success_at'] ?? null,
                'message' => 'Pemeriksaan AWS terbaru gagal. Data terakhir yang berhasil tetap ditampilkan.',
                '_cache_expires_at' => now()->addSeconds(30)->timestamp,
            ];
            Cache::put(
                self::CACHE_KEY,
                $payload,
                max(3600, (int) config('server_monitoring.cache.stale_retention_seconds', 86400)),
            );

            return $this->withoutCacheMetadata($payload);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function emptySnapshot(string $message): array
    {
        return [
            'status' => 'unknown',
            'checked_at' => now()->toIso8601String(),
            'last_success_at' => null,
            'message' => $message,
            'region' => null,
            'summary' => [
                'total_buckets' => 0,
                'connected_buckets' => 0,
                'error_buckets' => 0,
                'total_objects' => null,
                'total_size_bytes' => null,
                'metrics_updated_at' => null,
            ],
            'buckets' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function withoutCacheMetadata(array $payload): array
    {
        unset($payload['_cache_expires_at']);

        return $payload;
    }
}
