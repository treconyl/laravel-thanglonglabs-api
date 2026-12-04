<?php

return [
    'enabled' => env('AI_ENABLED', true),
    'base_url' => env('AI_BASE_URL', ''),
    'timeout' => (int) env('AI_TIMEOUT', 600),
    'outscale' => (float) env('AI_OUTSCALE', 2),
    'batch_size' => (int) env('AI_BATCH_SIZE', 0),
    'callback_url' => env('AI_CALLBACK_URL', ''),
    'callback_token' => env('AI_CALLBACK_TOKEN', ''),
    'path_mode' => env('AI_PATH_MODE', 'order'),
];
