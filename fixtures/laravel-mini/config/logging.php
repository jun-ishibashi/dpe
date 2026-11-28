<?php

return [
    'default' => 'example',
    'channels' => [
        'example' => [
            'driver' => 'monolog',
            'handler' => 'Monolog\Handler\NullHandler',
        ],
        'environment' => [
            'driver' => 'monolog',
            'handler' => env('DPE_LOG_HANDLER', 'Monolog\Handler\NullHandler'),
        ],
    ],
];
