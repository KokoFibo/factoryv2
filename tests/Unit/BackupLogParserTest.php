<?php

use App\Support\ServerHealth\BackupLogParser;

function successfulBackupLog(): string
{
    return <<<'LOG'
[2026-12-21 01:00:01] Run ID: 2026-12-21_01-00-01
[2026-12-21 01:00:01] ==========================================
[2026-12-21 01:00:08] AWS authentication successful
[2026-12-21 01:00:08] Processing database: applicant_portal
[2026-12-21 01:00:09] Backup created: applicant_portal
[2026-12-21 01:00:09] File size: 2685 bytes
[2026-12-21 01:00:09] SHA256: [REDACTED]
[2026-12-21 01:00:12] SUCCESS: applicant_portal uploaded and verified
[2026-12-21 01:00:12] S3: s3://yifang-backup/daily-backup-applicant-portal/applicant_portal_2026-12-21_01-00-01.sql.gz
[2026-12-21 01:00:17] Processing database: payroll
[2026-12-21 01:00:24] Backup created: payroll
[2026-12-21 01:00:24] File size: 30394139 bytes
[2026-12-21 01:00:24] SHA256: [REDACTED]
[2026-12-21 01:00:29] SUCCESS: payroll uploaded and verified
[2026-12-21 01:00:29] S3: s3://yifang-backup/daily-backup-payroll/payroll_2026-12-21_01-00-01.sql.gz
[2026-12-21 01:00:40] MYSQL S3 BACKUP SUMMARY
[2026-12-21 01:00:40] Successful: 2
[2026-12-21 01:00:40] Failed: 0
[2026-12-21 01:00:40] ALL DATABASE BACKUPS COMPLETED SUCCESSFULLY
LOG;
}

test('backup log parser groups a run by run id and requires upload verification', function () {
    $runs = (new BackupLogParser)->parse(successfulBackupLog());

    expect($runs)->toHaveCount(1)
        ->and($runs[0]['run_id'])->toBe('2026-12-21_01-00-01')
        ->and($runs[0]['status'])->toBe('success')
        ->and($runs[0]['total_databases'])->toBe(2)
        ->and($runs[0]['backup_created_count'])->toBe(2)
        ->and($runs[0]['uploaded_count'])->toBe(2)
        ->and($runs[0]['verified_count'])->toBe(2)
        ->and($runs[0]['failed_count'])->toBe(0)
        ->and($runs[0]['duration_seconds'])->toBe(39)
        ->and($runs[0]['started_at'])->toBe('2026-12-21T01:00:01+07:00')
        ->and($runs[0]['completed_at'])->toBe('2026-12-21T01:00:40+07:00');

    $payroll = array_values(array_filter(
        $runs[0]['databases'],
        static fn (array $database): bool => $database['database'] === 'payroll',
    ))[0];

    expect($payroll['backup_created'])->toBeTrue()
        ->and($payroll['file_size_bytes'])->toBe(30394139)
        ->and($payroll['upload_status'])->toBe('success')
        ->and($payroll['verification_status'])->toBe('success')
        ->and($payroll['status'])->toBe('success')
        ->and($payroll['duration_seconds_estimated'])->toBe(12)
        ->and($payroll['storage_location'])->toBe('s3://yifang-backup/daily-backup-payroll/payroll_2026-12-21_01-00-01.sql.gz');

    expect(json_encode($runs))->not->toContain('sha256":');
});

test('backup log parser distinguishes failed uploads and incomplete runs', function () {
    $contents = <<<'LOG'
[2026-12-20 01:00:01] Run ID: 2026-12-20_01-00-01
[2026-12-20 01:00:03] Processing database: payroll
[2026-12-20 01:00:07] Backup created: payroll
[2026-12-20 01:00:08] File size: 4096 bytes
[2026-12-20 01:00:09] ERROR: payroll upload failed to S3
[2026-12-20 01:00:10] BACKUP FINISHED WITH ERRORS
[2026-12-19 01:00:01] Run ID: 2026-12-19_01-00-01
[2026-12-19 01:00:03] Processing database: bai
[2026-12-19 01:00:08] Backup created: bai
[2026-12-19 01:00:08] File size: 1024 bytes
LOG;

    $runs = [];

    foreach ((new BackupLogParser)->parse($contents) as $run) {
        $runs[$run['run_id']] = $run;
    }

    expect($runs['2026-12-20_01-00-01']['status'])->toBe('failed')
        ->and($runs['2026-12-20_01-00-01']['failed_count'])->toBe(1)
        ->and($runs['2026-12-20_01-00-01']['databases'][0]['upload_status'])->toBe('failed')
        ->and($runs['2026-12-19_01-00-01']['status'])->toBe('incomplete')
        ->and($runs['2026-12-19_01-00-01']['databases'][0]['status'])->toBe('incomplete')
        ->and($runs['2026-12-19_01-00-01']['duration_seconds'])->toBeNull();
});
