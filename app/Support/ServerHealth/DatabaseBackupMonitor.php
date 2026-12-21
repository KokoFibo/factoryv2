<?php

namespace App\Support\ServerHealth;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class DatabaseBackupMonitor
{
    private const CACHE_KEY = 'server-health:database-backup-monitor:v1';

    public function __construct(
        private readonly BackupLogParser $parser,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $ttl = max(15, (int) config('server_monitoring.cache.database_backup_ttl_seconds', 60));

        return $this->cachedSnapshot($ttl, fn (): array => $this->collect());
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(): array
    {
        $checkedAt = now()->toIso8601String();
        $cron = $this->cronStatus();
        $history = [];
        $warning = null;

        try {
            $history = $this->backupHistory();
        } catch (Throwable $exception) {
            $warning = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Log backup tidak dapat dibaca.';
        }

        $processRunning = $this->backupProcessRunning();
        $latest = $history[0] ?? null;

        if (is_array($latest) && $latest['status'] === 'incomplete' && $processRunning) {
            $latest['status'] = 'running';
            $history[0] = $latest;
        }

        $status = is_array($latest)
            ? $latest['status']
            : ($warning === null ? 'unavailable' : 'error');

        return [
            'status' => $status,
            'checked_at' => $checkedAt,
            'cron' => $cron,
            'next_backup' => $this->nextBackup($cron['schedule'] ?? null),
            'latest' => $latest,
            'history' => $history,
            'process_running' => $processRunning,
            'message' => $warning ?? ($latest === null ? 'Belum ada log backup yang dapat dibaca.' : null),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cronStatus(): array
    {
        $cronFile = (string) config('server_monitoring.database_backup.cron_file');
        $scriptPath = (string) config('server_monitoring.database_backup.script_path');
        $cron = [
            'status' => 'inactive',
            'schedule' => null,
            'user' => null,
            'command' => null,
            'script_path' => $scriptPath,
            'script_exists' => is_file($scriptPath),
            'script_owner_executable' => $this->hasOwnerExecutePermission($scriptPath),
            'message' => null,
        ];

        if (! is_file($cronFile)) {
            $cron['message'] = 'Konfigurasi Cron backup tidak ditemukan.';

            return $cron;
        }

        $contents = @file_get_contents($cronFile);

        if (! is_string($contents)) {
            $cron['status'] = 'error';
            $cron['message'] = 'Konfigurasi Cron backup tidak dapat dibaca oleh proses aplikasi.';

            return $cron;
        }

        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            $line = trim($line);

            if (
                $line === ''
                || str_starts_with($line, '#')
                || preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*=/', $line) === 1
            ) {
                continue;
            }

            if (preg_match('/^(?<schedule>(?:\S+\s+){4}\S+)\s+(?<user>\S+)\s+(?<command>.+)$/', $line, $matches) !== 1) {
                continue;
            }

            if (! str_contains($matches['command'], $scriptPath)) {
                continue;
            }

            $cron['schedule'] = preg_replace('/\s+/', ' ', trim($matches['schedule']));
            $cron['user'] = $matches['user'];
            $cron['command'] = $this->sanitizeCommand($matches['command']);

            if (! $cron['script_exists'] || ! $cron['script_owner_executable']) {
                $cron['status'] = 'error';
                $cron['message'] = 'Cron ditemukan, tetapi script backup tidak tersedia atau tidak executable oleh owner.';
            } else {
                $cron['status'] = 'active';
                $cron['message'] = 'Konfigurasi Cron aktif. Status eksekusi dibaca dari log backup.';
            }

            return $cron;
        }

        $cron['message'] = 'Entri Cron untuk script backup tidak ditemukan.';

        return $cron;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function backupHistory(): array
    {
        $directory = rtrim((string) config('server_monitoring.database_backup.log_directory'), '/');
        $limit = max(1, (int) config('server_monitoring.database_backup.history_limit', 20));

        if (! is_dir($directory)) {
            throw new RuntimeException('Direktori log backup tidak ditemukan.');
        }

        if (! is_readable($directory)) {
            throw new RuntimeException('Direktori log backup tidak dapat dibaca oleh proses aplikasi.');
        }

        $files = glob($directory.'/backup-????-??.log') ?: [];
        rsort($files, SORT_STRING);
        $runs = [];
        $unreadableFiles = 0;

        foreach ($files as $path) {
            try {
                foreach ($this->parser->parseFile($path) as $run) {
                    $runs[$run['run_id']] = $run;
                }
            } catch (Throwable) {
                $unreadableFiles++;

                continue;
            }

            if (count($runs) >= $limit) {
                break;
            }
        }

        if ($runs === [] && $unreadableFiles > 0) {
            throw new RuntimeException('File log backup tidak dapat dibaca oleh proses aplikasi.');
        }

        $history = array_values($runs);
        usort(
            $history,
            static fn (array $left, array $right): int => strtotime((string) $right['started_at'])
                <=> strtotime((string) $left['started_at']),
        );

        return array_slice($history, 0, $limit);
    }

    private function backupProcessRunning(): bool
    {
        if (! is_dir('/proc')) {
            return false;
        }

        $scriptPath = (string) config('server_monitoring.database_backup.script_path');
        $lockFile = (string) config('server_monitoring.database_backup.lock_file');

        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $path) {
            $commandLine = @file_get_contents($path);

            if (! is_string($commandLine) || $commandLine === '') {
                continue;
            }

            $commandLine = str_replace("\0", ' ', $commandLine);

            if (
                str_contains($commandLine, $scriptPath)
                || (str_contains($commandLine, 'flock') && str_contains($commandLine, $lockFile))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nextBackup(?string $schedule): ?array
    {
        if ($schedule === null || preg_match('/^(?<minute>\d{1,2})\s+(?<hour>\d{1,2})\s+\*\s+\*\s+\*$/', $schedule, $matches) !== 1) {
            return null;
        }

        $minute = (int) $matches['minute'];
        $hour = (int) $matches['hour'];

        if ($minute > 59 || $hour > 23) {
            return null;
        }

        $serverTimezone = new DateTimeZone((string) config('server_monitoring.database_backup.server_timezone', 'UTC'));
        $displayTimezone = new DateTimeZone((string) config('server_monitoring.database_backup.display_timezone', 'Asia/Jakarta'));
        $now = new DateTimeImmutable('now', $serverTimezone);
        $candidate = $now->setTime($hour, $minute);

        if ($candidate <= $now) {
            $candidate = $candidate->modify('+1 day');
        }

        return [
            'frequency' => 'Harian',
            'timezone' => $serverTimezone->getName(),
            'server_time' => $candidate->format(DATE_ATOM),
            'display_time' => $candidate->setTimezone($displayTimezone)->format(DATE_ATOM),
            'display_timezone' => $displayTimezone->getName(),
        ];
    }

    private function hasOwnerExecutePermission(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        $permissions = @fileperms($path);

        return is_int($permissions) && ($permissions & 0100) !== 0;
    }

    private function sanitizeCommand(string $command): string
    {
        $command = preg_replace('/(password|passwd|secret|token|access[_ -]?key)\s*[:=]\s*\S+/i', '$1=[REDACTED]', $command) ?? $command;
        $command = preg_replace('/\s+/', ' ', strip_tags($command)) ?? $command;

        return mb_substr(trim($command), 0, 500);
    }

    /**
     * @param  callable(): array<string, mixed>  $producer
     * @return array<string, mixed>
     */
    private function cachedSnapshot(int $ttl, callable $producer): array
    {
        $cached = Cache::get(self::CACHE_KEY);
        $nowTimestamp = now()->timestamp;

        if (is_array($cached) && ($cached['_cache_expires_at'] ?? 0) > $nowTimestamp) {
            return $this->withoutCacheMetadata($cached);
        }

        $lock = Cache::lock(self::CACHE_KEY.':refresh', 10);

        if (! $lock->get()) {
            return is_array($cached)
                ? [
                    ...$this->withoutCacheMetadata($cached),
                    'message' => 'Pemeriksaan backup sedang diperbarui.',
                ]
                : $this->emptySnapshot('Pemeriksaan backup sedang diperbarui.');
        }

        try {
            $cached = Cache::get(self::CACHE_KEY);

            if (is_array($cached) && ($cached['_cache_expires_at'] ?? 0) > now()->timestamp) {
                return $this->withoutCacheMetadata($cached);
            }

            $payload = $producer();
            $previousSuccess = is_array($cached) ? ($cached['last_success_at'] ?? null) : null;
            $payload['last_success_at'] = in_array(
                $payload['status'] ?? null,
                ['success', 'failed', 'running', 'incomplete'],
                true,
            ) ? ($payload['checked_at'] ?? now()->toIso8601String()) : $previousSuccess;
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
                'message' => 'Status backup terbaru gagal diperiksa. Data terakhir yang berhasil tetap ditampilkan.',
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
            'cron' => null,
            'next_backup' => null,
            'latest' => null,
            'history' => [],
            'process_running' => null,
            'message' => $message,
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
