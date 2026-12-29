<?php

return [
    'enabled' => env('CATALOG_CACHE_ENABLED', false),
    'ttl' => max(1, (int) env('CATALOG_CACHE_TTL', 300)),
];
