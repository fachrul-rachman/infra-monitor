<?php

return [
    'enabled' => env('INFRA_MONITOR_REPORTING_ENABLED', false),
    'internal_checks' => env('INFRA_MONITOR_INTERNAL_CHECKS_ENABLED', false),
    'origin' => env('INFRA_MONITOR_ORIGIN'),
    'token' => env('INFRA_MONITOR_APPLICATION_TOKEN'),
];
