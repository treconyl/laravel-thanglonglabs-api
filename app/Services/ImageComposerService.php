<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ImageComposerService
{
    private string $baseUrl;

    public function __construct()
    {
        $this->baseUrl = config('services.workshop.url', 'http://127.0.0.1:8001');
    }

    /**
     * Compose multiple images into a single print sheet.
     *
     * @param  array<int, array{url: string, width_cm: float, height_cm: float, photo_code?: string, group_qr_payload?: string, face_type?: string, copies?: int}>  $images
     * @return array{success: bool, composed_image_url?: string, error?: string, utilization?: float, layout?: array}
     */
    public function composeImages(
        array $images,
        string $orderCode = '',
        string $customerName = '',
        bool $rush = false,
        string $barcode = '',
        bool $isStaffRush = false,
        ?string $priorityMark = null,
        bool $isLab = false,
        ?string $deliveryNotes = null
    ): array {
        $orderCode = $orderCode ?: 'BATCH';
        $customerName = $customerName ?: $orderCode;

        Log::info("[ImageComposer] [{$orderCode}] === REQUEST START ===", [
            'url' => $this->baseUrl,
            'barcode' => $barcode,
            'images_count' => count($images),
            'rush' => $rush,
            'is_staff_rush' => $isStaffRush,
            'priority_mark' => $priorityMark,
            'is_lab' => $isLab,
            'has_delivery_notes' => $deliveryNotes !== null && trim($deliveryNotes) !== '',
        ]);

        if (empty($images)) {
            Log::warning("[ImageComposer] [{$orderCode}] No images provided");

            return [
                'success' => false,
                'error' => 'No images provided',
            ];
        }

        // Log image details
        foreach ($images as $i => $img) {
            // mb_substr (không phải substr) — cắt theo KÝ TỰ, tránh cắt giữa ký tự đa byte
            // (tên file tiếng Việt) sinh byte lửng làm hỏng UTF-8 của file log.
            Log::info("[ImageComposer] [{$orderCode}] Image {$i}: {$img['width_cm']}x{$img['height_cm']}cm - ".mb_substr((string) $img['url'], 0, 50).'...');
        }

        $startTime = microtime(true);

        try {
            $payload = [
                'barcode' => $barcode,
                'rush' => $rush,
                'is_staff_rush' => $isStaffRush,
                'priority_mark' => $priorityMark,
                'is_lab' => $isLab,
                'delivery_notes' => $deliveryNotes,
                'order_code' => $orderCode,
                'customer_name' => $customerName,
                'images' => array_map(fn ($img) => [
                    'url' => $img['url'],
                    'width_cm' => (float) $img['width_cm'],
                    'height_cm' => (float) $img['height_cm'],
                    'photo_code' => $img['photo_code'] ?? null,
                    // Mã QR đơn con ({mã đơn}-ITEM{id}) — xưởng in lên tờ ảnh để app
                    // quét nhận diện cả nhóm. Không gửi thì tờ in không có QR nhóm
                    // và app quét không ra đơn.
                    'group_qr_payload' => $img['group_qr_payload'] ?? null,
                    // Mặt ảnh / loại giấy in — bên xưởng dùng để phân thư mục theo giấy.
                    'face_type' => $img['face_type'] ?? null,
                    // Số lượng bản in của item (số lượng bản) — bên xưởng ghi x{n} vào
                    // tên file/thư mục để biết in bao nhiêu bản. Mặc định 1.
                    'copies' => (int) ($img['copies'] ?? 1),
                    'client_filename' => $img['client_filename'] ?? null,
                    'client_folder' => $img['client_folder'] ?? null,
                    'product_name' => $img['product_name'] ?? null,
                    'album_lining' => isset($img['album_lining']) ? (bool) $img['album_lining'] : null,
                    // Danh mục sản phẩm — xưởng dùng để chọn danh mục nào được AI upscale.
                    'category_code' => $img['category_code'] ?? null,
                    'category_name' => $img['category_name'] ?? null,
                ], $images),
            ];

            $response = Http::timeout(120)
                ->post("{$this->baseUrl}/compose", $payload);

            $elapsed = round((microtime(true) - $startTime) * 1000);

            if ($response->successful()) {
                $data = $response->json();

                Log::info("[ImageComposer] [{$orderCode}] === SUCCESS === {$elapsed}ms", [
                    'utilization' => $data['utilization'] ?? 0,
                    'images_placed' => $data['images_placed'] ?? 0,
                    'output_path' => $data['composed_image_path'] ?? null,
                ]);

                return [
                    'success' => true,
                    'barcode' => $data['barcode'] ?? $barcode,
                    'composed_image_url' => $data['composed_image_url'] ?? null,
                    'composed_image_path' => $data['composed_image_path'] ?? null,
                    'cut_txt_url' => $data['cut_txt_url'] ?? null,
                    'sheet_width_cm' => $data['sheet_width_cm'] ?? null,
                    'actual_height_cm' => $data['actual_height_cm'] ?? 0,
                    'utilization' => $data['utilization'] ?? 0,
                    'layout' => $data['layout'] ?? [],
                    'images_placed' => $data['images_placed'] ?? 0,
                    'images_total' => $data['images_total'] ?? count($images),
                ];
            }

            $errorDetail = $response->json('detail') ?? $response->body();
            Log::error("[ImageComposer] [{$orderCode}] === API ERROR === {$elapsed}ms", [
                'status' => $response->status(),
                'detail' => $errorDetail,
                'body' => substr($response->body(), 0, 500),
            ]);

            return [
                'success' => false,
                'error' => "API error: {$errorDetail}",
            ];

        } catch (ConnectionException $e) {
            $elapsed = round((microtime(true) - $startTime) * 1000);
            Log::error("[ImageComposer] [{$orderCode}] === CONNECTION ERROR === {$elapsed}ms", [
                'message' => $e->getMessage(),
                'url' => $this->baseUrl,
            ]);

            return [
                'success' => false,
                'error' => "Connection failed: {$e->getMessage()}",
            ];

        } catch (\Throwable $e) {
            $elapsed = round((microtime(true) - $startTime) * 1000);
            Log::error("[ImageComposer] [{$orderCode}] === EXCEPTION === {$elapsed}ms", [
                'type' => get_class($e),
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }
}
