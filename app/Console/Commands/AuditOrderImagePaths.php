<?php

namespace App\Console\Commands;

use App\Models\OrderItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Rà soát `order_items.images` / `original_images` tìm đường dẫn KHÔNG nằm trong
 * thư mục đơn chuẩn `{Tháng}{Năm}/{ngày}/{khách}/{mã đơn}/{mã hạng mục}/`.
 *
 * Đường dẫn lọt ra ngoài = đơn đang trỏ vào thư mục NHÁP của khách, mà thư mục nháp
 * bị `storage:cleanup-public` dọn sau ~48h → đơn trỏ vào 404 và xưởng không lấy được
 * ảnh. Quét 31/08/2026 tìm ra 7 đơn như vậy (2600LC, 2600LL, 2600QD, 2600WK, 2600X6,
 * 2600ZT), sinh ra từ nhánh nuốt lỗi trong `OrderCreationService::moveOrderItemImages()`
 * lúc đĩa VPS đầy 100% khiến `Storage::copy()` ném.
 *
 * Nhánh đó nay ném lỗi thật, nên lệnh này là lưới an toàn để phát hiện sớm nếu còn
 * đường nào khác lọt qua.
 */
class AuditOrderImagePaths extends Command
{
    /**
     * Thư mục đơn chuẩn luôn bắt đầu bằng `{Tháng}{Năm}/`, ví dụ `August2026/`.
     */
    private const ORDER_FOLDER_PATTERN = '#^[A-Z][a-z]+\d{4}/#';

    protected $signature = 'orders:audit-image-paths {--check-files : Kiểm tra thêm file còn trên đĩa hay không} {--json : In JSON thay vì bảng}';

    protected $description = 'Tìm order_items có ảnh trỏ ra ngoài thư mục đơn chuẩn (dấu hiệu URL sẽ chết)';

    public function handle(): int
    {
        $checkFiles = (bool) $this->option('check-files');
        $rows = [];

        OrderItem::query()
            ->with('order:id,code,status')
            ->select(['id', 'order_id', 'images', 'original_images'])
            ->chunkById(500, function ($items) use (&$rows, $checkFiles): void {
                foreach ($items as $item) {
                    foreach (['images', 'original_images'] as $column) {
                        $values = $item->{$column};
                        if (! is_array($values)) {
                            continue;
                        }

                        foreach ($values as $url) {
                            if (! is_string($url) || trim($url) === '') {
                                continue;
                            }

                            $path = $this->relativePath($url);
                            if (preg_match(self::ORDER_FOLDER_PATTERN, $path) === 1) {
                                continue;
                            }

                            $rows[] = [
                                'order' => $item->order?->code ?? '(khong ro)',
                                'status' => $item->order?->status ?? '-',
                                'item_id' => $item->id,
                                'column' => $column,
                                'path' => $path,
                                'file' => $checkFiles
                                    ? (Storage::disk('public')->exists($path) ? 'CON' : 'MAT')
                                    : '-',
                            ];
                        }
                    }
                }
            });

        if ($rows === []) {
            $this->info('Khong co anh nao tro ra ngoai thu muc don chuan.');

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->table(['Don', 'Trang thai', 'Item', 'Cot', 'Duong dan', 'File'], $rows);
        }

        $this->warn(count($rows).' anh dang tro ra ngoai thu muc don chuan.');

        // Chạy theo lịch thì không ai đọc stdout — phải vào log mới cảnh báo được.
        Log::error('[AuditOrderImagePaths] Có ảnh trỏ ra ngoài thư mục đơn chuẩn', [
            'count' => count($rows),
            'rows' => array_slice($rows, 0, 20),
        ]);

        // Exit code 1 để cron/CI bắt được, giống mọi lệnh kiểm tra khác.
        return self::FAILURE;
    }

    /**
     * Đổi URL ảnh (`/storage/...`) thành đường dẫn tương đối của public disk.
     */
    private function relativePath(string $url): string
    {
        $path = trim($url);

        if (str_starts_with($path, '/storage/')) {
            return substr($path, strlen('/storage/'));
        }

        if (str_starts_with($path, 'storage/')) {
            return substr($path, strlen('storage/'));
        }

        return ltrim($path, '/');
    }
}
