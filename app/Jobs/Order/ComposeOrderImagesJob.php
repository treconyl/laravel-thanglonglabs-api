<?php

namespace App\Jobs\Order;

use App\Models\Order;
use App\Models\OrderItem;
use App\Services\ImageComposerService;
use App\Support\ResolvesOriginalImage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ComposeOrderImagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use ResolvesOriginalImage;

    /**
     * Nhãn thư mục xưởng dùng cho ảnh ruột album, thay cho tên giấy.
     */
    private const ALBUM_FACE_TYPE = 'album';

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = 300;

    public function __construct(
        public Order $order
    ) {}

    public function handle(ImageComposerService $composer): void
    {
        $orderCode = $this->order->code;

        // Đơn còn chờ thanh toán trước khi sản xuất (13/09/2026): KHÔNG gửi ảnh xuống xưởng.
        // Mọi đường đẩy ảnh (kéo về "Nhận in", "Gửi lại xuống", lệnh cứu đơn kẹt) đều đi qua
        // job này nên chặn một chỗ ở đây. `SerializesModels` nạp lại đơn từ DB lúc job chạy
        // nên cờ luôn là cờ mới nhất.
        if ($this->order->requiresPaymentConfirmation()) {
            Log::info("[ComposeOrder] [{$orderCode}] Bỏ qua: đơn chờ thanh toán trước khi sản xuất.");

            return;
        }

        Log::info("[ComposeOrder] [{$orderCode}] Job started");

        $this->order->loadMissing(['items.photos', 'items.product.category']);

        $baseUrl = rtrim(config('app.url'), '/');
        $images = [];
        $photoIds = [];
        $previewFallbacks = 0;

        foreach ($this->order->items as $item) {
            $itemImages = $item->images ?? [];
            $itemOriginals = $item->original_images ?? [];
            $widthCm = (float) ($item->width_cm ?? 10);
            $heightCm = (float) ($item->height_cm ?? 15);
            // Mặt ảnh (loại giấy in) để bên xưởng phân thư mục theo giấy phù hợp.
            $faceType = $this->resolveFaceTypeLabel($item);
            // Số lượng bản in của item (số lượng bản) — vd khách đặt 2 khung ảnh phóng.
            $copies = max(1, (int) ($item->quantity ?? 1));
            $rawNotes = trim((string) ($item->notes ?? ''));
            if ($rawNotes !== '' && preg_match('/\.(?:jpe?g|png|webp|tif|tiff|psd)$/i', $rawNotes)) {
                $clientFolder = trim((string) ($item->product?->name ?: $item->product_name));
            } else {
                $clientFolder = $rawNotes !== '' ? $rawNotes : trim((string) ($item->product?->name ?: $item->product_name));
            }

            $photosByFilename = $item->photos->keyBy(fn ($photo) => basename((string) $photo->filename));
            // `photos.filename` theo quy ước "{cỡ}_{chất liệu}_ITEM{id}_{seq}.{ext}" KHÁC hẳn basename
            // trong `items.images` ("..._preview.webp") ⇒ khớp theo TÊN FILE luôn trượt ⇒ payload rỗng
            // ⇒ xưởng in ra QR mã đơn TỔNG. Ảnh thứ $idx ứng photo có `sequence` = $idx+1 (đúng quy ước
            // GenerateOrderRecognitionArtifactsJob dùng để dò ngược ảnh) ⇒ khớp theo SEQUENCE trước.
            $photosBySequence = $item->photos->keyBy(fn ($photo) => (int) $photo->sequence);
            // QR = mã ĐƠN CON, dùng chung cho MỌI ảnh của item ⇒ không phụ thuộc việc khớp từng ảnh.
            // Mâm ghép gom theo chất liệu/khổ và có thể trộn nhiều đơn, nên QR phải phân biệt được
            // ĐƠN CON — mã đơn tổng là sai.
            $itemQrPayload = $item->photos->first()?->group_qr_payload;

            foreach ($itemImages as $idx => $url) {
                if (! is_string($url) || trim($url) === '') {
                    continue;
                }

                $previewUrl = trim($url);
                if (str_starts_with($previewUrl, '/')) {
                    $previewUrl = $baseUrl.$previewUrl;
                }

                // Khớp theo SEQUENCE (nguồn tin cậy); giữ khớp theo tên file làm dự phòng cho
                // đơn cũ / trường hợp mảng images không liên tục.
                $matchedPhoto = $photosBySequence->get($idx + 1)
                    ?? $photosByFilename->get(basename(parse_url($previewUrl, PHP_URL_PATH) ?: $previewUrl));

                // Send the ORIGINAL full-resolution file to the upscaler, not the small
                // _preview.webp (≤1600px, q75) that is only meant for app display.
                // Prefer the original path persisted at order-creation time; fall back to
                // scanning the directory (legacy orders without `original_images`); fall
                // back to the preview only when the original is no longer on disk.
                $originalUrl = $this->resolveStoredOriginalUrl($itemOriginals[$idx] ?? null, $baseUrl)
                    ?? $this->resolveOriginalImageUrl($previewUrl, $baseUrl);
                if ($originalUrl === null && str_ends_with($previewUrl, '_preview.webp')) {
                    $previewFallbacks++;
                }

                $images[] = [
                    'url' => $originalUrl ?? $previewUrl,
                    'width_cm' => $widthCm,
                    'height_cm' => $heightCm,
                    'photo_code' => $matchedPhoto?->code,
                    'group_qr_payload' => $matchedPhoto?->group_qr_payload ?? $itemQrPayload,
                    'face_type' => $faceType,
                    'copies' => $copies,
                    'client_filename' => $this->resolveClientFilename($item, $idx, $originalUrl ?? $previewUrl),
                    'client_folder' => $clientFolder,
                    'product_name' => $item->product?->name ?: $item->product_name,
                    'album_lining' => (bool) $item->album_lining,
                    'category_code' => $item->product?->category?->code,
                    'category_name' => $item->product?->category?->name,
                ];

                if ($matchedPhoto) {
                    $photoIds[] = $matchedPhoto->id;
                }
            }
        }

        if (empty($images)) {
            Log::warning("[ComposeOrder] [{$orderCode}] No images found in order items");

            return;
        }

        if ($previewFallbacks > 0) {
            Log::warning("[ComposeOrder] [{$orderCode}] {$previewFallbacks} ảnh phải dùng _preview (không tìm thấy ảnh gốc) — chất lượng in có thể giảm.");
        }

        // Thiếu mã đơn con ⇒ xưởng ghép rơi về QR mã đơn TỔNG (sidecar `_qrmap.json` không được ghi),
        // mâm trộn nhiều đơn sẽ không phân biệt được đơn con. Log to để phát hiện ngay, đừng im lặng.
        $missingQr = count(array_filter($images, fn ($img) => empty($img['group_qr_payload'])));
        if ($missingQr > 0) {
            Log::warning("[ComposeOrder] [{$orderCode}] {$missingQr}/".count($images).' ảnh THIẾU group_qr_payload — QR chân ảnh sẽ rơi về mã đơn tổng (sai). Kiểm GenerateOrderRecognitionArtifactsJob đã chạy chưa.');
        }

        Log::info("[ComposeOrder] [{$orderCode}] Sending ".count($images).' images to composer');

        try {
            $customerName = trim((string) ($this->order->shop_name ?? ''))
                ?: trim((string) ($this->order->customer_name ?? ''))
                ?: trim((string) ($this->order->delivery_name ?? ''))
                ?: $orderCode;

            $isLabMachine = false;
            $togglesFile = storage_path('app/compositor_toggles_config.json');
            if (is_file($togglesFile)) {
                $togglesRaw = @file_get_contents($togglesFile);
                $togglesData = is_string($togglesRaw) ? json_decode($togglesRaw, true) : null;
                if (is_array($togglesData) && ! empty($togglesData['lab_4k_all_customers'])) {
                    $isLabMachine = true;
                }
            }
            $orderUser = $this->order->user;
            if (! $isLabMachine && $orderUser) {
                $owner = $orderUser->isSubaccount() ? ($orderUser->parentAccount ?? $orderUser) : $orderUser;
                $conv = $owner?->convention;
                if ($conv?->print_lab_machine) {
                    $isLabMachine = true;
                }
            }

            if ($isLabMachine && !preg_match('/\bLAB\b/i', $customerName)) {
                $customerName = "{$customerName} LAB";
            }

            $priorityMark = \App\Services\Order\PriorityCustomerService::resolvePriorityMark($this->order) ?? 'none';
            $deliveryNotes = trim((string) ($this->order->delivery_notes ?? ''));

            $result = $composer->composeImages(
                images: $images,
                orderCode: $orderCode,
                customerName: $customerName,
                rush: (bool) $this->order->rush,
                isStaffRush: (bool) $this->order->is_staff_rush,
                priorityMark: $priorityMark,
                isLab: $isLabMachine,
                deliveryNotes: $deliveryNotes !== '' ? $deliveryNotes : null,
            );

            if (! $result['success']) {
                $errorMsg = $result['error'] ?? 'Unknown error';
                Log::error("[ComposeOrder] [{$orderCode}] Compose failed", ['error' => $errorMsg]);
                throw new \RuntimeException("Compose failed: {$errorMsg}");
            }

            Log::info("[ComposeOrder] [{$orderCode}] Compose successful", [
                'utilization' => $result['utilization'] ?? 0,
                'images_placed' => $result['images_placed'] ?? 0,
                'composed_url' => $result['composed_image_url'] ?? null,
            ]);
        } catch (Throwable $e) {
            Log::error("[ComposeOrder] [{$orderCode}] Exception", [
                'message' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Nhãn `face_type` gửi sang máy xưởng — chính là TÊN THƯ MỤC CON của đơn
     * (`{mã đơn}-{stt dòng} {nhãn}`).
     *
     * Album in trên chính giấy PP như "ảnh in giấy PP", nên để nguyên tên giấy thì
     * hai loại việc khác hẳn nhau rơi vào thư mục cùng tên "Giấy PP" và xưởng không
     * biết tệp nào là ruột album. Album ⇒ ghi thẳng "album"; loại khác giữ tên giấy.
     */
    private function resolveFaceTypeLabel(OrderItem $item): ?string
    {
        if ($item->isAlbum()) {
            return self::ALBUM_FACE_TYPE;
        }

        // Bổ sung nhận diện STANDEE (Category ID 13 hoặc Category code 'STD' hoặc Product code/name bắt đầu bằng STD)
        if ($this->isStandeeItem($item)) {
            return $this->resolveStandeeFaceTypeLabel($item);
        }

        $faceType = trim((string) ($item->face_type_name ?? '')) ?: null;

        // Bá»• sung nháº­n diá»‡n 8K Bo Viá»n (Bo Tráº¯ng / Bo Äen) tá»« ghi chÃº khÃ¡ch hÃ ng
        $borderTag = $this->resolve8kBorderTag($item);
        if ($borderTag) {
            $faceType = $faceType ? "{$faceType} {$borderTag}" : "8K {$borderTag}";
        }

        return $faceType;
    }

    private function isStandeeItem(OrderItem $item): bool
    {
        $catId = (int) ($item->product?->product_category_id ?? 0);
        $catCode = strtoupper(trim((string) ($item->product?->category?->code ?? '')));
        $catName = mb_strtoupper(trim((string) ($item->product?->category?->name ?? '')));
        if ($catId === 13 || $catCode === 'STD' || str_contains($catName, 'STANDEE')) {
            return true;
        }

        $pCode = strtoupper(trim((string) ($item->product?->code ?? $item->product_code ?? '')));
        $pName = strtoupper(trim((string) ($item->product?->name ?? $item->product_name ?? '')));
        if (str_starts_with($pCode, 'STD') || str_starts_with($pName, 'STD') || str_contains($pName, 'STANDEE')) {
            return true;
        }

        return false;
    }

    private function resolveStandeeFaceTypeLabel(OrderItem $item): string
    {
        $pCode = strtoupper(trim((string) ($item->product?->code ?? $item->product_code ?? '')));
        $pName = strtoupper(trim((string) ($item->product?->name ?? $item->product_name ?? '')));
        $faceName = mb_strtoupper(trim((string) ($item->face_type_name ?? '')));
        $combined = "{$pCode} {$pName} {$faceName}";

        // Standee 4KM (Standee 4K Mờ): mã STD...4KM hoặc mặt ảnh 4KM / Mờ
        if (str_contains($combined, '4KM') || str_contains($combined, '4K MỜ') || str_contains($combined, '4K MO') || $faceName === 'MỜ' || $faceName === 'MO') {
            return 'STD 4KM';
        }

        // Standee PP: mã STD...PP hoặc mặt ảnh PP
        if (str_contains($combined, 'PP')) {
            return 'STD PP';
        }

        $cleanFace = trim((string) ($item->face_type_name ?? ''));

        return $cleanFace !== '' ? "STD {$cleanFace}" : 'STD';
    }

    private function resolve8kBorderTag(OrderItem $item): ?string
    {
        $notesCombined = trim(($item->notes ?? '').' '.($item->print_note ?? ''));
        if ($notesCombined === '') {
            return null;
        }

        $clean = \Illuminate\Support\Str::slug($notesCombined, ' ');

        if (preg_match('/\b(?:8k\s*)?(?:untral|ultral|ultra|sieu\s*phang)?\s*bo\s*trang\b/i', $clean)) {
            return 'bo trang';
        }

        if (preg_match('/\b(?:8k\s*)?(?:untral|ultral|ultra|sieu\s*phang)?\s*bo\s*den\b/i', $clean)) {
            return 'bo den';
        }

        return null;
    }

    /**
     * Resolve a public URL from the original image path persisted on the order item
     * (`original_images`). Returns null when no path was stored or the file is no
     * longer on the public disk (e.g. cleaned up after the 48h fallback window).
     */
    private function resolveStoredOriginalUrl(?string $stored, string $baseUrl): ?string
    {
        if (! is_string($stored) || trim($stored) === '') {
            return null;
        }

        $path = parse_url(trim($stored), PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }

        $relative = ltrim($path, '/');
        if (str_starts_with($relative, 'storage/')) {
            $relative = substr($relative, strlen('storage/'));
        }

        if (! Storage::disk('public')->exists($relative)) {
            return null;
        }

        return $baseUrl.'/storage/'.$relative;
    }

    /**
     * Resolve the URL of the original full-resolution image that sits next to a
     * stored `_preview.webp` URL. Returns null when the URL is not a preview or
     * the original file is no longer on the public disk.
     */
    private function resolveOriginalImageUrl(string $previewUrl, string $baseUrl): ?string
    {
        $path = parse_url($previewUrl, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }

        $relative = ltrim($path, '/');
        if (str_starts_with($relative, 'storage/')) {
            $relative = substr($relative, strlen('storage/'));
        }

        $originalRelative = $this->resolveOriginalPathFromPreview($relative);
        if ($originalRelative === null || ! Storage::disk('public')->exists($originalRelative)) {
            return null;
        }

        return $baseUrl.'/storage/'.$originalRelative;
    }

        /**
     * Tra c?u t?n file g?c do kh?ch g?i (ph?c v? ??i so?t in ?n).
     */
    private function resolveClientFilename(OrderItem $item, int $idx, string $url): string
    {
        // 0. ??c tr?c ti?p t? client_filenames ?? ???c l?u tr? chu?n x?c
        $stored = $item->client_filenames;
        if (is_array($stored) && isset($stored[$idx]) && trim((string) $stored[$idx]) !== '') {
            return trim((string) $stored[$idx]);
        }

        $base = basename(parse_url($url, PHP_URL_PATH) ?: $url);

        // 1. T?n file trong ghi ch? item (vd "DSC04466.jpg")
        $itemNotes = trim((string) ($item->notes ?? ''));
        if (preg_match('/\.(?:jpe?g|png|webp|tif|tiff|psd)$/i', $itemNotes)) {
            $count = count((array) ($item->images ?? []));
            if ($count <= 1) {
                return $itemNotes;
            }
            $fn = pathinfo($itemNotes, PATHINFO_FILENAME);
            $ext = pathinfo($itemNotes, PATHINFO_EXTENSION);
            return "{$fn}_" . str_pad((string) ($idx + 1), 3, '0', STR_PAD_LEFT) . ".{$ext}";
        }

        // 2. T?n slug t? URL upload tr??c khi b?m hash (lo?i b? _[a-f0-9]{12})
        $clean = preg_replace('/_[a-f0-9]{12}(?:_preview)?(?:\.[^.]+)?$/i', '', $base);
        if ($clean !== '' && $clean !== $base && ! preg_match('/^\d+x\d+/i', $clean) && ! str_starts_with($clean, 'img_')) {
            $ext = pathinfo($base, PATHINFO_EXTENSION) ?: 'jpg';
            return "{$clean}.{$ext}";
        }

        return $base;
    }

    public function failed(Throwable $exception): void
    {
        Log::error("[ComposeOrder] [{$this->order->code}] Job failed permanently", [
            'message' => $exception->getMessage(),
        ]);
    }
}
