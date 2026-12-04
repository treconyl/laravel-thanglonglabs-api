<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\LogRecord;

/**
 * Khử byte KHÔNG hợp lệ UTF-8 trong message + context TRƯỚC khi ghi ra file log.
 *
 * Nguồn thường gặp: tên file tiếng Việt bị cắt giữa ký tự đa byte (vd `substr` theo
 * byte thay vì `mb_substr`), dữ liệu người dùng, message exception... Chỉ 1 byte lửng
 * (vd `\xC4` thiếu byte nối) là đủ làm trình soạn thảo / trình xem log không mở nổi
 * file (kể cả file rất nhỏ). Đây là lưới an toàn chung: dù nguồn nào lọt byte hỏng,
 * log vẫn luôn là UTF-8 hợp lệ.
 *
 * Dùng làm 'tap' cho channel 'daily'/'single' trong config/logging.php.
 */
class SanitizeUtf8Tap
{
    public function __invoke(Logger $logger): void
    {
        $processor = static fn (LogRecord $record): LogRecord => $record->with(
            message: mb_scrub($record->message, 'UTF-8'),
            context: self::scrub($record->context),
            extra: self::scrub($record->extra),
        );

        // Gắn ở tầng HANDLER (không chỉ logger) để áp dụng cả khi log qua channel
        // 'stack' — stack tái sử dụng chính các handler này.
        foreach ($logger->getLogger()->getHandlers() as $handler) {
            if ($handler instanceof ProcessableHandlerInterface) {
                $handler->pushProcessor($processor);
            }
        }
    }

    /** Đệ quy khử UTF-8 hỏng cho string và mảng; giữ nguyên kiểu khác (số, object...). */
    private static function scrub(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_scrub($value, 'UTF-8');
        }

        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                $clean[is_string($key) ? mb_scrub($key, 'UTF-8') : $key] = self::scrub($item);
            }

            return $clean;
        }

        return $value;
    }
}
