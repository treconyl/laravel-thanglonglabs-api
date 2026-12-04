<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Dọn ảnh gốc TRÙNG NỘI DUNG còn sót trong thư mục nháp của khách.
 *
 * `OrderImageUploadService` nay khử trùng lặp ngay lúc tải lên, nhưng chỉ chặn được
 * cái sinh ra TỪ NAY. Quét đĩa 09/09/2026 cho thấy phần đã nằm sẵn: 26,77 GB ảnh gốc
 * nháp thì 14,55 GB (2.044 file) là bản y hệt từng byte, có tấm tới 17 bản — do vòng
 * lặp `_1`, `_2`… cũ chỉ so TÊN file.
 *
 * Hai mức, mặc định chỉ chạy mức an toàn:
 *
 * 1. **Mặc định** — xoá bản nháp mà nội dung ĐÃ nằm trong thư mục đơn. Đơn đã tạo và
 *    đã có bản sao riêng, bản nháp này không ai cần nữa.
 * 2. **`--collapse`** — gộp cả các nhóm trùng nằm hoàn toàn trong thư mục nháp, giữ
 *    file cũ nhất. Rủi ro hơn: trình duyệt của khách đang dựng đơn có thể đang giữ URL
 *    của đúng bản bị xoá, tạo đơn sẽ báo "ảnh không còn trên máy chủ". Vì thế mức này
 *    phải bật tay và vẫn tôn trọng `--min-age-hours`.
 *
 * `--min-age-hours` (mặc định 24) là lưới chắn chính: chỉ đụng file đủ cũ, để phiên
 * đặt đơn đang mở không bị rút ảnh khỏi tay.
 *
 * Mặc định là DRY-RUN. Phải truyền `--force` mới xoá thật.
 */
class DedupeDraftImages extends Command
{
    protected $signature = 'orders:dedupe-draft-images
        {--force : Xoá thật. Không có cờ này thì chỉ báo cáo (dry-run)}
        {--collapse : Gộp luôn nhóm trùng nằm hoàn toàn trong thư mục nháp (rủi ro hơn)}
        {--min-age-hours=24 : Chỉ đụng file cũ hơn ngần này giờ}';

    protected $description = 'Dọn ảnh gốc trùng nội dung còn sót trong thư mục nháp của khách';

    /**
     * Thư mục KHÔNG được đụng tới, khớp `CleanupPublicStorage`.
     *
     * @var array<int, string>
     */
    private const PROTECTED_DIRECTORIES = [
        'admin',
        '11_frames_representatives',
        'delivery_proofs',
    ];

    public function handle(): int
    {
        $disk = Storage::disk('public');
        $force = (bool) $this->option('force');
        $collapse = (bool) $this->option('collapse');
        $minAgeHours = max(0, (int) $this->option('min-age-hours'));
        $cutoff = now()->subHours($minAgeHours)->getTimestamp();

        if (! $force) {
            $this->warn('DRY-RUN — không xoá gì. Thêm --force để xoá thật.');
        }

        [$draftFiles, $orderHashes] = $this->collect($disk, $cutoff);

        if ($draftFiles === []) {
            $this->info('Không có ảnh nháp nào đủ điều kiện.');

            return self::SUCCESS;
        }

        $this->info('Ảnh gốc nháp đủ tuổi: '.count($draftFiles));

        $deleted = 0;
        $freed = 0;
        $seen = [];

        foreach ($draftFiles as $path => $hash) {
            $inOrderTree = isset($orderHashes[$hash]);

            // Nhóm trùng nằm hoàn toàn trong nháp: giữ bản gặp đầu tiên (danh sách đã
            // sắp theo thời gian sửa, tức bản cũ nhất được giữ).
            $duplicateInDraft = isset($seen[$hash]);
            $seen[$hash] = true;

            if (! $inOrderTree && ! ($collapse && $duplicateInDraft)) {
                continue;
            }

            $reason = $inOrderTree ? 'đã có trong thư mục đơn' : 'trùng bản nháp cũ hơn';
            $freed += $this->sizeOf($disk, $path);
            $deleted++;

            $this->line(sprintf('  %s  (%s)', $path, $reason));

            if ($force) {
                $this->removeWithPreview($disk, $path);
            }
        }

        $this->newLine();
        $this->info(sprintf(
            '%s %d file, giải phóng %.2f GB.',
            $force ? 'Đã xoá' : 'Sẽ xoá',
            $deleted,
            $freed / 1024 / 1024 / 1024
        ));

        if (! $force && $deleted > 0) {
            $this->warn('Chạy lại kèm --force để thực hiện.');
        }

        return self::SUCCESS;
    }

    /**
     * Quét đĩa MỘT lượt, trả về ảnh gốc nháp đủ tuổi (đường dẫn ⇒ vân tay) và tập
     * vân tay của ảnh trong thư mục đơn.
     *
     * Chỉ băm file có kích thước xuất hiện nhiều hơn một lần: nội dung giống nhau thì
     * kích thước bắt buộc giống nhau, nên file có kích thước độc nhất không thể là bản
     * trùng — bỏ qua được phần lớn số byte phải đọc.
     *
     * @return array{0: array<string, string>, 1: array<string, true>}
     */
    private function collect(Filesystem $disk, int $cutoff): array
    {
        $draft = [];
        $order = [];
        $sizes = [];

        foreach ($this->topLevelDirectories($disk) as $directory) {
            $isOrderTree = $this->looksLikeOrderTree($directory);

            foreach ($this->filesIn($disk, $directory) as $file) {
                if (str_ends_with($file, '_preview.webp')) {
                    continue;
                }

                $size = $this->sizeOf($disk, $file);
                if ($size <= 0) {
                    continue;
                }

                $sizes[$size] = ($sizes[$size] ?? 0) + 1;

                if ($isOrderTree) {
                    $order[$file] = $size;

                    continue;
                }

                if ($this->modifiedAt($disk, $file) > $cutoff) {
                    continue;
                }

                $draft[$file] = $size;
            }
        }

        // Sắp ảnh nháp theo thời gian sửa để `--collapse` giữ lại bản CŨ NHẤT — bản mà
        // đơn đang dựng nhiều khả năng đang trỏ vào nhất.
        uksort($draft, fn (string $a, string $b): int => $this->modifiedAt($disk, $a) <=> $this->modifiedAt($disk, $b));

        $draftHashes = [];
        foreach ($draft as $file => $size) {
            if (($sizes[$size] ?? 0) < 2) {
                continue;
            }

            $hash = $this->hashOf($disk, $file);
            if ($hash !== null) {
                $draftHashes[$file] = $hash;
            }
        }

        $orderHashes = [];
        foreach ($order as $file => $size) {
            if (($sizes[$size] ?? 0) < 2) {
                continue;
            }

            $hash = $this->hashOf($disk, $file);
            if ($hash !== null) {
                $orderHashes[$hash] = true;
            }
        }

        return [$draftHashes, $orderHashes];
    }

    /**
     * Thư mục ĐƠN mang dạng `{Tháng}{Năm}` ở cấp cao nhất (vd `September2026`) — do
     * `moveOrderItemImages()` dựng. Thư mục nháp thì mang tên shop.
     */
    private function looksLikeOrderTree(string $directory): bool
    {
        return preg_match('/^[A-Z][a-z]+\d{4}$/', $directory) === 1;
    }

    /**
     * @return array<int, string>
     */
    private function topLevelDirectories(Filesystem $disk): array
    {
        try {
            $directories = $disk->directories();
        } catch (Throwable $e) {
            $this->warn('Không liệt kê được thư mục gốc: '.$e->getMessage());

            return [];
        }

        return array_values(array_filter(
            $directories,
            static fn (string $d): bool => ! in_array(basename($d), self::PROTECTED_DIRECTORIES, true)
        ));
    }

    /**
     * @return array<int, string>
     */
    private function filesIn(Filesystem $disk, string $directory): array
    {
        try {
            return $disk->allFiles($directory);
        } catch (Throwable $e) {
            $this->warn('Bỏ qua '.$directory.': '.$e->getMessage());

            return [];
        }
    }

    private function hashOf(Filesystem $disk, string $path): ?string
    {
        try {
            $absolute = $disk->path($path);
            $hash = is_file($absolute) ? md5_file($absolute) : null;

            return is_string($hash) ? $hash : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private function sizeOf(Filesystem $disk, string $path): int
    {
        try {
            return (int) $disk->size($path);
        } catch (Throwable $e) {
            return 0;
        }
    }

    private function modifiedAt(Filesystem $disk, string $path): int
    {
        try {
            return (int) $disk->lastModified($path);
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Xoá ảnh gốc kèm bản `_preview.webp` đi cùng — bỏ preview lại là để rác trỏ vào
     * ảnh gốc không còn.
     */
    private function removeWithPreview(Filesystem $disk, string $path): void
    {
        try {
            $disk->delete($path);

            $preview = dirname($path).'/'.pathinfo($path, PATHINFO_FILENAME).'_preview.webp';
            if ($disk->exists($preview)) {
                $disk->delete($preview);
            }
        } catch (Throwable $e) {
            $this->warn('Không xoá được '.$path.': '.$e->getMessage());
        }
    }
}
