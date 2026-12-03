<?php

declare(strict_types=1);

return [
    // mysql|redis
    'mutex' => env('SCHEDULER_MUTEX', 'mysql'),

    'mysql' => [
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => (int) env('DB_PORT', 3306),
        'database' => env('DB_DATABASE', 'scheduler'),
        'username' => env('DB_USERNAME', 'scheduler'),
        'password' => env('DB_PASSWORD', ''),
        // A CA file turns TLS on for the ledger and lock connections (Laravel's DB uses the same variable).
        'ssl_ca' => env('MYSQL_ATTR_SSL_CA'),
        // Unset, empty or blank keeps verification on; a value that is not a boolean becomes null, which the providers reject.
        'ssl_verify_server_cert' => (static fn(mixed $value): ?bool => $value === null || (is_string($value) && trim($value) === '')
            ? true
            : filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE))(env('SCHEDULER_MYSQL_SSL_VERIFY')),
        // wait_timeout of the lock connection: after a host crash or network partition the server frees the lock this late.
        'lock_wait_timeout_s' => (int) env('SCHEDULER_MYSQL_LOCK_WAIT_TIMEOUT', 60),
        // mysqlnd.net_read_timeout of the supervisor process: a query on a silently dead connection fails after this long.
        'read_timeout_s' => (int) env('SCHEDULER_MYSQL_READ_TIMEOUT', 15),
    ],

    'redis' => [
        'host' => env('REDIS_HOST', '127.0.0.1'),
        'port' => (int) env('REDIS_PORT', 6379),
        // An ACL user; without it AUTH uses the password alone (default user).
        'username' => env('REDIS_USERNAME'),
        'password' => env('REDIS_PASSWORD'),
        'database' => (int) env('REDIS_DB', 0),
        'ttl_ms' => 30_000,
        // Keeps lock keys of applications and environments sharing one Redis apart.
        'prefix' => env('SCHEDULER_REDIS_LOCK_PREFIX', 'scheduler:mutex:'),
    ],

    'supervisor' => [
        'poll_interval_ms' => 200,
        'refresh_interval_ms' => 10_000,
    ],

    // scheduler:prune-runs and the daily scheduler.prune-runs task delete runs whose slot is older than this.
    'retention' => [
        // 1 to 36 500 days; runs of the last day by the database's clock are always kept.
        'days' => (int) env('SCHEDULER_RETENTION_DAYS', 90),
        // Id range per DELETE (100 to 50 000), so at most that many rows; fewer where ids are missing.
        'batch_size' => (int) env('SCHEDULER_RETENTION_BATCH_SIZE', 5_000),
        // Pause between batches so that replicas keep up.
        'pause_ms' => (int) env('SCHEDULER_RETENTION_PAUSE_MS', 0),
    ],

    // Absolute, or relative to the base path.
    'tasks_path' => env('SCHEDULER_TASKS_PATH', 'config/scheduler-tasks.php'),
];
