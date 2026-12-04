<?php

namespace App\Services\Order;

use App\Models\Order;
use Illuminate\Support\Facades\Log;
use Throwable;

class CounterPrintNoteService
{
    /**
     * Ghi một bản ghi vào pos_counter_notes.json để máy in POS-80 tại Quầy tự động in phiếu.
     */
    public static function append(
        string $content,
        string $author = 'Hệ thống',
        string $title = 'GHI CHÚ CHO QUẦY',
        ?Order $order = null,
        string $actionType = 'NOTE'
    ): ?array {
        try {
            $filePath = storage_path('app/pos_counter_notes.json');
            $notes = [];
            $startOfToday = now('Asia/Ho_Chi_Minh')->startOfDay()->timestamp;

            if (is_file($filePath)) {
                $raw = @file_get_contents($filePath);
                if (is_string($raw) && trim($raw) !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        $notes = array_values(array_filter($decoded, static function ($item) use ($startOfToday) {
                            return is_array($item)
                                && ! empty($item['code'])
                                && ((int) ($item['created_ts'] ?? 0)) >= $startOfToday;
                        }));
                    }
                }
            }

            $existingCodes = array_flip(array_map(
                static fn ($n) => strtoupper((string) ($n['code'] ?? '')),
                $notes
            ));

            $baseCode = 'GC' . now('Asia/Ho_Chi_Minh')->format('His');
            $code = $baseCode;
            $attempt = 1;
            while (isset($existingCodes[$code])) {
                $code = $baseCode . ($attempt % 10);
                $attempt++;
                if ($attempt > 9) {
                    $code = 'GC' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
                    break;
                }
            }

            $nowUtc = now()->utc();
            $note = [
                'id' => (int) round(microtime(true) * 1000),
                'code' => $code,
                'title' => trim($title) !== '' ? trim($title) : 'GHI CHÚ CHO QUẦY',
                'content' => mb_substr(trim($content), 0, 2000),
                'author' => trim($author) !== '' ? trim($author) : 'Hệ thống',
                'action_type' => $actionType,
                'order_id' => $order?->id,
                'order_code' => $order?->code,
                'customer_name' => $order ? (trim((string) ($order->shop_name ?? '')) ?: trim((string) ($order->customer_name ?? ''))) : null,
                'created_at' => $nowUtc->format('Y-m-d H:i:s'),
                'created_ts' => time(),
            ];

            array_unshift($notes, $note);
            $notes = array_slice($notes, 0, 50);

            @file_put_contents(
                $filePath,
                json_encode($notes, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
                LOCK_EX
            );
            @chmod($filePath, 0664);
            @chown($filePath, 'www');
            @chgrp($filePath, 'www');

            return $note;
        } catch (Throwable $e) {
            Log::warning('[CounterPrintNote] append failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Tạo phiếu in thông báo hủy đơn cho Quầy trên máy POS-80:
     * - Khách hủy trên web: {Tên khách} - {Mã đơn} - Khách hủy: {Nội dung khách hủy} (hoặc "- Khách hủy đơn" nếu không ghi lý do).
     * - Nhân viên hủy đơn: {Tên khách} - {Mã đơn} - Nhân viên hủy đơn: {Tên nhân viên} (kèm lý do nếu có).
     */
    public static function createOrderCancellationNote(
        Order $order,
        string $actorType = 'customer',
        ?string $actorName = null,
        ?string $reason = null
    ): ?array {
        $customerName = trim((string) ($order->shop_name ?? ''))
            ?: trim((string) ($order->customer_name ?? ''))
            ?: trim((string) ($order->delivery_name ?? ''))
            ?: 'Khách hàng';

        $cleanReason = trim((string) $reason);
        // Bỏ qua các nhãn tạm dừng / placeholder của hệ thống
        if (str_starts_with($cleanReason, '[TẠM DỪNG')) {
            $cleanReason = '';
        }

        if ($actorType === 'staff') {
            $staffName = trim((string) ($actorName ?: 'Nhân viên'));
            if ($cleanReason !== '') {
                $content = "{$customerName} - {$order->code} - Nhân viên hủy đơn: {$staffName} (Lý do: {$cleanReason})";
            } else {
                $content = "{$customerName} - {$order->code} - Nhân viên hủy đơn: {$staffName}";
            }
            $author = $staffName;
        } else {
            // customer (web)
            if ($cleanReason !== '') {
                $content = "{$customerName} - {$order->code} - Khách hủy: {$cleanReason}";
            } else {
                $content = "{$customerName} - {$order->code} - Khách hủy đơn";
            }
            $author = 'Khách hàng';
        }

        return self::append(
            content: $content,
            author: $author,
            title: 'GHI CHÚ CHO QUẦY',
            order: $order,
            actionType: 'CANCEL_ORDER'
        );
    }
}
