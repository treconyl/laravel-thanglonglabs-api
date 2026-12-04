<?php

namespace App\Services\Order;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\User;
use App\Support\ResolvesOriginalImage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * ADMIN sửa FULL chi tiết đơn: sửa / THÊM / XOÁ dòng sản phẩm (khách chốt 2026-09-05).
 *
 * Ba bất biến, đừng phá:
 *
 *  1. **Không có công thức tính tiền thứ hai.** Mọi con số đi qua
 *     `OrderCreationService::resolveOrderItemsForPricing()` — nơi duy nhất biết
 *     `packageQuantity`, số bản in, giá ảnh vượt, và luật Album/"Bộ khung T"
 *     (10/15/20 tờ = MỘT sản phẩm, phần vượt chỉ tính giá phát sinh).
 *
 *  2. **Không có đường ghi dòng thứ hai.** Việc chốt thuộc tính + dọn ảnh vào thư mục
 *     đơn + sinh mã ảnh đều gọi `OrderCreationService::persistOrderItem()` — CHÍNH hàm
 *     mà luồng tạo đơn dùng. Chép ra bản riêng là hàng ra xưởng khác nhau tuỳ đơn được
 *     tạo hay được sửa.
 *
 *  3. **`compute()` KHÔNG ghi gì.** Nó phục vụ bước Preview (trước/sau/chênh lệch) mà
 *     admin phải xác nhận rồi mới tới `apply()`.
 *
 * ⚠️ `print_note` CỐ Ý không nhận từ client: nó do engine tự sinh (đo trên 213 dòng
 * thật: 100% là chuỗi "Chiết khấu KH…"/"Phụ kiện…"). Truyền chuỗi cũ vào là engine nối
 * thêm lần nữa ⇒ nhân đôi ghi chú sau mỗi lần sửa. Ghi chú của người dùng nằm ở `notes`.
 *
 * ⚠️ Ảnh: sửa đơn LẦN HAI trong CÙNG NGÀY thì ảnh nguồn đã nằm sẵn đúng thư mục sắp bị
 * ghi (`{hôm nay}/{shop}/{mã đơn}/{mã đơn}-NN/`). Đừng gọi thẳng `persistOrderItem()` với
 * những URL đó — xem `stageOrderFolderSources()` và `withoutReferencedPaths()`.
 */
class AdminOrderEditService
{
    use ResolvesOriginalImage;

    /** Ba ô ảnh của một dòng (ảnh cỡ 1 / cỡ 2 / cỡ 3 của bộ khung nhiều cỡ). */
    private const IMAGE_FIELDS = ['images', 'extra_images', 'extra_images_3'];

    /** Field client được gửi cho mỗi dòng — khớp `AdminOrderUpdateItemsRequest`. */
    private const PAYLOAD_FIELDS = [
        'product_id', 'extra_product_id', 'extra_product_id_3', 'quantity',
        'images', 'extra_images', 'extra_images_3',
        'has_stand', 'has_hook', 'album_box', 'album_box_type', 'album_lining',
        'orientation', 'crop_ratio', 'bleed_mm', 'cnc_note', 'notes',
        'is_custom_size', 'custom_width_cm', 'custom_height_cm', 'pricing_size_label',
        'custom_material', 'custom_frame_code', 'custom_frame_color',
        'custom_has_edge', 'custom_edge_color',
        'face_price', 'frame_price',
    ];

    /** Cột đem ra so trước/sau cho admin nhìn. */
    private const DIFF_FIELDS = [
        'quantity', 'included_quantity', 'uploaded_quantity', 'extra_quantity',
        'base_price', 'extra_image_price', 'discount_type', 'discount_value',
        'discount_amount', 'line_total',
    ];

    public function __construct(protected OrderCreationService $orderCreation) {}

    /**
     * Tính lại toàn bộ đơn theo payload — KHÔNG ghi DB. Dùng cho bước Preview.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{ok: bool, message: string, rows: array<int, mixed>, totals: array<string, mixed>}
     */
    public function compute(Order $order, array $items, User $customer, bool $allowInactive = false): array
    {
        $existing = $order->items->keyBy('id');

        $error = $this->validateRows($items, $existing);
        if ($error !== null) {
            return ['ok' => false, 'message' => $error, 'rows' => [], 'totals' => []];
        }

        $rows = [];
        $goodsAfter = 0;

        foreach ($items as $row) {
            $id = isset($row['id']) ? (int) $row['id'] : null;
            $current = $id ? $existing->get($id) : null;

            $resolved = $this->priceRow($row, $customer, $order->priceAdjustmentPercent(), $allowInactive);
            $goodsAfter += (int) ($resolved['resolved_line_total'] ?? 0);

            $rows[] = [
                'id' => $id,
                'change' => $current === null ? 'added' : ($this->rowChanged($current, $row) ? 'updated' : 'unchanged'),
                'product_name' => $this->displayName($resolved),
                'before' => $current ? $this->snapshotOf($current) : null,
                'after' => $this->snapshotOfResolved($resolved, $row),
                'delta' => (int) ($resolved['resolved_line_total'] ?? 0) - (int) ($current->line_total ?? 0),
            ];
        }

        // Dòng còn trong DB mà payload không nhắc tới = admin đã XOÁ.
        $keptIds = collect($items)->pluck('id')->filter()->map(fn ($v) => (int) $v)->all();
        foreach ($existing as $item) {
            if (in_array((int) $item->id, $keptIds, true)) {
                continue;
            }

            $rows[] = [
                'id' => (int) $item->id,
                'change' => 'removed',
                'product_name' => (string) $item->product_name,
                'before' => $this->snapshotOf($item),
                'after' => null,
                'delta' => -(int) $item->line_total,
            ];
        }

        // Phụ phí đơn gấp là 10% TIỀN HÀNG nên phải tính lại cùng lúc, đúng như
        // `OrderItemsUpdateService`. Đơn không gấp thì giữ 0.
        $rushBefore = (int) $order->rush_surcharge;
        $rushAfter = $rushBefore > 0 ? (int) round($goodsAfter * Order::RUSH_SURCHARGE_RATE) : 0;

        $goodsBefore = (int) $order->items->sum('line_total');
        $totalBefore = (int) $order->total_amount;
        $totalAfter = $goodsAfter + $rushAfter;

        return [
            'ok' => true,
            'message' => 'OK',
            'rows' => $rows,
            'totals' => [
                'before' => ['goods' => $goodsBefore, 'rush_surcharge' => $rushBefore, 'total_amount' => $totalBefore],
                'after' => ['goods' => $goodsAfter, 'rush_surcharge' => $rushAfter, 'total_amount' => $totalAfter],
                'delta' => $totalAfter - $totalBefore,
            ],
        ];
    }

    /**
     * Ghi thật. Bên gọi phải mở transaction và đã kiểm quyền + trạng thái đơn.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  User  $owner  chủ đơn — dùng để dọn ảnh vào đúng thư mục shop
     * @param  array<int, string>  $consumedSources  Ảnh nháp đã copy xong; bên gọi dọn
     *                                               bằng `purgeConsumedDraftSources()`
     *                                               SAU khi commit (xem `OrderCreationService`)
     * @return array{ok: bool, message: string, rows?: array<int, mixed>, totals?: array<string, mixed>}
     */
    public function apply(Order $order, array $items, User $customer, User $owner, array &$consumedSources = [], bool $allowInactive = false): array
    {
        $diff = $this->compute($order, $items, $customer, $allowInactive);
        if (! $diff['ok']) {
            return $diff;
        }

        $existing = $order->items->keyBy('id');
        $keptIds = collect($items)->pluck('id')->filter()->map(fn ($v) => (int) $v)->all();

        // 1) Xoá dòng bị bỏ. Xoá mã ảnh TRƯỚC để không còn hàng mồ côi trỏ vào dòng đã mất.
        foreach ($existing as $item) {
            if (in_array((int) $item->id, $keptIds, true)) {
                continue;
            }

            OrderItemPhoto::query()->where('order_item_id', $item->id)->delete();
            $item->delete();
        }

        // 2) Ghi từng dòng còn lại theo ĐÚNG thứ tự payload — `$itemIndex` quyết mã dòng
        //    (`<mã đơn>-01`) và do đó quyết thư mục ảnh, nên thứ tự phải ổn định.
        $orderDirectory = $this->orderCreation->orderImageDirectory($owner, (string) $order->code);
        $plan = $this->planWrites($order, $items, $existing, $orderDirectory);

        // Ảnh nguồn đang nằm trong thư mục đơn hôm nay phải ra chỗ tạm TRƯỚC khi ghi dòng
        // nào — xem docblock hàm. Ném giữa chừng thì trả file về như cũ rồi mới ném tiếp:
        // bên gọi rollback DB, đĩa cũng phải về đúng trạng thái DB đang trỏ tới.
        $staging = $this->stageOrderFolderSources($plan, $orderDirectory);

        try {
            foreach ($plan as $step) {
                if (! $step['write']) {
                    continue;
                }

                $row = $this->withStagedImages($step['row'], $staging['map']);
                $resolved = $this->priceRow($row, $customer, $order->priceAdjustmentPercent(), $allowInactive);
                $this->orderCreation->persistOrderItem($order, $owner, $resolved, $step['index'], $step['current'], $consumedSources);
            }
        } catch (Throwable $e) {
            $this->restoreStagedSources($staging);

            throw $e;
        }

        // 3) Chốt lại tổng đơn từ chính các dòng vừa ghi.
        $order->load('items');
        $goods = (int) $order->items()->sum('line_total');
        if ((int) $order->rush_surcharge > 0) {
            $order->rush_surcharge = (int) round($goods * Order::RUSH_SURCHARGE_RATE);
        }
        $order->total_amount = $goods + (int) $order->rush_surcharge;
        $order->save();

        // 4) Thứ bên gọi dọn sau commit: nguồn đã chép (như xưa nay) + bản tạm + ảnh cũ
        //    của các dòng vừa ghi lại — TRỪ mọi file đơn còn trỏ vào sau khi sửa.
        $consumedSources = $this->withoutReferencedPaths($order, array_merge(
            $consumedSources,
            array_column($staging['pairs'], 'staged'),
            array_column($staging['pairs'], 'source'),
        ));

        return $diff;
    }

    /**
     * Dọn ảnh nháp đã copy vào thư mục đơn. Gọi SAU khi commit — xem
     * `OrderCreationService::purgeConsumedDraftSources()`.
     *
     * @param  array<int, string>  $paths
     */
    public function purgeConsumedDraftSources(array $paths): void
    {
        $this->orderCreation->purgeConsumedDraftSources($paths);
    }

    /**
     * Dòng nào phải ghi lại (tức dọn lại ảnh vào thư mục `<mã đơn>-NN` của vị trí mới).
     *
     * Như xưa nay: dòng mới, dòng đổi nội dung, dòng đổi vị trí. Dòng không đổi gì thì
     * KHÔNG đụng tới: `persistOrderItem()` sẽ dọn lại ảnh vào thư mục của NGÀY HÔM NAY,
     * tức đổi đường dẫn của hàng xưởng có thể đã kéo về. Không có gì thay đổi thì đừng
     * tạo ra thay đổi.
     *
     * Trừ MỘT ca: ảnh của dòng không đổi đang nằm trong đúng thư mục mà một dòng khác sắp
     * ghi vào (số thư mục `-NN` của nó lệch vị trí theo id). Để yên là `copy()` của dòng
     * kia đè lên ảnh cùng tên `{cỡ}_{khung}_{số}` mà dòng này vẫn trỏ vào ⇒ xưởng in ảnh
     * của dòng khác, không ai hay. Nên ghi lại luôn dòng đó; lặp tới khi không thêm được
     * dòng nào, vì dòng vừa bị kéo vào lại mang theo một thư mục đích mới.
     * (Đo 21/09/2026: qua API hiện chưa tạo ra được thế lệch này — dòng mới luôn bị
     * `validated()` xếp xuống cuối, còn đổi chỗ hai dòng thì bị chặn vì trùng mã ảnh
     * `<mã đơn>-NN-001`. Đừng để an toàn của ảnh dựa vào hai điều tình cờ đó.)
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  Collection<int, OrderItem>  $existing
     * @return array<int, array{row: array<string, mixed>, index: int, current: OrderItem|null, write: bool}>
     */
    private function planWrites(Order $order, array $items, Collection $existing, string $orderDirectory): array
    {
        $plan = [];
        $itemIndex = 0;
        foreach ($items as $row) {
            $itemIndex++;
            $id = isset($row['id']) ? (int) $row['id'] : null;
            $current = $id ? $existing->get($id) : null;

            $plan[] = [
                'row' => $row,
                'index' => $itemIndex,
                'current' => $current,
                'write' => $current === null
                    || $this->rowChanged($current, $row)
                    || $itemIndex !== $this->indexOf($order, $current),
            ];
        }

        do {
            $targets = [];
            foreach ($plan as $step) {
                if ($step['write']) {
                    $targets[$orderDirectory.'/'.$this->orderCreation->itemCode((string) $order->code, $step['index'])] = true;
                }
            }

            $added = false;
            foreach ($plan as $i => $step) {
                if ($step['write']) {
                    continue;
                }

                foreach ($this->referencedPaths($step['current']) as $path) {
                    if (isset($targets[dirname($path)])) {
                        $plan[$i]['write'] = true;
                        $added = true;
                        break;
                    }
                }
            }
        } while ($added);

        return $plan;
    }

    /**
     * Chép ra chỗ tạm mọi ảnh NGUỒN của các dòng sắp ghi mà đang nằm trong thư mục đơn
     * của HÔM NAY — chỗ duy nhất `moveOrderItemImages()` ghi vào.
     *
     * Vì sao (đơn 2602DT, 21/09/2026): sửa đơn lần hai TRONG CÙNG NGÀY thì nguồn chính là
     * các file đích:
     *  - cùng vị trí, cùng tên ⇒ chép lên chính nó (Flysystem coi là xong mà không làm gì)
     *    rồi bước dọn xoá "nguồn" = xoá luôn ảnh của đơn. Đơn còn URL, xưởng tải về 404,
     *    upscale báo 'No images were successfully downloaded.' — trước đó đã lặng lẽ xảy ra
     *    ở 2601RY, 2601X0, 2602CK;
     *  - thêm ảnh có tên xếp TRƯỚC / đổi chỗ dòng ⇒ file bị đè TRƯỚC khi được đọc, nhiều
     *    ô cùng ra một ảnh rồi còn bị dọn mất.
     * Chép hết loại nguồn này sang `{thư mục đơn}/.sua-don-{mã}-{k}/` TRƯỚC khi ghi dòng
     * nào ⇒ mọi lần chép đều đọc từ bản còn nguyên, thứ tự ghi không còn quan trọng.
     *
     * - Giữ NGUYÊN tên file: `sortImagesByOriginalName()` xếp theo tên nên số tờ ra y như
     *   cũ, và cặp `_preview.webp` ↔ ảnh gốc vẫn tìm thấy nhau cạnh nhau.
     * - Mỗi thư mục nguồn một thư mục tạm riêng: hai dòng cùng sản phẩm có ảnh TRÙNG tên.
     * - Ảnh nháp và ảnh ở thư mục ngày khác KHÔNG chép: đích luôn thuộc thư mục hôm nay.
     * - File nguồn đã mất thì bỏ qua để `moveOrderItemImages()` báo lỗi như xưa nay.
     *
     * @param  array<int, array{row: array<string, mixed>, index: int, current: OrderItem|null, write: bool}>  $plan
     * @return array{map: array<string, string>, pairs: array<int, array{source: string, staged: string}>, dirs: array<int, string>}
     */
    private function stageOrderFolderSources(array $plan, string $orderDirectory): array
    {
        $disk = Storage::disk('public');
        $prefix = $orderDirectory.'/';
        $token = Str::lower(Str::random(8));
        $dirs = [];
        $staged = [];
        $staging = ['map' => [], 'pairs' => [], 'dirs' => []];

        try {
            foreach ($plan as $step) {
                if (! $step['write']) {
                    continue;
                }

                foreach (self::IMAGE_FIELDS as $field) {
                    foreach ((array) ($step['row'][$field] ?? []) as $url) {
                        if (! is_string($url) || trim($url) === '') {
                            continue;
                        }

                        $source = $this->orderCreation->publicDiskPath($url);
                        if (! str_starts_with($source, $prefix) || isset($staging['map'][$source]) || ! $disk->exists($source)) {
                            continue;
                        }

                        $dir = dirname($source);
                        if (! isset($dirs[$dir])) {
                            $dirs[$dir] = $orderDirectory.'/.sua-don-'.$token.'-'.(count($dirs) + 1);
                            $staging['dirs'][] = $dirs[$dir];
                        }

                        // Ảnh gốc full-res đi theo preview: `moveOrderItemImages()` tìm nó
                        // CẠNH preview, nên nó phải có mặt cạnh bản tạm.
                        $files = [$source];
                        $original = $this->resolveOriginalPathFromPreview($source);
                        if ($original !== null) {
                            $files[] = $original;
                        }

                        foreach ($files as $file) {
                            if (isset($staged[$file])) {
                                continue;
                            }

                            $target = $dirs[$dir].'/'.basename($file);
                            if (! $disk->copy($file, $target)) {
                                throw new RuntimeException("Không chép được ảnh ra chỗ tạm trước khi sửa đơn: {$file} → {$target}");
                            }

                            $staged[$file] = $target;
                            $staging['pairs'][] = ['source' => $file, 'staged' => $target];
                        }

                        $staging['map'][$source] = $staged[$source];
                    }
                }
            }
        } catch (Throwable $e) {
            $this->discardStaging($staging);

            throw $e;
        }

        return $staging;
    }

    /**
     * Thay URL nguồn đã chép ra chỗ tạm bằng URL bản tạm. Làm SAU khi đã quyết dòng có
     * ghi hay không (`rowChanged()` phải so URL thật) và TRƯỚC `priceRow()` — engine dựng
     * `display_size_breakdown` từ chính các URL này rồi `moveOrderItemImages()` so lại
     * đúng chuỗi đó để biết ảnh thuộc cỡ nào.
     *
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $map
     * @return array<string, mixed>
     */
    private function withStagedImages(array $row, array $map): array
    {
        if ($map === []) {
            return $row;
        }

        foreach (self::IMAGE_FIELDS as $field) {
            if (! isset($row[$field]) || ! is_array($row[$field])) {
                continue;
            }

            $row[$field] = array_map(function ($url) use ($map) {
                if (! is_string($url)) {
                    return $url;
                }

                $path = $this->orderCreation->publicDiskPath($url);
                $query = parse_url($url, PHP_URL_QUERY);
                $suffix = is_string($query) && $query !== '' ? '?'.$query : '';

                return isset($map[$path]) ? '/storage/'.$map[$path].$suffix : $url;
            }, $row[$field]);
        }

        return $row;
    }

    /**
     * Ghi dòng hỏng giữa chừng ⇒ trả từng file đã chép ra chỗ tạm về đúng chỗ cũ (có thể
     * đã bị dòng khác ghi đè), rồi bỏ chỗ tạm. Cố hết sức, không ném: đang trên đường
     * báo lỗi gốc, đừng để lỗi dọn dẹp che mất nó.
     *
     * @param  array{map: array<string, string>, pairs: array<int, array{source: string, staged: string}>, dirs: array<int, string>}  $staging
     */
    private function restoreStagedSources(array $staging): void
    {
        $disk = Storage::disk('public');

        foreach ($staging['pairs'] as $pair) {
            try {
                if (! $disk->copy($pair['staged'], $pair['source'])) {
                    throw new RuntimeException('copy() trả false');
                }
            } catch (Throwable $e) {
                Log::error('[AdminOrderEdit] Sửa đơn hỏng, KHÔNG trả được ảnh về chỗ cũ', [
                    'source' => $pair['source'],
                    'staged' => $pair['staged'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->discardStaging($staging);
    }

    /**
     * Bỏ các thư mục tạm của lần sửa này. Cố hết sức, không ném.
     *
     * @param  array{map: array<string, string>, pairs: array<int, array{source: string, staged: string}>, dirs: array<int, string>}  $staging
     */
    private function discardStaging(array $staging): void
    {
        foreach ($staging['dirs'] as $dir) {
            try {
                Storage::disk('public')->deleteDirectory($dir);
            } catch (Throwable $e) {
                Log::warning('[AdminOrderEdit] Không xoá được thư mục tạm khi sửa đơn', [
                    'directory' => $dir,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Bỏ khỏi danh sách dọn mọi file mà đơn — SAU khi sửa — vẫn còn trỏ vào.
     *
     * Chốt cuối, không phụ thuộc các luật ở trên: ảnh cũ của dòng vừa ghi lại vẫn được
     * dọn như xưa nay (không để rác), nhưng file mà `images`/`original_images` của BẤT KỲ
     * dòng nào còn nhắc tới — kể cả ảnh gốc nằm cạnh một `_preview.webp` đang dùng — thì
     * không bao giờ bị xoá. Xoá nhầm ở đây là đơn còn URL mà ảnh đã mất, và không ai thấy
     * cho tới khi xưởng tải về 404.
     *
     * @param  array<int, mixed>  $paths
     * @return array<int, string>
     */
    private function withoutReferencedPaths(Order $order, array $paths): array
    {
        $stem = static function (string $path): string {
            $dir = dirname($path);

            return ($dir === '.' ? '' : $dir.'/').pathinfo($path, PATHINFO_FILENAME);
        };

        $keep = [];
        $keepStems = [];
        foreach ($order->items as $item) {
            foreach ($this->referencedPaths($item) as $path) {
                $keep[$path] = true;
                if (str_ends_with($path, '_preview.webp')) {
                    $keepStems[substr($stem($path), 0, -strlen('_preview'))] = true;
                }
            }
        }

        $out = [];
        foreach ($paths as $path) {
            if (! is_string($path) || $path === '' || isset($keep[$path]) || isset($keepStems[$stem($path)])) {
                continue;
            }

            $out[$path] = $path;
        }

        return array_values($out);
    }

    /**
     * Đường dẫn trên disk `public` của mọi ảnh dòng đang trỏ vào (preview + ảnh gốc).
     *
     * @return array<int, string>
     */
    private function referencedPaths(?OrderItem $item): array
    {
        if ($item === null) {
            return [];
        }

        $paths = [];
        foreach (array_merge((array) ($item->images ?? []), (array) ($item->original_images ?? [])) as $url) {
            if (is_string($url) && trim($url) !== '') {
                $paths[] = $this->orderCreation->publicDiskPath($url);
            }
        }

        return $paths;
    }

    /**
     * Dựng payload cho engine rồi tính giá MỘT dòng.
     *
     * @param  array<string, mixed>  $row
     * @param  float  $priceAdjustment  % điều chỉnh giá CHÉP TRÊN ĐƠN (`Order::priceAdjustmentPercent()`)
     *                                  — sửa đơn cũ không được đọc lại chính sách hiện tại của
     *                                  khách (quy tắc 4, 13/09/2026)
     * @return array<string, mixed>
     */
    private function priceRow(array $row, User $customer, float $priceAdjustment, bool $allowInactive = false): array
    {
        $payload = [];
        foreach (self::PAYLOAD_FIELDS as $field) {
            $payload[$field] = $row[$field] ?? null;
        }
        $payload['quantity'] = max(1, (int) ($row['quantity'] ?? 1));
        $payload['images'] = array_values(array_filter((array) ($row['images'] ?? [])));
        $payload['extra_images'] = array_values(array_filter((array) ($row['extra_images'] ?? [])));
        $payload['extra_images_3'] = array_values(array_filter((array) ($row['extra_images_3'] ?? [])));
        // Xem docblock lớp: để engine tự sinh lại, KHÔNG nối vào chuỗi cũ.
        $payload['print_note'] = null;

        return $this->orderCreation->resolveOrderItemsForPricing([$payload], $customer, $priceAdjustment, $allowInactive)[0];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  Collection<int, OrderItem>  $existing
     */
    private function validateRows(array $items, $existing): ?string
    {
        if ($items === []) {
            return 'Đơn hàng phải còn ít nhất 1 sản phẩm.';
        }

        $seen = [];
        foreach ($items as $row) {
            if (! isset($row['id'])) {
                continue;
            }

            $id = (int) $row['id'];
            if (! $existing->has($id)) {
                return 'Sản phẩm không thuộc đơn hàng này.';
            }
            if (in_array($id, $seen, true)) {
                return 'Một sản phẩm bị gửi lên hai lần.';
            }
            $seen[] = $id;
        }

        return null;
    }

    /** Dòng có thực sự đổi gì không — quyết định có ghi lại (và dọn lại ảnh) hay không. */
    private function rowChanged(OrderItem $current, array $row): bool
    {
        if ((int) ($row['product_id'] ?? 0) !== (int) $current->product_id) {
            return true;
        }
        if (max(1, (int) ($row['quantity'] ?? 1)) !== (int) $current->quantity) {
            return true;
        }

        $newImages = array_values(array_filter(array_merge(
            (array) ($row['images'] ?? []),
            (array) ($row['extra_images'] ?? []),
            (array) ($row['extra_images_3'] ?? []),
        )));
        if ($newImages !== array_values((array) ($current->images ?? []))) {
            return true;
        }

        foreach (['orientation', 'crop_ratio', 'bleed_mm', 'cnc_note', 'notes', 'album_box_type'] as $f) {
            if ((string) ($row[$f] ?? '') !== (string) ($current->{$f} ?? '')) {
                return true;
            }
        }

        foreach (['has_stand', 'has_hook', 'album_box', 'album_lining'] as $f) {
            if ((bool) ($row[$f] ?? false) !== (bool) $current->{$f}) {
                return true;
            }
        }

        if ((bool) ($row['is_custom_size'] ?? false) !== (bool) $current->is_custom_size) {
            return true;
        }
        if (! empty($row['is_custom_size']) || ! empty($current->is_custom_size)) {
            if ((float) ($row['custom_width_cm'] ?? $current->width_cm ?? 0) !== (float) ($current->width_cm ?? 0)) {
                return true;
            }
            if ((float) ($row['custom_height_cm'] ?? $current->height_cm ?? 0) !== (float) ($current->height_cm ?? 0)) {
                return true;
            }
            if (isset($row['custom_material']) && trim((string) $row['custom_material']) !== trim((string) ($current->face_type_name ?? ''))) {
                return true;
            }
            if (array_key_exists('custom_frame_code', $row) && trim((string) ($row['custom_frame_code'] ?? '')) !== trim((string) ($current->frame_group_name ?? ''))) {
                return true;
            }
            if (array_key_exists('custom_frame_color', $row) && trim((string) ($row['custom_frame_color'] ?? '')) !== trim((string) ($current->color_name ?? $current->frame_type_name ?? ''))) {
                return true;
            }
        }

        $bd = is_array($current->display_size_breakdown) ? $current->display_size_breakdown : [];
        if (array_key_exists('extra_product_id', $row) && (int) ($row['extra_product_id'] ?? 0) !== (int) ($bd[1]['product_id'] ?? 0)) {
            return true;
        }
        if (array_key_exists('extra_product_id_3', $row) && (int) ($row['extra_product_id_3'] ?? 0) !== (int) ($bd[2]['product_id'] ?? 0)) {
            return true;
        }

        return false;
    }

    /** Vị trí 1-based hiện tại của dòng trong đơn (theo id tăng dần, giống lúc tạo). */
    private function indexOf(Order $order, OrderItem $item): int
    {
        return $order->items->sortBy('id')->values()->search(fn ($i) => (int) $i->id === (int) $item->id) + 1;
    }

    /** @return array<string, mixed> */
    private function snapshotOf(OrderItem $item): array
    {
        $out = [];
        foreach (self::DIFF_FIELDS as $f) {
            $out[$f] = $item->{$f};
        }
        $out['product_name'] = $item->product_name;
        $out['product_code'] = $item->product_code;

        return $out;
    }

    /**
     * @param  array<string, mixed>  $resolved
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function snapshotOfResolved(array $resolved, array $row): array
    {
        $product = $resolved['resolved_product'] ?? null;

        return [
            'quantity' => max(1, (int) ($row['quantity'] ?? 1)),
            'included_quantity' => (int) ($resolved['included_quantity'] ?? 0),
            'uploaded_quantity' => (int) ($resolved['uploaded_quantity'] ?? 0),
            'extra_quantity' => (int) ($resolved['extra_quantity'] ?? 0),
            'base_price' => (int) ($resolved['resolved_base_price'] ?? 0),
            'extra_image_price' => (int) ($resolved['resolved_extra_image_price'] ?? 0),
            'discount_type' => $resolved['resolved_discount_type'] ?? null,
            'discount_value' => (int) ($resolved['resolved_discount_value'] ?? 0),
            'discount_amount' => (int) ($resolved['resolved_discount_amount'] ?? 0),
            'line_total' => (int) ($resolved['resolved_line_total'] ?? 0),
            'product_name' => $this->displayName($resolved),
            'product_code' => $product?->code,
        ];
    }

    /** @param array<string, mixed> $resolved */
    private function displayName(array $resolved): string
    {
        $product = $resolved['resolved_product'] ?? null;
        if (! $product) {
            return '';
        }

        $sizeText = $product->buildSizeSummary();

        return trim($product->name.($sizeText ? ' - '.$sizeText : ''), ' -');
    }
}
