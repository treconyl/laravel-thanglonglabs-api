<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * ?p danh s?ch s?n ph?m / th?ng s? (ch?t li?u, k?ch th??c, m? khung, s? l??ng, ph? ki?n)
 * v? danh s?ch ?nh m?i l?n c?c d?ng c?a m?t ??n r?i T?NH L?I TI?N.
 *
 * B?t bi?n ph?i gi? khi ??ng v?o file n?y:
 *  - Ti?n LU?N t?nh l?i qua `OrderCreationService::resolveOrderItemsForPricing()`
 *    v? ghi qua `AdminOrderEditService::apply()` (`OrderCreationService::persistOrderItem()`)
 *    ?? ??i t?n l?i file ?nh trong th? m?c ??n theo k?ch th??c / m? khung / s? l??ng m?i.
 *  - Chi?t kh?u tra theo KH?CH (t?i kho?n ch? shop), kh?ng theo ng??i ?ang ??ng nh?p
 *    ? v? th? `$customer` l? THAM S? B?T BU?C, h?m n?y c? ? KH?NG t? ??c `Auth::user()`.
 *  - B?n g?i ch?u tr?ch nhi?m m? transaction v? quy?t ??nh ai ???c s?a.
 */
class OrderItemsUpdateService
{
    public function __construct(
        protected OrderCreationService $orderCreation,
        protected UserNotificationService $notifications,
        protected AdminOrderEditService $adminEdit,
    ) {}

    /**
     * Chu?n ho? m?ng ???ng d?n ?nh v? d?ng t??ng ??i `/storage/...`
     *
     * @return array<int, string>
     */
    private function normalizeImagePaths(mixed $rawImages): array
    {
        if (! is_array($rawImages)) {
            return [];
        }

        $out = [];
        foreach ($rawImages as $img) {
            if (! is_string($img)) {
                continue;
            }
            $u = trim($img);
            if ($u === '') {
                continue;
            }
            if (str_starts_with($u, 'http://') || str_starts_with($u, 'https://')) {
                $parsed = parse_url($u, PHP_URL_PATH);
                $query = parse_url($u, PHP_URL_QUERY);
                if (is_string($parsed) && $parsed !== '') {
                    $u = $parsed.(is_string($query) && $query !== '' ? '?'.$query : '');
                }
            }
            if (! str_starts_with($u, '/')) {
                $u = '/'.$u;
            }
            $out[] = $u;
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items  payload `items[]` ?? validate
     * @param  User  $customer  ch? shop d?ng ?? tra chi?t kh?u
     * @param  User|null  $owner  ch? ??n d?ng ?? d?n ?nh v?o th? m?c shop
     * @param  array<int, string>  $consumedSources  ?nh nh?p c?n d?n sau khi commit
     * @return array{ok: bool, message: string, missing_after: int, total_images: int}
     */
    public function apply(Order $order, array $items, User $customer, ?User $owner = null, array &$consumedSources = [], bool $allowInactive = false): array
    {
        $missingBefore = $order->items->filter(static function (OrderItem $item) {
            return empty($item->images);
        })->count();

        $existing = $order->items->keyBy('id');
        $resolvedOwner = $owner ?? $order->user ?? $customer;

        $normalizedItems = [];
        foreach ($items as $row) {
            $id = isset($row['id']) && $row['id'] !== '' ? (int) $row['id'] : null;
            $current = $id !== null ? $existing->get($id) : null;

            if ($id !== null && ! $current) {
                return [
                    'ok' => false,
                    'message' => 'Sản phẩm không hợp lệ.',
                    'missing_after' => 0,
                    'total_images' => 0,
                ];
            }

            $productId = isset($row['product_id']) && (int) $row['product_id'] > 0
                ? (int) $row['product_id']
                : ($current ? (int) $current->product_id : 0);

            if ($productId <= 0) {
                return [
                    'ok' => false,
                    'message' => 'Vui lòng chọn đầy đủ sản phẩm (chuyên mục, kích thước, chất liệu, mã khung) cho từng nhóm ảnh.',
                    'missing_after' => 0,
                    'total_images' => 0,
                ];
            }

            $bd = $current && is_array($current->display_size_breakdown)
                ? $current->display_size_breakdown
                : [];

            $images = $this->normalizeImagePaths($row['images'] ?? ($current?->images ?? []));
            $extraImages = $this->normalizeImagePaths($row['extra_images'] ?? []);
            $extraImages3 = $this->normalizeImagePaths($row['extra_images_3'] ?? []);

            $normalizedItems[] = [
                'id' => $id,
                'product_id' => $productId,
                'extra_product_id' => array_key_exists('extra_product_id', $row)
                    ? $row['extra_product_id']
                    : ($bd[1]['product_id'] ?? null),
                'extra_product_id_3' => array_key_exists('extra_product_id_3', $row)
                    ? $row['extra_product_id_3']
                    : ($bd[2]['product_id'] ?? null),
                'quantity' => isset($row['quantity']) && (int) $row['quantity'] > 0
                    ? (int) $row['quantity']
                    : max(1, (int) ($current?->quantity ?? 1)),
                'images' => $images,
                'extra_images' => $extraImages,
                'extra_images_3' => $extraImages3,
                'client_filenames' => $row['client_filenames'] ?? null,
                'extra_client_filenames' => $row['extra_client_filenames'] ?? null,
                'extra_client_filenames_3' => $row['extra_client_filenames_3'] ?? null,
                'has_stand' => array_key_exists('has_stand', $row)
                    ? (bool) $row['has_stand']
                    : (bool) ($current?->has_stand ?? false),
                'has_hook' => array_key_exists('has_hook', $row)
                    ? (bool) $row['has_hook']
                    : (bool) ($current?->has_hook ?? false),
                'album_box' => array_key_exists('album_box', $row)
                    ? (bool) $row['album_box']
                    : (bool) ($current?->album_box ?? false),
                'album_box_type' => array_key_exists('album_box_type', $row)
                    ? $row['album_box_type']
                    : ($current?->album_box_type ?? null),
                'album_lining' => array_key_exists('album_lining', $row)
                    ? (bool) $row['album_lining']
                    : (bool) ($current?->album_lining ?? false),
                'orientation' => array_key_exists('orientation', $row)
                    ? $row['orientation']
                    : ($current?->orientation ?? null),
                'crop_ratio' => array_key_exists('crop_ratio', $row)
                    ? $row['crop_ratio']
                    : ($current?->crop_ratio ?? null),
                'bleed_mm' => array_key_exists('bleed_mm', $row)
                    ? $row['bleed_mm']
                    : ($current?->bleed_mm ?? null),
                'cnc_note' => array_key_exists('cnc_note', $row)
                    ? $row['cnc_note']
                    : ($current?->cnc_note ?? null),
                'notes' => array_key_exists('notes', $row)
                    ? $row['notes']
                    : ($current?->notes ?? null),
                'is_custom_size' => $isCustomRow = (array_key_exists('is_custom_size', $row)
                    ? (bool) $row['is_custom_size']
                    : (bool) ($current?->is_custom_size ?? false)),
                'custom_width_cm' => $isCustomRow
                    ? (array_key_exists('custom_width_cm', $row) && $row['custom_width_cm'] !== null
                        ? $row['custom_width_cm']
                        : ($current?->width_cm ?? null))
                    : null,
                'custom_height_cm' => $isCustomRow
                    ? (array_key_exists('custom_height_cm', $row) && $row['custom_height_cm'] !== null
                        ? $row['custom_height_cm']
                        : ($current?->height_cm ?? null))
                    : null,
                'custom_material' => $isCustomRow
                    ? (array_key_exists('custom_material', $row) && $row['custom_material'] !== null
                        ? $row['custom_material']
                        : ($current?->face_type_name ?? null))
                    : null,
                'custom_frame_code' => $isCustomRow
                    ? (array_key_exists('custom_frame_code', $row)
                        ? $row['custom_frame_code']
                        : ((int) ($current?->frame_price ?? 0) > 0 ? ($current?->frame_group_name ?? null) : null))
                    : null,
                'custom_frame_color' => $isCustomRow
                    ? (array_key_exists('custom_frame_color', $row)
                        ? $row['custom_frame_color']
                        : ((int) ($current?->frame_price ?? 0) > 0 ? ($current?->color_name ?? null) : null))
                    : null,
                'custom_has_edge' => $isCustomRow
                    ? (array_key_exists('custom_has_edge', $row)
                        ? (bool) $row['custom_has_edge']
                        : ($current?->frame_group_name === 'VIỀN'))
                    : false,
                'custom_edge_color' => $isCustomRow
                    ? (array_key_exists('custom_edge_color', $row)
                        ? $row['custom_edge_color']
                        : ($current?->frame_group_name === 'VIỀN' ? ($current?->frame_type_name ?? 'MT') : null))
                    : null,
                'pricing_size_label' => $isCustomRow
                    ? (array_key_exists('pricing_size_label', $row)
                        ? $row['pricing_size_label']
                        : ($current?->pricing_size_label ?? null))
                    : null,
                'face_price' => $isCustomRow
                    ? (array_key_exists('face_price', $row)
                        ? $row['face_price']
                        : ($current?->face_price ?? null))
                    : null,
                'frame_price' => $isCustomRow
                    ? (array_key_exists('frame_price', $row)
                        ? $row['frame_price']
                        : ($current?->frame_price ?? null))
                    : null,
            ];
        }

        $aspectRatioError = $this->validateAspectRatioForChangedItems($normalizedItems, $existing);
        if ($aspectRatioError !== null) {
            return [
                'ok' => false,
                'message' => $aspectRatioError,
                'missing_after' => 0,
                'total_images' => 0,
            ];
        }

        $editResult = $this->adminEdit->apply($order, $normalizedItems, $customer, $resolvedOwner, $consumedSources, $allowInactive);
        if (! ($editResult['ok'] ?? false)) {
            return [
                'ok' => false,
                'message' => $editResult['message'] ?? 'Không thể cập nhật danh sách sản phẩm.',
                'missing_after' => 0,
                'total_images' => 0,
            ];
        }

        $missingAfter = 0;
        $totalImagesAfter = 0;
        foreach ($order->items()->get() as $item) {
            $imgCount = is_array($item->images) ? count($item->images) : 0;
            $totalImagesAfter += $imgCount;
            if ($imgCount === 0) {
                $missingAfter++;
            }
        }

        if ($missingBefore === 0 && $missingAfter > 0) {
            DB::afterCommit(function () use ($order, $missingAfter) {
                $freshOrder = $order->fresh(['user']);
                if (! $freshOrder) {
                    return;
                }

                $this->notifications->orderImagesMissing($freshOrder, $missingAfter);
            });
        }

        if ($missingBefore > 0 && $missingAfter === 0) {
            DB::afterCommit(function () use ($order, $totalImagesAfter) {
                $freshOrder = $order->fresh(['user']);
                if (! $freshOrder) {
                    return;
                }

                $this->notifications->orderImagesComplete($freshOrder, $totalImagesAfter);
            });
        }

        return [
            'ok' => true,
            'message' => 'Cập nhật thành công',
            'missing_after' => $missingAfter,
            'total_images' => $totalImagesAfter,
        ];
    }

    /**
     * @param  array<int, string>  $paths
     */
    public function purgeConsumedDraftSources(array $paths): void
    {
        $this->adminEdit->purgeConsumedDraftSources($paths);
    }

    /**
     * Kiểm tra tỉ lệ khung hình giữa file ảnh và kích thước sản phẩm mới khi khách sửa đơn.
     * Chống việc đổi cỡ sản phẩm (ví dụ 25x35 -> 30x40) nhưng vẫn giữ nguyên file cũ lệch tỉ lệ.
     *
     * @param  array<int, array<string, mixed>>  $normalizedItems
     * @param  Collection<int, OrderItem>  $existing
     */
    private function validateAspectRatioForChangedItems(array $normalizedItems, Collection $existing): ?string
    {
        foreach ($normalizedItems as $row) {
            $id = $row['id'] ?? null;
            $current = $id !== null ? $existing->get($id) : null;

            $isCustom = (bool) ($row['is_custom_size'] ?? false);
            $productId = (int) ($row['product_id'] ?? 0);
            $product = $productId > 0 ? Product::find($productId) : null;

            $w = $isCustom ? (float) ($row['custom_width_cm'] ?? 0) : (float) ($product?->width_cm ?? 0);
            $h = $isCustom ? (float) ($row['custom_height_cm'] ?? 0) : (float) ($product?->height_cm ?? 0);

            if ($w <= 0 || $h <= 0) {
                continue;
            }

            // Chỉ kiểm tra khi có sự thay đổi về kích thước hoặc sản phẩm, hoặc dòng mới thêm
            $currentW = (float) ($current?->width_cm ?? 0);
            $currentH = (float) ($current?->height_cm ?? 0);
            $sizeChanged = $current === null || abs($currentW - $w) > 0.1 || abs($currentH - $h) > 0.1;

            if (! $sizeChanged) {
                continue;
            }

            $images = (array) ($row['images'] ?? []);
            if ($images === []) {
                continue;
            }

            $isAlbum = $product && (
                ProductCategory::isAlbumName($product->category?->name)
                || (int) $product->product_category_id === 1
                || (int) $product->product_category_id === 6
                || (int) $product->product_category_id === 20
                || (int) $product->product_category_id === 26
                || stripos((string) $product->name, 'album') !== false
            );

            // Bỏ qua dịch vụ sửa/thay tờ album
            if ($isAlbum && preg_match('/^(?:SUA|THAY)/i', (string) $product->code) === 1) {
                continue;
            }

            $sMin = min($w, $h);
            $sMax = max($w, $h);
            $isSquare = abs($sMin - $sMax) < 0.01;

            $sampleCount = 0;
            foreach ($images as $imgUrl) {
                if (! is_string($imgUrl) || trim($imgUrl) === '') {
                    continue;
                }
                if ($isAlbum && $this->orderCreation->isCoverImageUrl($imgUrl)) {
                    continue;
                }

                $relPath = $this->orderCreation->publicDiskPath($imgUrl);
                $disk = Storage::disk('public');
                $fullPath = $disk->path($relPath);

                if (! is_file($fullPath)) {
                    continue;
                }

                $sizeInfo = @getimagesize($fullPath);
                if (! is_array($sizeInfo) || ($sizeInfo[0] ?? 0) <= 0 || ($sizeInfo[1] ?? 0) <= 0) {
                    continue;
                }

                $imgW = (int) $sizeInfo[0];
                $imgH = (int) $sizeInfo[1];
                $imgRatio = (float) $imgW / (float) $imgH;
                $sampleCount++;

                if ($isAlbum) {
                    if ($isSquare) {
                        $diff = abs($imgRatio - 2.0) / 2.0;
                    } else {
                        $ratioDoc = (2.0 * $sMin) / $sMax;
                        $ratioNgang = (2.0 * $sMax) / $sMin;
                        $diffDoc = abs($imgRatio - $ratioDoc) / $ratioDoc;
                        $diffNgang = abs($imgRatio - $ratioNgang) / $ratioNgang;
                        $diff = min($diffDoc, $diffNgang);
                    }

                    if ($diff > 0.035) {
                        return "Sản phẩm Album: Cỡ đặt in ({$w}x{$h} cm) khác với cỡ thiết kế của file ảnh ({$imgW}x{$imgH} px). Quý khách vui lòng bấm 'Thay toàn bộ ảnh ruột' để tải lên file thiết kế đúng kích thước {$w}x{$h} cm.";
                    }
                } else {
                    // Không áp dụng cho Standee hoặc Bộ khung nhiều cỡ
                    if ((int) $product?->product_category_id === 8 || (int) $product?->product_category_id === 13) {
                        break;
                    }

                    $expectedRatio = $sMax / $sMin;
                    $actualRatio = max($imgW, $imgH) / min($imgW, $imgH);
                    $diff = abs($actualRatio - $expectedRatio) / $expectedRatio;

                    if ($diff > 0.06) {
                        $prodName = $product?->name ?: "{$w}x{$h}";

                        return "Sản phẩm {$prodName}: Cỡ đặt in ({$w}x{$h} cm, tỉ lệ ".round($expectedRatio, 2).") khác với cỡ thiết kế của file ảnh ({$imgW}x{$imgH} px, tỉ lệ ".round($actualRatio, 2)."). Quý khách vui lòng bấm 'Thay toàn bộ ảnh' để tải lên file thiết kế đúng kích thước.";
                    }
                }

                if ($sampleCount >= 5) {
                    break;
                }
            }
        }

        return null;
    }
}
