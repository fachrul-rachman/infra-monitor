<?php

return [
    'live_checks_enabled' => (bool) env('EXTERNAL_MONITORING_ENABLED', false),
    'interval_minutes' => 5,
    'timeout_seconds' => 10,
    'slow_ms' => 3000,
    'freshness_minutes' => 15,
    'confirmation_count' => 2,
    'retention_days' => 30,
    // History tables show only this many recent days. Older rows stay stored until retention removes them.
    'history_days' => 3,
    'incident_retention_days' => 90,
    'discord_enabled' => (bool) env('DISCORD_ALERTS_ENABLED', false),
    'discord_webhook' => env('DISCORD_WEBHOOK_URL', ''),

    // Server resource limits, in hundredths of a percent: 9000 is 90%.
    'resources' => [
        'cpu' => ['warning' => 9000, 'critical' => 9700],
        'memory' => ['warning' => 9000, 'critical' => 9500],
        'disk' => ['warning' => 8500, 'critical' => 9500],
    ],
    // An incident opens after this many consecutive reports at or above the warning limit
    // and resolves after this many consecutive reports below it.
    'resource_open_reports' => 5,
    'resource_resolve_reports' => 2,
];
