<?php

$profile = static function (string $key, string $label): array {
    $prefix = 'EMPLOYEE_MIGRATION_'.strtoupper($key);

    return [
        'label' => $label,
        'connection' => [
            'driver' => 'mysql',
            'host' => env($prefix.'_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => (int) env($prefix.'_DB_PORT', env('DB_PORT', 3306)),
            'database' => env($prefix.'_DB_DATABASE', $key),
            'username' => env($prefix.'_DB_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env($prefix.'_DB_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'strict' => true,
            'engine' => null,
        ],
        'storage' => [
            'driver' => env($prefix.'_AWS_DRIVER', 's3'),
            'key' => env($prefix.'_AWS_ACCESS_KEY_ID', env('TENANT_AWS_ACCESS_KEY_ID', env('AWS_ACCESS_KEY_ID'))),
            'secret' => env($prefix.'_AWS_SECRET_ACCESS_KEY', env('TENANT_AWS_SECRET_ACCESS_KEY', env('AWS_SECRET_ACCESS_KEY'))),
            'region' => env($prefix.'_AWS_DEFAULT_REGION', env('TENANT_AWS_DEFAULT_REGION', env('AWS_DEFAULT_REGION', 'ap-southeast-1'))),
            'bucket' => env($prefix.'_AWS_BUCKET', env('TENANT_AWS_BUCKET')),
            'root' => env($prefix.'_AWS_ROOT', "tenants/{$key}"),
            'endpoint' => env($prefix.'_AWS_ENDPOINT', env('TENANT_AWS_ENDPOINT', env('AWS_ENDPOINT'))),
            'use_path_style_endpoint' => (bool) env($prefix.'_AWS_USE_PATH_STYLE_ENDPOINT', env('TENANT_AWS_USE_PATH_STYLE_ENDPOINT', false)),
            'throw' => true,
        ],
    ];
};

return [
    'enabled' => (bool) env('EMPLOYEE_MIGRATION_ENABLED', false),
    'archive_days' => (int) env('EMPLOYEE_MIGRATION_ARCHIVE_DAYS', 7),
    'destinations' => [
        'factoryv2' => $profile('factoryv2', 'Factory v2'),
        'officev2' => $profile('officev2', 'Office v2'),
        'stiv2' => $profile('stiv2', 'STI v2'),
        'baiv2' => $profile('baiv2', 'BAI v2'),
    ],
];
