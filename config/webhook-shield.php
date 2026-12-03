<?php

declare(strict_types=1);

return [
    'enabled' => env('WEBHOOK_SHIELD_ENABLED', true),

    'sources' => [],

    'table_names' => [
        'events' => 'webhook_shield_events',
        'attempts' => 'webhook_shield_attempts',
    ],

    'queue' => [
        'connection' => env('WEBHOOK_SHIELD_QUEUE_CONNECTION'),
        'queue' => env('WEBHOOK_SHIELD_QUEUE', 'webhooks'),
    ],

    'backoff_seconds' => [10, 60, 300, 1800, 7200],

    'timestamp_tolerance' => 300,

    'retention_days' => 30,

    'dashboard' => [
        'enabled' => true,
        'path' => 'webhook-shield',
        'middleware' => ['web', 'auth'],
    ],
];
