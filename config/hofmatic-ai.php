<?php

return [
    'url' => env('HOFMATIC_AI_URL'),
    'key' => env('HOFMATIC_AI_KEY'),
    'worker_key' => env('HOFMATIC_AI_WORKER_KEY'),
    'allow_insecure_http' => (bool) env('HOFMATIC_AI_ALLOW_INSECURE_HTTP', false),
    'connect_timeout' => 3,
    'timeout' => 12,
    'attempts' => 2,
    'maximum_retry_delay_ms' => 1500,
];
