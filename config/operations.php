<?php

$nonEmpty = static fn (mixed $value, ?string $default = null): ?string => is_string($value) && trim($value) !== '' ? trim($value) : $default;

return [
    'health' => [
        'token' => $nonEmpty(env('HEALTH_CHECK_TOKEN')),
        'max_job_age_seconds' => max(0, (int) env('HEALTH_MAX_JOB_AGE_SECONDS', 300)),
        'max_failed_jobs' => max(0, (int) env('HEALTH_MAX_FAILED_JOBS', 0)),
        'heartbeat_max_age_seconds' => max(1, (int) env('HEALTH_HEARTBEAT_MAX_AGE_SECONDS', 180)),
        'heartbeat_cache_key' => 'ops.scheduler.heartbeat',
    ],

    'backup' => [
        'directory' => $nonEmpty(env('BACKUP_DIRECTORY'), storage_path('backups')),
        'retention_days' => max(1, (int) env('BACKUP_RETENTION_DAYS', 14)),
        'connection' => $nonEmpty(env('BACKUP_DB_CONNECTION')),
        'mysqldump_binary' => $nonEmpty(env('BACKUP_MYSQLDUMP_BINARY'), 'mysqldump'),
        'mysql_binary' => $nonEmpty(env('BACKUP_MYSQL_BINARY'), 'mysql'),
        'timeout_seconds' => max(30, (int) env('BACKUP_TIMEOUT_SECONDS', 600)),
        'schedule' => [
            'run_at' => $nonEmpty(env('BACKUP_SCHEDULE_AT'), '02:30'),
            'verify_at' => $nonEmpty(env('BACKUP_VERIFY_SCHEDULE_AT'), '03:30'),
        ],
        'verify' => [
            'database' => $nonEmpty(env('BACKUP_VERIFY_DATABASE')),
            'required_tables' => [
                'migrations',
                'users',
                'setting_versions',
                'catalog_records',
                'shops',
            ],
        ],
    ],
];
