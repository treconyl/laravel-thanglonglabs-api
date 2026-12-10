<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\OrderStatusLog;
use App\Services\Upload\OrderImageUploadService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToListContents;
use Throwable;

class CleanupPublicStorage extends Command
{
    /**
     * Đuôi file được coi là ẢNH của khách. Ảnh không bao giờ bị dọn theo mốc 1 giờ
     * dành cho file rác — mất ảnh gốc là phải đi xin khách gửi lại.
     */
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'tif', 'tiff', 'bmp', 'psd'];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'storage:cleanup-public {--days= : Delete files older than this many days (deprecated)} {--hours=1 : Delete files older than this many hours} {--draft-image-hours=1 : Keep customer draft images (uploaded, no order yet) this many hours} {--preview-days=62 : Keep display previews this many days (2 months)} {--order-days=62 : Keep images of a FINISHED order this many days after the order was created (2 months)} {--original-hours=24 : Delete FULL-RES originals this many hours after order creation} {--original-days= : (deprecated) same as --original-hours but in days} {--original-minutes= : Delete FULL-RES originals this many minutes after the workshop took the order (status left created); --original-hours stays the fallback for orders the workshop never confirmed} {--midnight-yesterday : At 00:00 midnight, delete all original files from the previous calendar day}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete old files in storage/app/public except 11_frames_representatives';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $cutoff = now();

        if ($this->option('days') !== null) {
            $days = (int) $this->option('days');
            if ($days < 1) {
                $days = 1;
            }
            $cutoff = $cutoff->subDays($days);
            $this->warn('The --days option is deprecated. Using --hours instead is recommended.');
        } else {
            $hours = (int) $this->option('hours');
            if ($hours < 1) {
                $hours = 1;
            }
            $cutoff = $cutoff->subHours($hours);
        }

        $cutoffTimestamp = $cutoff->getTimestamp();

        // Preview + ảnh hiển thị đơn: 30 ngày → 7 → 4 (2026-08-31) → nay 62 ngày (2 tháng,
        // lịch trong routes/console.php). Sau mốc này admin/khách không xem lại được ảnh đơn cũ.
        $previewDays = max((int) $this->option('preview-days'), 1);
        $previewCutoff = now()->subDays($previewDays)->getTimestamp();

        // Ảnh gốc nằm trong thư mục đơn nhưng KHÔNG tra ra bản ghi đơn nào (đơn đã xoá,
        // thư mục mồ côi). Đi cùng mốc với ảnh gốc có đơn — cùng một lý do: bản thật
        // nằm ở ổ máy upscale dưới xưởng.
        $orderOriginalCutoff = now()->subHours($this->resolveOriginalHours())->getTimestamp();

        // Ảnh khách đã tải lên nhưng CHƯA bấm tạo đơn.
        //
        // Lịch sử mốc này: 1h → 48h (vì ảnh gốc bị dọn trước khi khách kịp chốt đơn,
        // xưởng nhận bản preview) → 1h lại, chốt 09/09/2026 theo yêu cầu chủ dự án:
        // phần lớn ảnh còn nằm đây là ảnh THỪA không dùng tới, và ảnh gốc nháp chiếm
        // 22,7 GB trong khi preview chỉ 0,12 GB.
        //
        // Lần này 1h AN TOÀN hơn lần trước vì nhánh nháp đã xoá gốc + preview cùng
        // lúc: khách chốt đơn muộn sẽ nhận 422 "tải lại ảnh" thay vì đơn ra đời
        // trỏ vào bản 1600px. Khách tải một loạt file 60–110MP rồi đi làm việc khác,
        // hơn một tiếng sau mới quay lại thì PHẢI tải lại — nới mốc này lên nếu
        // xưởng bắt đầu than khách kêu tải lại nhiều.
        $draftImageHours = max((int) $this->option('draft-image-hours'), 1);
        $draftImageCutoff = now()->subHours($draftImageHours)->getTimestamp();

        // Ảnh của đơn đếm từ NGÀY TẠO ĐƠN, không phải ngày sửa file: file có thể bị
        // chép/đụng lại bất cứ lúc nào, còn ngày tạo đơn thì cố định.
        $orderDays = max((int) $this->option('order-days'), 1);
        $orderCutoff = now()->subDays($orderDays)->getTimestamp();

        // Ảnh GỐC full-res hết vai trò sớm hơn preview: khi đơn đã `produced` là
        // xưởng đã in và đóng gói xong, không còn lượt compose nào cần tới nó nữa.
        // Đây là khoản chiếm đĩa gần như tuyệt đối — quét 31/08/2026: ảnh gốc 70 GB
        // so với toàn bộ preview 0,5 GB. Giữ ảnh gốc tới mốc 7 ngày như preview là
        // lý do đĩa đầy 100%.
        //
        // 6h ở đây là bản LƯU TẠM trên VPS, không phải bản lưu trữ: máy upscale dưới
        // xưởng đã kéo ảnh gốc về ổ cứng của nó, bản trên VPS chỉ để phòng khi lượt
        // gửi xuống hỏng. Mốc từng là 48h (chốt 31/08/2026), 6h (chốt 09/09/2026, đĩa
        // 95%), nay 24h (lịch trong routes/console.php). Đừng nới lên để "cho chắc" —
        // chỗ giữ ảnh gốc lâu dài là ổ xưởng, không phải VPS.
        //
        // Cổng thời gian chỉ áp cho đơn đã xuống xưởng (`ai_dispatched_at`) hoặc đã vào
        // `printing` trở đi / huỷ — xem orderRetentionMap(). Đơn chưa xuống xưởng giữ ảnh gốc.
        $originalHours = $this->resolveOriginalHours();
        $originalCutoff = now()->subHours($originalHours)->getTimestamp();
        if ($this->option('midnight-yesterday')) {
            $endOfYesterday = now()->startOfDay()->getTimestamp() - 1;
            if ($endOfYesterday > $originalCutoff) {
                $originalCutoff = $endOfYesterday;
            }
            if ($endOfYesterday > $orderOriginalCutoff) {
                $orderOriginalCutoff = $endOfYesterday;
            }
        }

        // Xưởng đã nhận đơn (đơn rời `created`, callback xưởng ghi log) nghĩa là ảnh gốc
        // đã nằm trên ổ xưởng: bản trên VPS chỉ giữ thêm `--original-minutes` phút.
        // Đơn đã đẩy xuống nhưng xưởng chưa xác nhận vẫn đi theo mốc giờ ở trên.
        $originalMinutes = $this->option('original-minutes');
        $releasedCutoff = $originalMinutes === null
            ? null
            : now()->subMinutes(max((int) $originalMinutes, 1))->getTimestamp();

        $orders = $this->orderRetentionMap();

        $disk = Storage::disk('public');
        // "admin/" chứa tài sản catalog (frame_types, products, posts, settings...) —
        // KHÔNG phải upload nháp, không có ảnh _preview.webp đi kèm, nên nếu không
        // bảo vệ sẽ bị nhánh "draft" phía dưới xoá sau 1 giờ (mất ảnh khung/sản phẩm).
        $protectedPrefixes = ['11_frames_representatives/', 'admin/'];
        $isProtected = static function (string $path) use ($protectedPrefixes): bool {
            foreach ($protectedPrefixes as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    return true;
                }
            }

            return false;
        };
        $deletedFiles = 0;

        foreach ($this->listFilesResilient($disk) as $file) {
            if ($isProtected($file)) {
                continue;
            }

            // Chứng từ giao hàng (proof of delivery) là bằng chứng giao nhận — giữ vĩnh viễn.
            if (str_contains('/'.$file, '/delivery_proofs/')) {
                continue;
            }

            // Ảnh nằm trong thư mục của một đơn CÒN TRA ĐƯỢC trong DB thì số phận do
            // đơn quyết định, không do tuổi file:
            // - đơn chưa giao xong (kể cả đơn lỗi đang chờ xử lý) → GIỮ, dù bao lâu.
            //   Trước đây đơn kẹt quá hạn là mất ảnh giữa chừng, phải đi xin khách gửi lại.
            // - đơn đã giao / đã huỷ → đếm ngày từ `orders.created_at`.
            //
            // Đơn cũ không còn trong DB (đã xoá) và thư mục rác rơi xuống luật theo
            // tuổi file như cũ — cố ý, không đi cứu ngược quá khứ.
            $orderCode = $this->orderCodeFromPath($file);
            $order = $orderCode === null ? null : ($orders[$orderCode] ?? null);

            if ($order !== null) {
                // Ảnh gốc của đơn đã sản xuất xong đi theo mốc RIÊNG, ngắn hơn, và
                // không cần đợi đơn `delivered`: đơn nằm ở `produced` chờ giao cả
                // tuần vẫn đang giữ ảnh gốc vô thời hạn theo luật cũ.
                // Preview KHÔNG đi theo nhánh này — admin/khách còn phải xem được đơn.
                //
                // NGOẠI LỆ (chốt 03/09): chỉ xoá sớm ảnh gốc CÓ `_preview.webp` đi kèm.
                // Ảnh > 50MP bị bỏ qua khâu sinh preview
                // (OrderImageUploadService::MAX_PREVIEW_PIXELS, tránh PHP OOM) nên thư
                // mục hạng mục chỉ có ĐÚNG MỘT file: nó vừa là ảnh hiển thị cho
                // admin/khách, vừa là nguồn cho máy upscale. Xoá ở mốc 48h là mất luôn
                // bản xem lại, không còn bản nào khác để dựng lại. File đơn độc như vậy
                // phải đi theo mốc của preview — đúng như nhánh đơn mồ côi phía dưới
                // (`$order === null`) vẫn làm; guard đó bị sót khi nhánh này được thêm
                // ngày 31/08 (commit 4ddbd77).
                //
                // Đừng đổi thành "miễn trừ mọi ảnh gốc": ảnh gốc BÌNH THƯỜNG (có preview
                // đi kèm) mới là khoản chiếm 70 GB đĩa, vẫn phải chết đúng mốc 48h.
                // `str_ends_with` giữ lại làm đường tắt rẻ tiền cho preview — chính
                // hasSiblingPreview() cũng đã trả false cho chúng, nhưng phải gọi
                // `exists()` xuống đĩa cho từng file.
                if ($order['original_expendable']
                    && ! str_ends_with($file, '_preview.webp')
                    && ($order['created_at'] <= $originalCutoff
                        || ($releasedCutoff !== null
                            && $order['released_at'] !== null
                            && $order['released_at'] <= $releasedCutoff))
                ) {
                    if ($this->hasSiblingPreview($disk, $file) || $this->ensureSiblingPreview($disk, $file)) {
                        if ($disk->delete($file)) {
                            $deletedFiles++;
                        }

                        continue;
                    }
                }

                if (! $order['finished']) {
                    continue;
                }

                if ($order['created_at'] <= $orderCutoff && $disk->delete($file)) {
                    $deletedFiles++;
                }

                continue;
            }

            $path = $disk->path($file);
            if (! is_file($path)) {
                continue;
            }

            $modified = filemtime($path);
            if ($modified === false) {
                continue;
            }

            $isPreview = str_ends_with($file, '_preview.webp');
            $isOrderFile = preg_match('/\/OD[^\/]+/i', '/'.$file) === 1;

            // Ảnh NHÁP: đã tải lên nhưng chưa vào đơn nào (đơn tạo xong là
            // `moveOrderItemImages()` chuyển đi, nên thứ còn ở đây là khách bỏ dở
            // hoặc ảnh thừa không dùng tới).
            //
            // Xoá ảnh gốc VÀ preview CÙNG LÚC, cố ý. Nếu chỉ xoá ảnh gốc mà giữ
            // preview thì form của khách vẫn hiện ảnh, khách bấm tạo đơn vẫn qua
            // `buildMissingImageFilesErrors()` (nó kiểm URL preview), rồi đơn ra đời
            // với `original_images = null` và máy upscale nhận bản 1600px q75 — hỏng
            // IM LẶNG, không log, xưởng in ảnh mờ mà không ai biết. Xoá cả cặp thì
            // khách nhận 422 "tải lại ảnh" rõ ràng ngay ở khâu kiểm tra.
            if ($this->isDraftPath($file)) {
                $draftCutoff = $this->isImageFile($file) ? $draftImageCutoff : $cutoffTimestamp;

                if ($modified <= $draftCutoff && $disk->delete($file)) {
                    $deletedFiles++;
                }

                continue;
            }

            if ($isPreview) {
                // Previews are kept for 7 days
                if ($modified <= $previewCutoff) {
                    if ($disk->delete($file)) {
                        $deletedFiles++;
                    }
                }
            } elseif ($isOrderFile) {
                // Original order files on the VPS are kept for 48 hours as a fallback
                if ($modified <= $orderOriginalCutoff) {
                    if ($disk->delete($file)) {
                        $deletedFiles++;
                    }
                }
            } elseif (preg_match('#/[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*-\d{2,}/[^/]+$#', '/'.$file) === 1) {
                // A non-preview file living in an order item folder ("{orderCode}-{NN}/...").
                // This is a >50MP upload that skipped webp preview generation, so it has no
                // `_preview.webp` sibling and doubles as the display image AND the upscaler
                // source. Keep it the full 7 days like a preview — never purge it at the 1h
                // draft cutoff, otherwise both display and upscale lose the image.
                if ($modified <= $previewCutoff) {
                    if ($disk->delete($file)) {
                        $deletedFiles++;
                    }
                }
            } elseif ($modified <= $cutoffTimestamp && $disk->delete($file)) {
                // File lạc: không thuộc đơn nào, cũng không nằm trong thư mục nháp của
                // khách (rác tạm, tệp lỗi...). Đi theo mốc `--hours` mặc định 1 giờ.
                $deletedFiles++;
            }
        }

        $directories = [];
        try {
            $directories = $disk->allDirectories();
        } catch (UnableToListContents $e) {
            $this->warn('Skip directory cleanup (listing failed): '.$e->getMessage());
        }

        foreach ($directories as $directory) {
            if ($directory === '11_frames_representatives' || $isProtected($directory) || $isProtected($directory.'/')) {
                continue;
            }

            // Không đụng tới cây thư mục chứng từ giao hàng.
            if (str_contains('/'.$directory.'/', '/delivery_proofs/')) {
                continue;
            }

            // Thư mục có thể đã bị tiến trình khác (job xoá ảnh gốc, luồng upload) xoá
            // trong lúc lệnh chạy → allFiles() ném UnableToListContents. Bỏ qua, đừng
            // để cả lệnh cleanup chết (exit 1) như trước.
            //
            // `deleteDirectory()` phải nằm CHUNG lưới đó, không được để trần: bên
            // trong Flysystem nó duyệt lại cây thư mục (listDirectoryRecursively →
            // RecursiveDirectoryIterator, rồi SplFileInfo::getType()), nên khi thư mục
            // biến mất đúng lúc đang duyệt thì lỗi ném ra là RuntimeException /
            // UnexpectedValueException THÔ — không phải UnableToListContents, cũng
            // không phải UnableToDeleteDirectory (thứ duy nhất
            // FilesystemAdapter::deleteDirectory() nuốt hộ). Log 03/09: lệnh chết 3
            // lần, cả 3 stack trace đều dừng ở đúng dòng deleteDirectory này
            // (ba thư mục đơn khác nhau trong August2026/30/) — mà lệnh chết giữa chừng nghĩa là
            // phần đĩa còn lại của lượt quét đó không ai dọn.
            //
            // Bắt Throwable vì tập lỗi mà tầng SPL ném ra khi gặp race là không đóng;
            // thư mục bỏ sót sẽ được dọn ở lượt cron kế tiếp.
            try {
                if (count($disk->allFiles($directory)) === 0) {
                    $disk->deleteDirectory($directory);
                }
            } catch (Throwable $e) {
                $this->warn("Skip vanished/unreadable directory [{$directory}]: ".$e->getMessage());
            }
        }

        $this->info("Deleted {$deletedFiles} file(s).");

        return self::SUCCESS;
    }

    /**
     * Liệt kê toàn bộ file trên public disk một cách "chịu lỗi": đi theo từng thư
     * mục cấp 1, nếu một thư mục bị xoá giữa chừng (race condition với job xoá ảnh
     * gốc / luồng upload) thì bỏ qua đúng nhánh đó thay vì để cả lệnh chết.
     *
     * Thay thế `$disk->allFiles()` (liệt kê đệ quy toàn bộ) vốn ném
     * UnableToListContents nếu bất kỳ thư mục con nào biến mất khi đang duyệt.
     *
     * @return array<int, string>
     */
    private function listFilesResilient(Filesystem $disk): array
    {
        $files = [];

        try {
            $files = $disk->files();
        } catch (UnableToListContents $e) {
            $this->warn('Skip listing root files: '.$e->getMessage());
        }

        $topDirectories = [];
        try {
            $topDirectories = $disk->directories();
        } catch (UnableToListContents $e) {
            $this->warn('Skip listing root directories: '.$e->getMessage());

            return $files;
        }

        foreach ($topDirectories as $directory) {
            try {
                $files = array_merge($files, $disk->allFiles($directory));
            } catch (UnableToListContents $e) {
                $this->warn("Skip vanished/unreadable directory [{$directory}]: ".$e->getMessage());
            }
        }

        return $files;
    }

    /**
     * File có nằm trong thư mục NHÁP của khách không (đã tải lên, chưa vào đơn nào)?
     *
     * Dấu hiệu là THƯ MỤC HẠNG MỤC `{mã đơn}-{NN}/` ngay trước tên file —
     * `moveOrderItemImages()` luôn dọn ảnh vào `.../{mã đơn}/{mã đơn}-{NN}/`, nên
     * thiếu nó tức là chưa qua tay đơn nào. Dùng đúng mẫu mà nhánh ">50MP trong thư
     * mục hạng mục" phía trên đang dùng, để hai chỗ không thể lệch nhau.
     *
     * KHÔNG nhận diện bằng segment đầu (tên shop vs `{Tháng}{Năm}`): thư mục đơn còn
     * dạng cũ `2026/07/19/guest/ODKEEP-01/...` và `guest/ABCDEF-15/...`, nhận nhầm là
     * nháp thì xoá mất ảnh đơn sau 1 giờ.
     *
     * Nháp: `NHẬT HÀO ND/orders/September2026/09/anh.jpg`, và ảnh bìa
     * `NHẬT HÀO ND/September2026/09/covers/bia.jpg` — cả hai đều kết thúc bằng thư
     * mục ngày/`covers`, không có `-{NN}`.
     *
     * `admin/`, `11_frames_representatives/`, `delivery_proofs/` đã bị chặn từ trước
     * khi tới đây nên không lọt vào diện nháp.
     */
    private function isDraftPath(string $file): bool
    {
        return preg_match('#/[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*-\d{2,}/[^/]+$#', '/'.$file) !== 1;
    }

    /**
     * Số GIỜ giữ ảnh gốc full-res, tính từ lúc tạo đơn.
     *
     * `--original-days` là tên cũ, giữ lại để lệnh/script cũ không gãy; truyền nó thì
     * quy ra giờ. Truyền cả hai thì `--original-days` thắng, đúng như trước khi mốc
     * chuyển sang đơn vị giờ.
     */
    private function resolveOriginalHours(): int
    {
        if ($this->option('original-days') !== null) {
            return max((int) $this->option('original-days'), 1) * 24;
        }

        return max((int) $this->option('original-hours'), 1);
    }

    /**
     * Bảng tra `mã đơn => [đã xong?, ngày tạo]`, nạp một lần cho cả lượt quét.
     *
     * Chỉ 3 cột của vài trăm dòng nên rẻ hơn nhiều so với việc truy vấn theo từng
     * file — một thư mục đơn có thể chứa hàng chục ảnh.
     *
     * "Đã xong" = đã giao hoặc đã huỷ. Đơn lỗi (`failed`) CỐ TÌNH không tính là
     * xong: đang chờ người xử lý, mà xử lý thì cần ảnh.
     *
     * @return array<string, array{finished: bool, created_at: int}>
     */
    private function orderRetentionMap(): array
    {
        $finishedStatuses = [Order::STATUS_DELIVERED, Order::STATUS_CANCELLED];

        // Đơn đã in + đóng gói xong (hoặc đã huỷ) thì ảnh gốc không còn ai đọc:
        // ComposeOrderImagesJob chỉ chạy lại khi admin kéo đơn về `created` hoặc
        // tách đơn, cả hai đều xảy ra trước `produced`.
        $originalExpendableStatuses = array_merge(
            [Order::STATUS_PRINTING],
            Order::finalizedStatusList(),
            [Order::STATUS_CANCELLED],
        );

        $map = [];

        /** @var array<int, string> $releasedAtByOrder first time each order left `created` */
        $releasedAtByOrder = OrderStatusLog::query()
            ->where('status', '!=', Order::STATUS_CREATED)
            ->groupBy('order_id')
            ->selectRaw('order_id, MIN(created_at) AS released_at')
            ->pluck('released_at', 'order_id')
            ->all();

        Order::query()
            ->select(['id', 'code', 'status', 'ai_dispatched_at', 'created_at'])
            ->cursor()
            ->each(function (Order $order) use (&$map, $finishedStatuses, $originalExpendableStatuses, $releasedAtByOrder): void {
                $releasedAt = $order->status !== Order::STATUS_CREATED && isset($releasedAtByOrder[$order->id])
                    ? strtotime((string) $releasedAtByOrder[$order->id])
                    : false;
                $map[$order->code] = [
                    'finished' => in_array($order->status, $finishedStatuses, true),
                    'original_expendable' => $order->ai_dispatched_at !== null
                        || in_array($order->status, $originalExpendableStatuses, true),
                    'created_at' => (int) ($order->created_at?->getTimestamp() ?? 0),
                    'released_at' => $releasedAt === false ? null : $releasedAt,
                ];
            });

        return $map;
    }

    /**
     * Rút mã đơn ra từ đường dẫn ảnh, dựa vào thư mục hạng mục `{mã đơn}-{NN}`.
     *
     * Hợp với cả hai kiểu thư mục từng dùng:
     * `August2026/20/{shop}/2600LC/2600LC-01/...` và `2026/05/31/guest/ODTEST-01/...`.
     * Trả null khi thư mục cha không theo dạng đó (ảnh nháp, tài sản admin...).
     */
    private function orderCodeFromPath(string $file): ?string
    {
        $itemDirectory = basename(dirname($file));

        if (preg_match('/^(.+)-\d{2,}$/', $itemDirectory, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * File này có phải ảnh của khách không (xét theo đuôi file).
     */
    private function isImageFile(string $file): bool
    {
        return in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true);
    }

    /**
     * Whether a `_preview.webp` sibling (same directory + base name) exists for the
     * given original upload. Preview naming mirrors UploadController: `{base}_preview.webp`.
     */
    private function hasSiblingPreview(Filesystem $disk, string $file): bool
    {
        if (str_ends_with($file, '_preview.webp')) {
            return false;
        }

        $dir = dirname($file);
        $base = pathinfo($file, PATHINFO_FILENAME);
        $previewPath = ($dir === '.' ? '' : $dir.'/').$base.'_preview.webp';

        return $disk->exists($previewPath);
    }

    private function ensureSiblingPreview(Filesystem $disk, string $file): bool
    {
        if (str_ends_with($file, '_preview.webp') || ! $this->isImageFile($file)) {
            return false;
        }

        $dir = dirname($file);
        $base = pathinfo($file, PATHINFO_FILENAME);
        $previewPath = ($dir === '.' ? '' : $dir.'/').$base.'_preview.webp';

        if ($disk->exists($previewPath)) {
            return true;
        }

        try {
            $ok = app(OrderImageUploadService::class)
                ->generateWebpPreview($file, $previewPath, 1600, 1600, 50);

            if ($ok && $disk->exists($previewPath)) {
                return true;
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }
}
