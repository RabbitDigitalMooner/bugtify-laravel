<?php

return [
    'default' => 'discord',

    'throttle_seconds' => env('BUGTIFY_THROTTLE_SECONDS', 60),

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
