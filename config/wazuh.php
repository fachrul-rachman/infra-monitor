<?php

return [
    'enabled' => (bool) env('WAZUH_ENABLED', false),
    'origin' => env('WAZUH_INDEXER_ORIGIN', ''),
    'username' => env('WAZUH_INDEXER_USERNAME', ''),
    'password' => env('WAZUH_INDEXER_PASSWORD', ''),
    'ca_bundle' => env('WAZUH_INDEXER_CA_BUNDLE', ''),
];
