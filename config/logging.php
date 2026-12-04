<?php

use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that is utilized to write
    | messages to your logs. The value provided here should match one of
    | the channels present in the list of "channels" configured below.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Laravel
    | utilizes the Monolog PHP logging library, which includes a variety
    | of powerful log handlers and formatters that you're free to use.
    |
    | Available drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "monolog", "custom", "stack"
    |
    */

    'channels' => [

        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', 'single')),
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
            'tap' => [\App\Logging\SanitizeUtf8Tap::class],
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
            'tap' => [\App\Logging\SanitizeUtf8Tap::class],
        ],

        /*
         * Nhật ký NGHIỆP VỤ đáng giữ lâu: kết quả đồng bộ kế toán.
         *
         * CỐ Ý không nằm trong `LOG_STACK` — phải gọi thẳng `Log::channel('important')`
         * mới ghi vào đây. Nhờ vậy nâng `LOG_LEVEL` của log chính lên `warning` để dẹp
         * 4.198 dòng INFO dây chuyền xử lý ảnh mỗi ngày mà vẫn không mất mấy dòng
         * hiếm hoi thật sự cần khi truy vết sự cố.
         *
         * Giữ 60 ngày vì đây là dấu vết đối soát tiền và tin nhắn khách, không phải
         * log gỡ lỗi.
         */
        'important' => [
            'driver' => 'daily',
            'path' => storage_path('logs/important.log'),
            'level' => 'info',
            'days' => 60,
            'replace_placeholders' => true,
            'tap' => [\App\Logging\SanitizeUtf8Tap::class],
        ],

        /*
         * Bộ test ghi RIÊNG ra `logs/testing-*.log`, bật bởi `phpunit.xml`.
         *
         * Trước đây test đổ chung vào log production: một lượt `php artisan test` đẻ
         * hơn 1.500 dòng lẫn vào log thật. Tệ hơn, môi trường test đặt biến giả nên nó
         * bịa ra lỗi không hề có thật — đúng ngày 05/09/2026 có 26 dòng CRITICAL
         * "chưa cấu hình GOOGLE_DRIVE_API_KEY" trong khi production đã cấu hình xong.
         * Ai đọc log mà không để ý tiền tố `testing.` là đi sai đường ngay.
         *
         * Giữ mức `debug` và 3 ngày: khi test hỏng vẫn soi được, mà không phình đĩa.
         */
        'testing' => [
            'driver' => 'daily',
            'path' => storage_path('logs/testing.log'),
            'level' => 'debug',
            'days' => 3,
            'replace_placeholders' => true,
            'tap' => [\App\Logging\SanitizeUtf8Tap::class],
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => env('LOG_SLACK_USERNAME', 'Laravel Log'),
            'emoji' => env('LOG_SLACK_EMOJI', ':boom:'),
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'papertrail' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://'.env('PAPERTRAIL_URL').':'.env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
            'facility' => env('LOG_SYSLOG_FACILITY', LOG_USER),
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],

    ],

];
