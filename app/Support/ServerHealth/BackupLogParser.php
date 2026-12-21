<?php

namespace App\Support\ServerHealth;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

class BackupLogParser
{
    /** @var array<string, array<string, mixed>> */
    private array $runs = [];

    /** @var array<string, string|null> */
    private array $activeDatabases = [];

    private ?string $currentRunId = null;

    public function __construct(
        private readonly string $timezone = 'Asia/Jakarta',
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function parse(string $contents): array
    {
        $this->reset();

        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            $this->ingestLine($line);
        }

        return $this->finish();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function parseFile(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Log backup tidak dapat dibaca.');
        }

        $this->reset();
        $file = new \SplFileObject($path, 'r');

        while (! $file->eof()) {
            $line = $file->fgets();

            if (is_string($line)) {
                $this->ingestLine(rtrim($line, "\r\n"));
            }
        }

        return $this->finish();
    }

    private function reset(): void
    {
        $this->runs = [];
        $this->activeDatabases = [];
        $this->currentRunId = null;
    }

    private function ingestLine(string $line): void
    {
        if (preg_match('/^\[(?<timestamp>\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\]\s?(?<message>.*)$/', trim($line), $matches) !== 1) {
            return;
        }

        $timestamp = $this->timestamp($matches['timestamp']);
        $message = trim($matches['message']);

        if ($timestamp === null || $message === '') {
            return;
        }

        if (preg_match('/^Run ID:\s*(?<run_id>\S+)$/', $message, $runMatch) === 1) {
            $runId = $runMatch['run_id'];
            $this->currentRunId = $runId;
            $this->runs[$runId] ??= $this->emptyRun($runId, $timestamp);
            $this->runs[$runId]['started_at'] ??= $timestamp;

            return;
        }

        if ($this->currentRunId === null) {
            return;
        }

        $runId = $this->currentRunId;

        if (preg_match('/^Processing database:\s*(?<database>[A-Za-z0-9_-]+)$/', $message, $processing) === 1) {
            $this->completeOpenDatabase($runId, 'incomplete');
            $database = $processing['database'];
            $this->activeDatabases[$runId] = $database;
            $this->runs[$runId]['databases'][$database] ??= $this->emptyDatabase($database, $timestamp);
            $this->runs[$runId]['databases'][$database]['processing_started_at'] ??= $timestamp;

            return;
        }

        if (preg_match('/^Backup created:\s*(?<database>[A-Za-z0-9_-]+)$/', $message, $created) === 1) {
            $database = &$this->database($runId, $created['database'], $timestamp);
            $database['backup_created'] = true;
            $database['backup_created_at'] = $timestamp;

            return;
        }

        if (preg_match('/^File size:\s*(?<bytes>\d+)\s+bytes$/i', $message, $size) === 1) {
            $database = &$this->activeDatabase($runId, $timestamp);
            $database['file_size_bytes'] = (int) $size['bytes'];

            return;
        }

        if (preg_match('/^SHA256:\s*(?<checksum>(?:[a-f0-9]{64}|\[REDACTED\]))$/i', $message, $checksum) === 1) {
            $database = &$this->activeDatabase($runId, $timestamp);
            $database['checksum_status'] = 'present';
            $database['checksum_recorded'] = true;

            return;
        }

        if (preg_match('/^SUCCESS:\s*(?<database>[A-Za-z0-9_-]+)\s+uploaded and verified$/i', $message, $success) === 1) {
            $database = &$this->database($runId, $success['database'], $timestamp);
            $database['upload_status'] = 'success';
            $database['verification_status'] = 'success';
            $database['status'] = 'success';
            $database['completed_at'] = $timestamp;
            $database['error'] = null;

            if ($database['checksum_status'] === 'present') {
                $database['checksum_status'] = 'verified';
            }

            return;
        }

        if (preg_match('/^S3:\s*s3:\/\/(?<bucket>[^\/]+)\/(?<key>.+)$/', $message, $location) === 1) {
            $database = &$this->activeDatabase($runId, $timestamp);
            $database['bucket'] = $location['bucket'];
            $database['object_key'] = $location['key'];
            $database['storage_location'] = 's3://'.$location['bucket'].'/'.$location['key'];

            return;
        }

        if (preg_match('/^Successful:\s*(?<count>\d+)$/i', $message, $summary) === 1) {
            $this->runs[$runId]['summary_successful'] = (int) $summary['count'];

            return;
        }

        if (preg_match('/^Failed:\s*(?<count>\d+)$/i', $message, $summary) === 1) {
            $this->runs[$runId]['summary_failed'] = (int) $summary['count'];

            return;
        }

        if ($message === 'ALL DATABASE BACKUPS COMPLETED SUCCESSFULLY') {
            $this->runs[$runId]['final_status'] = 'success';
            $this->runs[$runId]['final_message'] = $message;
            $this->runs[$runId]['completed_at'] = $timestamp;
            $this->completeOpenDatabase($runId, 'incomplete');

            return;
        }

        if ($message === 'BACKUP FINISHED WITH ERRORS') {
            $this->runs[$runId]['final_status'] = 'failed';
            $this->runs[$runId]['final_message'] = $message;
            $this->runs[$runId]['completed_at'] = $timestamp;
            $this->completeOpenDatabase($runId, 'failed');

            return;
        }

        if (preg_match('/^(?:ERROR|FAILED|FAILURE)\b[:\s-]*(?<error>.+)$/i', $message, $error) === 1) {
            $database = &$this->activeDatabase($runId, $timestamp);
            $safeError = $this->sanitizeMessage($error['error']);
            $database['status'] = 'failed';
            $database['completed_at'] = $timestamp;
            $database['error'] = $safeError;

            if (preg_match('/verif|checksum|sha256|headobject/i', $safeError) === 1) {
                $database['verification_status'] = 'failed';
            } elseif (preg_match('/upload|s3|aws/i', $safeError) === 1) {
                $database['upload_status'] = 'failed';
            }
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function finish(): array
    {
        foreach (array_keys($this->runs) as $runId) {
            $this->completeOpenDatabase($runId, 'incomplete');
            $this->finalizeRun($runId);
        }

        return array_values($this->runs);
    }

    private function finalizeRun(string $runId): void
    {
        $run = &$this->runs[$runId];
        $databases = array_values($run['databases']);

        foreach ($databases as &$database) {
            $database['duration_seconds_estimated'] = $this->durationSeconds(
                $database['processing_started_at'],
                $database['completed_at'],
            );
        }

        unset($database);

        $failed = count(array_filter(
            $databases,
            static fn (array $database): bool => $database['status'] === 'failed',
        ));
        $verified = count(array_filter(
            $databases,
            static fn (array $database): bool => $database['verification_status'] === 'success',
        ));
        $allVerified = $databases !== [];

        foreach ($databases as $database) {
            if (
                $database['backup_created'] !== true
                || $database['upload_status'] !== 'success'
                || $database['verification_status'] !== 'success'
                || $database['status'] !== 'success'
            ) {
                $allVerified = false;
                break;
            }
        }

        if ($run['final_status'] === 'failed') {
            $run['status'] = 'failed';
        } elseif ($run['final_status'] === 'success') {
            $run['status'] = $allVerified
                && $failed === 0
                && (int) $run['summary_failed'] === 0
                && (int) $run['summary_successful'] === count($databases)
                ? 'success'
                : 'incomplete';
        } else {
            $run['status'] = 'incomplete';
        }

        $run['databases'] = $databases;
        $run['total_databases'] = count($databases);
        $run['backup_created_count'] = count(array_filter(
            $databases,
            static fn (array $database): bool => $database['backup_created'] === true,
        ));
        $run['uploaded_count'] = count(array_filter(
            $databases,
            static fn (array $database): bool => $database['upload_status'] === 'success',
        ));
        $run['verified_count'] = $verified;
        $run['failed_count'] = max($failed, (int) $run['summary_failed']);
        $run['duration_seconds'] = $this->durationSeconds($run['started_at'], $run['completed_at']);
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyRun(string $runId, string $startedAt): array
    {
        return [
            'run_id' => $runId,
            'status' => 'incomplete',
            'final_status' => null,
            'final_message' => null,
            'started_at' => $startedAt,
            'completed_at' => null,
            'duration_seconds' => null,
            'summary_successful' => null,
            'summary_failed' => null,
            'total_databases' => 0,
            'backup_created_count' => 0,
            'uploaded_count' => 0,
            'verified_count' => 0,
            'failed_count' => 0,
            'databases' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyDatabase(string $database, string $startedAt): array
    {
        return [
            'database' => $database,
            'status' => 'incomplete',
            'processing_started_at' => $startedAt,
            'completed_at' => null,
            'duration_seconds_estimated' => null,
            'backup_created' => false,
            'backup_created_at' => null,
            'file_size_bytes' => null,
            'checksum_status' => 'not_available',
            'checksum_recorded' => false,
            'upload_status' => 'pending',
            'verification_status' => 'pending',
            'bucket' => null,
            'object_key' => null,
            'storage_location' => null,
            'error' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function &database(string $runId, string $database, string $timestamp): array
    {
        $this->runs[$runId]['databases'][$database] ??= $this->emptyDatabase($database, $timestamp);

        return $this->runs[$runId]['databases'][$database];
    }

    /**
     * @return array<string, mixed>
     */
    private function &activeDatabase(string $runId, string $timestamp): array
    {
        $database = $this->activeDatabases[$runId] ?? null;

        if ($database === null) {
            $database = 'unknown';
            $this->activeDatabases[$runId] = $database;
        }

        return $this->database($runId, $database, $timestamp);
    }

    private function completeOpenDatabase(string $runId, string $status): void
    {
        $database = $this->activeDatabases[$runId] ?? null;

        if ($database === null || ! isset($this->runs[$runId]['databases'][$database])) {
            return;
        }

        $record = &$this->runs[$runId]['databases'][$database];

        if (! in_array($record['status'], ['success', 'failed'], true)) {
            $record['status'] = $status;
        }

        $this->activeDatabases[$runId] = null;
    }

    private function timestamp(string $value): ?string
    {
        $timezone = new DateTimeZone($this->timezone);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $timezone);

        return $date instanceof DateTimeImmutable ? $date->format(DATE_ATOM) : null;
    }

    private function durationSeconds(?string $startedAt, ?string $completedAt): ?int
    {
        if ($startedAt === null || $completedAt === null) {
            return null;
        }

        $seconds = strtotime($completedAt) - strtotime($startedAt);

        return $seconds >= 0 ? $seconds : null;
    }

    private function sanitizeMessage(string $message): string
    {
        $message = preg_replace('/(password|passwd|secret|token|access[_ -]?key)\s*[:=]\s*\S+/i', '$1=[REDACTED]', $message) ?? $message;
        $message = preg_replace('/\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/', '[REDACTED]', $message) ?? $message;
        $message = preg_replace('/\s+/', ' ', strip_tags($message)) ?? $message;

        return mb_substr(trim($message), 0, 400);
    }
}
