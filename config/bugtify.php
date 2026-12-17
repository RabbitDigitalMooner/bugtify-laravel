<?php

return [
    'default' => 'discord',

    /*
    |--------------------------------------------------------------------------
    | Throttle
    |--------------------------------------------------------------------------
    |
    | Repeats of the same failure (same class and location, or the same HTTP
    | or SQL fingerprint) are sent once per window. Uses Cache::add, so the
    | cache store must be shared across workers. Set 0 to disable.
    |
    */

    'throttle_seconds' => env('BUGTIFY_THROTTLE_SECONDS', 60),

    /*
    |--------------------------------------------------------------------------
    | Webhook timeout
    |--------------------------------------------------------------------------
    |
    | Seconds to wait for Discord to connect and respond. Keep it short so a
    | slow webhook never stalls the request that raised the exception.
    |
    */

    'timeout' => env('BUGTIFY_TIMEOUT', 1),

    'discord' => [
        'webhook' => env('BUGTIFY_DISCORD_WEBHOOK'),
        'embed_color' => '15548997',
    ],
    'environments' => [
        'production',
        'staging',
    ],
];
