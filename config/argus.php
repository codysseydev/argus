<?php

declare(strict_types=1);
use Argus\Ingestion\ShipTransitionsCommand;
use Argus\Storage\Postgres\ManagePartitionsCommand;

return [
    // Active storage backend. Swapping this resolves a different TransitionStore
    // with zero changes to ingestion code.
    'store' => env('ARGUS_STORE', 'postgres'),

    'stores' => [
        'postgres' => [
            'connection' => env('ARGUS_PG_CONNECTION', 'pgsql'),
            'precreate_partitions_ahead' => 2,
        ],
    ],

    // Days of history kept. Retention drops whole daily partitions older than this.
    // Changing this value changes what argus:partitions drops, with no code change.
    'retention_days' => (int) env('ARGUS_RETENTION_DAYS', 30),

    // Partition maintenance scheduling. When enabled, the package registers
    // argus:partitions on Laravel's scheduler so the host app does not have to.
    'schedule' => [
        'enabled' => filter_var(env('ARGUS_SCHEDULE', true), FILTER_VALIDATE_BOOL),
        'partitions_at' => env('ARGUS_PARTITIONS_AT', '00:10'),
    ],

    'buffer' => [
        'driver' => env('ARGUS_BUFFER', 'redis'),
        'redis' => [
            'connection' => env('ARGUS_REDIS_CONNECTION', 'default'),
            'key' => 'argus:transitions',
            'batch_size' => (int) env('ARGUS_SHIP_BATCH', 500),
        ],
    ],

    // Whitelist of correlation identifiers to capture off jobs. ONLY these keys
    // are ever stored. Anything not listed here is never captured.
    'correlation' => [
        'fields' => [
            // 'request_id', 'trace_id', 'tenant_id',
        ],
    ],

    'tenant' => [
        // class-string<Argus\Support\Contracts\TenantResolver>|null
        'resolver' => null,
    ],

    'fingerprint' => [
        'frames' => (int) env('ARGUS_FINGERPRINT_FRAMES', 5),
    ],

    'exception_message' => [
        'max_length' => (int) env('ARGUS_EXCEPTION_MESSAGE_MAX', 1000),
    ],

    // Job/command classes never captured (so the observer never observes itself).
    'capture' => [
        'except' => [
            ShipTransitionsCommand::class,
            ManagePartitionsCommand::class,
        ],
    ],
];
