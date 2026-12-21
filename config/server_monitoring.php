<?php

return [
    'cache' => [
        'aws_s3_ttl_seconds' => (int) env('SERVER_HEALTH_AWS_CACHE_TTL', 300),
        'database_backup_ttl_seconds' => (int) env('SERVER_HEALTH_BACKUP_CACHE_TTL', 60),
        'stale_retention_seconds' => (int) env('SERVER_HEALTH_STALE_CACHE_TTL', 86400),
    ],

    'aws' => [
        'filesystem_disks' => [
            'payroll_s3' => 'Dokumen Payroll',
            'tenant_s3' => 'Dokumen Tenant',
        ],
        'backup_bucket' => [
            'label' => 'Backup Database',
            'bucket' => env('SERVER_HEALTH_BACKUP_AWS_BUCKET', 'yifang-backup'),
            'region' => env('SERVER_HEALTH_BACKUP_AWS_REGION', 'ap-southeast-1'),
            'profile' => env('SERVER_HEALTH_BACKUP_AWS_PROFILE', 'mysql-backup'),
        ],
        'connect_timeout_seconds' => 2,
        'request_timeout_seconds' => 5,
        'cloudwatch_metrics_enabled' => true,
    ],

    'database_backup' => [
        'cron_file' => env('SERVER_HEALTH_BACKUP_CRON_FILE', '/etc/cron.d/mysql-s3-backup'),
        'script_path' => env('SERVER_HEALTH_BACKUP_SCRIPT', '/usr/local/bin/mysql-s3-backup.sh'),
        'lock_file' => env('SERVER_HEALTH_BACKUP_LOCK', '/var/lock/mysql-s3-backup.lock'),
        'log_directory' => env('SERVER_HEALTH_BACKUP_LOG_DIR', '/var/log/mysql-s3-backup'),
        'log_timezone' => env('SERVER_HEALTH_BACKUP_LOG_TIMEZONE', 'Asia/Jakarta'),
        'server_timezone' => env('SERVER_HEALTH_SERVER_TIMEZONE', 'UTC'),
        'display_timezone' => env('SERVER_HEALTH_DISPLAY_TIMEZONE', 'Asia/Jakarta'),
        'history_limit' => 20,
    ],
];
