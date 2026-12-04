<?php

namespace App\Services\Material;

use App\Models\FrameScrap;
use App\Models\Material;
use App\Models\MaterialConsumption;
use App\Models\MaterialTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PrecutFrame;
use App\Models\ProductMaterialRule;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MaterialConsumptionService
{
    public function __construct(
        protected FrameCuttingService $cuttingService
    ) {}

    /**
     * Ghi nhận xuất kho thực tế khi đơn hàng chuyển sang trạng thái "ĐANG IN" (Yêu cầu 3A)
     * - Chỉ trừ khi đơn chuyển sang "ĐANG IN"
     * - Lấy chính xác sản phẩm, kích thước, mã khung và số lượng từ đơn hàng
     * - Không trừ kho khi đơn chưa ở trạng thái ĐANG IN
     * - Chống trừ lần 2 do reload, cập nhật hoặc thao tác lặp
     * - Ưu tiên trừ khung cắt sẵn cất kho trước (Yêu cầu 6, 7)
     */
    public function processActualConsumption(Order $order, ?User $user = null): bool
    {
        return DB::transaction(function () use ($order, $user) {
            // ── CHỐNG TRỪ KHO HAI LẦN (Yêu cầu 3A) ──
            // Order row lock: two concurrent "printing" saves fire two events; without it both pass the check and deduct twice.
            $this->lockOrderRow($order);
            $alreadyConsumed = MaterialConsumption::where('order_id', $order->id)
                ->where('type', MaterialConsumption::TYPE_ACTUAL)
                ->where('status', MaterialConsumption::STATUS_CONFIRMED)
                ->exists();

            if ($alreadyConsumed) {
                Log::info("MaterialConsumptionService: Đơn #{$order->code} (ID: {$order->id}) đã trừ kho trước đó, bỏ qua chống trừ trùng.");

                return false;
            }

            $demands = $this->calculateEstimatedDemand($order);

            if (empty($demands)) {
                return false;
            }

            foreach ($demands as $item) {
                // Reset per material: a leftover from the previous iteration linked the wrong transaction.
                $transaction = null;
                /** @var Material $material */
                $material = Material::lockForUpdate()->find($item['material_id']);
                if (! $material) {
                    continue;
                }

                if (! $material->auto_consume_from_orders) {
                    continue;
                }

                // 1. Nếu có sử dụng khung thành phẩm cắt sẵn trong kho (Yêu cầu 6, 7)
                if (! empty($item['details']['precut_reused'])) {
                    foreach ($item['details']['precut_reused'] as $reused) {
                        $pf = PrecutFrame::lockForUpdate()->find($reused['precut_frame_id']);
                        if ($pf && $pf->current_stock > 0) {
                            $beforePfStock = $pf->current_stock;
                            $pf->decrement('current_stock', 1);

                            MaterialTransaction::create([
                                'material_id' => $material->id,
                                'precut_frame_id' => $pf->id,
                                'type' => MaterialTransaction::TYPE_PRECUT_USE,
                                'quantity' => -1,
                                'before_stock' => $beforePfStock,
                                'after_stock' => $pf->current_stock,
                                'unit' => 'Cái',
                                'transaction_date' => now(),
                                'source_type' => 'order',
                                'source_id' => (string) $order->id,
                                'reference_code' => $order->code,
                                'created_by' => $user?->id,
                                'creator_name' => $user?->name ?? 'Hệ thống',
                                'notes' => "Ưu tiên xuất khung cắt sẵn {$reused['size_key']} cho đơn #{$order->code}",
                            ]);
                        }
                    }
                }

                // 2. Trừ thanh nguyên liệu (nếu có thanh mới cần cắt)
                $consumedQty = (float) $item['quantity'];
                if ($consumedQty > 0) {
                    $beforeStock = (float) $material->current_stock;
                    $afterStock = $beforeStock - $consumedQty;

                    $transaction = MaterialTransaction::create([
                        'material_id' => $material->id,
                        'type' => MaterialTransaction::TYPE_CONSUMPTION,
                        'quantity' => -$consumedQty,
                        'before_stock' => $beforeStock,
                        'after_stock' => $afterStock,
                        'unit' => $material->unit,
                        'transaction_date' => now(),
                        'source_type' => 'order',
                        'source_id' => (string) $order->id,
                        'reference_code' => $order->code,
                        'created_by' => $user?->id,
                        'creator_name' => $user?->name ?? 'Hệ thống',
                        'notes' => 'Tiêu thụ sản xuất đơn hàng #'.$order->code,
                    ]);

                    $material->update(['current_stock' => $afterStock]);
                }

                // 3. Lưu bản ghi tiêu thụ thực tế
                MaterialConsumption::updateOrCreate(
                    [
                        'order_id' => $order->id,
                        'material_id' => $material->id,
                        'type' => MaterialConsumption::TYPE_ACTUAL,
                    ],
                    [
                        'quantity' => $consumedQty,
                        'unit' => $material->unit,
                        'details' => $item['details'] ?? null,
                        'status' => MaterialConsumption::STATUS_CONFIRMED,
                        'confirmed_at' => now(),
                        'confirmed_by' => $user?->id,
                        'transaction_id' => $transaction?->id,
                    ]
                );

                // 4. Quản lý mẩu thừa khung tái sử dụng
                if (! empty($item['details']['scraps_reused'])) {
                    foreach ($item['details']['scraps_reused'] as $reused) {
                        $scrap = FrameScrap::find($reused['scrap_id']);
                        if ($scrap) {
                            $scrap->update([
                                'status' => FrameScrap::STATUS_USED,
                                'notes' => ($scrap->notes ? $scrap->notes.' | ' : '').'Tái sử dụng cho đơn #'.$order->code,
                            ]);
                        }
                    }
                }
            }

            Log::info("MaterialConsumptionService: Đã ghi nhận tiêu thụ kho thành công cho đơn #{$order->code}");

            return true;
        });
    }

    /**
     * Hoàn kho và xuất lại khi đơn hàng đang in có thay đổi (Yêu cầu 11)
     * Thay đổi gồm: đổi kích thước, đổi mã khung, giảm số lượng
     * -> Hoàn lại giao dịch cũ và tạo giao dịch mới theo thông tin mới
     */
    public function recalculateConsumptionOnOrderUpdated(Order $order, ?User $user = null): bool
    {
        return DB::transaction(function () use ($order, $user) {
            $this->lockOrderRow($order);
            $order->refresh();
            $order->unsetRelation('items');
            // 1. Hoàn lại toàn bộ tiêu thụ cũ của đơn này
            $oldConsumptions = MaterialConsumption::where('order_id', $order->id)
                ->where('type', MaterialConsumption::TYPE_ACTUAL)
                ->where('status', MaterialConsumption::STATUS_CONFIRMED)
                ->get();

            if ($oldConsumptions->isEmpty()) {
                // Nếu trước đó chưa từng trừ kho thì chỉ tiến hành xuất mới nếu đơn đang in
                if ($order->status === Order::STATUS_PRINTING) {
                    return $this->processActualConsumption($order, $user);
                }

                return false;
            }

            foreach ($oldConsumptions as $c) {
                /** @var Material $material */
                $material = Material::lockForUpdate()->find($c->material_id);
                if (! $material) {
                    continue;
                }

                $qty = (float) $c->quantity;
                if ($qty > 0) {
                    $beforeStock = (float) $material->current_stock;
                    $afterStock = $beforeStock + $qty;

                    MaterialTransaction::create([
                        'material_id' => $material->id,
                        'type' => MaterialTransaction::TYPE_RETURN,
                        'quantity' => $qty,
                        'before_stock' => $beforeStock,
                        'after_stock' => $afterStock,
                        'unit' => $material->unit,
                        'transaction_date' => now(),
                        'source_type' => 'order_update_reversal',
                        'source_id' => (string) $order->id,
                        'reference_code' => $order->code,
                        'created_by' => $user?->id,
                        'creator_name' => $user?->name ?? 'Admin',
                        'notes' => "Hoàn kho giao dịch cũ do sửa đơn #{$order->code}",
                    ]);

                    $material->update(['current_stock' => $afterStock]);
                }

                // Nếu đơn cũ có dùng khung cất sẵn, hoàn lại vào precut_frames
                if (! empty($c->details['precut_reused'])) {
                    foreach ($c->details['precut_reused'] as $reused) {
                        $pf = PrecutFrame::lockForUpdate()->find($reused['precut_frame_id']);
                        if ($pf) {
                            $beforePf = $pf->current_stock;
                            $pf->increment('current_stock', 1);

                            MaterialTransaction::create([
                                'material_id' => $material->id,
                                'precut_frame_id' => $pf->id,
                                'type' => MaterialTransaction::TYPE_RETURN,
                                'quantity' => 1,
                                'before_stock' => $beforePf,
                                'after_stock' => $pf->current_stock,
                                'unit' => 'Cái',
                                'transaction_date' => now(),
                                'source_type' => 'order_update_reversal',
                                'source_id' => (string) $order->id,
                                'reference_code' => $order->code,
                                'created_by' => $user?->id,
                                'creator_name' => $user?->name ?? 'Admin',
                                'notes' => "Hoàn lại khung cất sẵn {$reused['size_key']} do sửa đơn #{$order->code}",
                            ]);
                        }
                    }
                }

                $c->update(['status' => MaterialConsumption::STATUS_CANCELLED]);
            }

            // 2. Xuất kho lại theo thông tin đơn hàng mới
            return $this->processActualConsumption($order, $user);
        });
    }

    /**
     * Hoàn trả vật tư vào kho khi đơn hàng bị huỷ (Yêu cầu 11)
     */
    public function processOrderCancellation(Order $order, ?User $user = null): bool
    {
        return DB::transaction(function () use ($order, $user) {
            // Read the confirmed rows under the order lock, or two concurrent cancels both refund the stock.
            $this->lockOrderRow($order);
            $actualConsumptions = MaterialConsumption::where('order_id', $order->id)
                ->where('type', MaterialConsumption::TYPE_ACTUAL)
                ->where('status', MaterialConsumption::STATUS_CONFIRMED)
                ->get();

            if ($actualConsumptions->isEmpty()) {
                return false;
            }

            foreach ($actualConsumptions as $consumption) {
                /** @var Material $material */
                $material = Material::lockForUpdate()->find($consumption->material_id);
                if (! $material) {
                    continue;
                }

                $qty = (float) $consumption->quantity;
                if ($qty > 0) {
                    $beforeStock = (float) $material->current_stock;
                    $afterStock = $beforeStock + $qty;

                    MaterialTransaction::create([
                        'material_id' => $material->id,
                        'type' => MaterialTransaction::TYPE_RETURN,
                        'quantity' => $qty,
                        'before_stock' => $beforeStock,
                        'after_stock' => $afterStock,
                        'unit' => $material->unit,
                        'transaction_date' => now(),
                        'source_type' => 'order_cancellation',
                        'source_id' => (string) $order->id,
                        'reference_code' => $order->code,
                        'created_by' => $user?->id,
                        'creator_name' => $user?->name ?? 'Hệ thống',
                        'notes' => 'Hoàn trả kho do huỷ đơn hàng #'.$order->code,
                    ]);

                    $material->update(['current_stock' => $afterStock]);
                }

                // Hoàn lại khung cắt sẵn nếu có dùng
                if (! empty($consumption->details['precut_reused'])) {
                    foreach ($consumption->details['precut_reused'] as $reused) {
                        $pf = PrecutFrame::lockForUpdate()->find($reused['precut_frame_id']);
                        if ($pf) {
                            $beforePf = $pf->current_stock;
                            $pf->increment('current_stock', 1);

                            MaterialTransaction::create([
                                'material_id' => $material->id,
                                'precut_frame_id' => $pf->id,
                                'type' => MaterialTransaction::TYPE_RETURN,
                                'quantity' => 1,
                                'before_stock' => $beforePf,
                                'after_stock' => $pf->current_stock,
                                'unit' => 'Cái',
                                'transaction_date' => now(),
                                'source_type' => 'order_cancellation',
                                'source_id' => (string) $order->id,
                                'reference_code' => $order->code,
                                'created_by' => $user?->id,
                                'creator_name' => $user?->name ?? 'Hệ thống',
                                'notes' => "Hoàn lại khung cất sẵn {$reused['size_key']} do huỷ đơn #{$order->code}",
                            ]);
                        }
                    }
                }

                $consumption->update(['status' => MaterialConsumption::STATUS_CANCELLED]);
            }

            FrameScrap::where('source_order_id', $order->id)->update(['status' => FrameScrap::STATUS_DISCARDED]);

            return true;
        });
    }

    private function lockOrderRow(Order $order): void
    {
        Order::query()->whereKey($order->id)->lockForUpdate()->value('id');
    }

    /**
     * Tính toán Nhu Cầu Dự Kiến cho đơn hàng (hỗ trợ cả đơn thường và combo BKTC)
     */
    public function calculateEstimatedDemand(Order $order): array
    {
        $order->loadMissing(['items.product.materialRules.material', 'items.product.frameType', 'user.convention', 'user.parentAccount.convention']);

        $demandList = [];
        $frameRequestsByProfile = [];

        $orderDate = $order->created_at ? Carbon::parse($order->created_at, 'Asia/Ho_Chi_Minh') : Carbon::now('Asia/Ho_Chi_Minh');
        $isFromNov28 = $orderDate->gte('2026-11-28 00:00:00');
        $isLabOrder = $this->isOrderLabMachine($order);

        foreach ($order->items as $item) {
            $profile = $this->isStandeeAnyItem($item) ? null : $this->cuttingService->resolveFrameProfile($item);
            if ($profile) {
                $pid = $profile->id;
                if (! isset($frameRequestsByProfile[$pid])) {
                    $frameRequestsByProfile[$pid] = [
                        'profile' => $profile,
                        'frames' => [],
                    ];
                }

                // Nếu là combo BKTC có nhiều kích thước con
                if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                    foreach ($item->display_size_breakdown as $sub) {
                        $w = (float) ($sub['width_cm'] ?? 30);
                        $h = (float) ($sub['height_cm'] ?? 45);
                        $qty = self::calculateSubItemActualPhotoCount($sub, $item);
                        if ($w > 0 && $h > 0 && $qty > 0) {
                            $frameRequestsByProfile[$pid]['frames'][] = [
                                'width' => $w,
                                'height' => $h,
                                'quantity' => $qty,
                                'item_id' => $item->id,
                            ];
                        }
                    }
                } else {
                    $w = (float) ($item->width_cm ?? 30);
                    $h = (float) ($item->height_cm ?? 45);
                    $qty = $this->getItemPhotoCount($item);
                    if ($w > 0 && $h > 0 && $qty > 0) {
                        $frameRequestsByProfile[$pid]['frames'][] = [
                            'width' => $w,
                            'height' => $h,
                            'quantity' => $qty,
                            'item_id' => $item->id,
                        ];
                    }
                }
            }

            // B. Hộp đựng ảnh (Yêu cầu 3: Quy tắc tính hộp tương ứng theo loại khung và số ảnh)
            $boxCat = $this->resolveBoxCategory($item);
            if ($boxCat) {
                $photoCount = $this->getItemPhotoCount($item);
                $w = (int) ($item->width_cm ?? 0);
                $h = (int) ($item->height_cm ?? 0);
                $boxMat = $this->resolveBoxMaterial($boxCat, $w, $h);
                if ($boxMat) {
                    if (! isset($demandList[$boxMat->id])) {
                        $demandList[$boxMat->id] = [
                            'material_id' => $boxMat->id,
                            'material_code' => $boxMat->code,
                            'material_name' => $boxMat->name,
                            'category' => $boxMat->category,
                            'quantity' => 0,
                            'unit' => $boxMat->unit ?: 'Cái',
                            'details' => ['box_category' => $boxCat, 'lines' => []],
                        ];
                    }
                    $demandList[$boxMat->id]['quantity'] += $photoCount;
                    $demandList[$boxMat->id]['details']['lines'][] = [
                        'item_id' => $item->id,
                        'product' => $item->product_name,
                        'photos' => $photoCount,
                    ];
                }
            }

            // C. Pet 8k (Yêu cầu: 1 ảnh tương đương 1 tấm cùng cỡ)
            $is8k = str_contains(strtoupper((string) $item->product_name), '8K') ||
                    str_contains(strtoupper((string) $item->face_type_name), '8K');
            if ($is8k) {
                if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                    foreach ($item->display_size_breakdown as $sub) {
                        $w = (int) ($sub['width_cm'] ?? 0);
                        $h = (int) ($sub['height_cm'] ?? 0);
                        $qty = self::calculateSubItemActualPhotoCount($sub, $item);
                        $petMat = $this->resolvePet8kMaterial($w, $h);
                        if ($petMat) {
                            if (! isset($demandList[$petMat->id])) {
                                $demandList[$petMat->id] = [
                                    'material_id' => $petMat->id,
                                    'material_code' => $petMat->code,
                                    'material_name' => $petMat->name,
                                    'category' => $petMat->category,
                                    'quantity' => 0,
                                    'unit' => $petMat->unit ?: 'Tấm',
                                    'details' => ['pet_type' => 'pet_8k', 'lines' => []],
                                ];
                            }
                            $demandList[$petMat->id]['quantity'] += $qty;
                            $demandList[$petMat->id]['details']['lines'][] = [
                                'item_id' => $item->id,
                                'size' => "{$w}x{$h}",
                                'sheets' => $qty,
                            ];
                        }
                    }
                } else {
                    $w = (int) ($item->width_cm ?? 0);
                    $h = (int) ($item->height_cm ?? 0);
                    $sheets = $this->getItemPhotoCount($item);
                    $petMat = $this->resolvePet8kMaterial($w, $h);
                    if ($petMat) {
                        if (! isset($demandList[$petMat->id])) {
                            $demandList[$petMat->id] = [
                                'material_id' => $petMat->id,
                                'material_code' => $petMat->code,
                                'material_name' => $petMat->name,
                                'category' => $petMat->category,
                                'quantity' => 0,
                                'unit' => $petMat->unit ?: 'Tấm',
                                'details' => ['pet_type' => 'pet_8k', 'lines' => []],
                            ];
                        }
                        $demandList[$petMat->id]['quantity'] += $sheets;
                        $demandList[$petMat->id]['details']['lines'][] = [
                            'item_id' => $item->id,
                            'size' => "{$w}x{$h}",
                            'sheets' => $sheets,
                        ];
                    }
                }
            }

            // D. Pet 4k, 4K PP, 4K MỜ, MỜ, 3D SẦN, SẦN PP (Tiêu hao theo mét vuông m2)
            // Quy tắc từ 00:00 ngày 28/11/2026:
            // - 3D SẦN: Chỉ tính cho sản phẩm Standee PP (STD60160PP, STD80180PP, RUOTSTD60160PP, RUOTSTD80180PP)
            // - SẦN PP: Các sản phẩm ảnh sần khác (ngoài Standee PP)
            // - 4K MỜ: Các sản phẩm 4K Mờ / Mờ (bao gồm cả Standee 4KM)
            // - 4K PP: Các sản phẩm 4K nhỏ (< 40x60cm) in máy LAB
            // - 4K: Các sản phẩm 4K to (>= 40x60cm) và 4K nhỏ thường
            $prodUpper = mb_strtoupper((string) $item->product_name, 'UTF-8');
            $codeUpper = mb_strtoupper((string) ($item->product_code ?? ''), 'UTF-8');
            $faceUpper = mb_strtoupper((string) $item->face_type_name, 'UTF-8');
            $noteUpper = mb_strtoupper((string) ($item->notes ?? ''), 'UTF-8');
            $printNoteUpper = mb_strtoupper((string) ($item->print_note ?? ''), 'UTF-8');
            $allText = "{$prodUpper} {$codeUpper} {$faceUpper} {$noteUpper} {$printNoteUpper}";

            if (! $is8k) {
                $isStandeeAny = $this->isStandeeAnyItem($item);

                $isSan = (
                    str_contains($allText, 'SẦN') ||
                    str_contains($allText, '3D SẦN') ||
                    str_contains($allText, '3D SAN') ||
                    preg_match('/\bSAN\b/u', $allText) ||
                    str_contains($allText, 'SAN ') ||
                    preg_match('/SAN[A-Z0-9]/', $allText)
                );

                $isMo = (
                    str_contains($faceUpper, 'MỜ') ||
                    str_contains($faceUpper, 'MO') ||
                    str_contains($prodUpper, '4KM') ||
                    str_contains($codeUpper, '4KM') ||
                    str_contains($prodUpper, 'MỜ') ||
                    str_contains($prodUpper, 'MO') ||
                    str_contains($noteUpper, '4K MỜ') ||
                    str_contains($noteUpper, '4KM') ||
                    str_contains($noteUpper, 'MỜ') ||
                    str_contains($printNoteUpper, '4K MỜ') ||
                    str_contains($printNoteUpper, '4KM') ||
                    str_contains($printNoteUpper, 'MỜ')
                );

                $isStandeePp = $isStandeeAny && ! $isMo && (
                    str_contains($prodUpper, 'PP') ||
                    str_contains($codeUpper, 'PP') ||
                    str_contains($faceUpper, 'PP')
                );

                $is4k = (
                    str_contains($prodUpper, '4K') ||
                    str_contains($codeUpper, '4K') ||
                    str_contains($faceUpper, '4K') ||
                    preg_match('/\b4k\b/i', (string) $item->product_name) ||
                    preg_match('/\b4k\b/i', (string) $item->face_type_name)
                );

                $itemDate = $item->created_at ? Carbon::parse($item->created_at, 'Asia/Ho_Chi_Minh') : $orderDate;
                $useNewPet4kRule = $isFromNov28 || $itemDate->gte('2026-11-28 00:00:00');
                $isItemLab = $isLabOrder || $this->isItemExplicitLab($item);

                $addPet4kArea = function (string $targetCode, int $wCm, int $hCm, int $photoQty) use (&$demandList, $item) {
                    $area = $this->calculatePet4kAreaM2($wCm, $hCm, $photoQty);
                    if ($area <= 0) {
                        return;
                    }
                    $pet4kMat = $this->resolvePet4kMaterial($targetCode);
                    if (! $pet4kMat) {
                        return;
                    }
                    if (! isset($demandList[$pet4kMat->id])) {
                        $demandList[$pet4kMat->id] = [
                            'material_id' => $pet4kMat->id,
                            'material_code' => $pet4kMat->code,
                            'material_name' => $pet4kMat->name,
                            'category' => $pet4kMat->category,
                            'quantity' => 0.0,
                            'unit' => $pet4kMat->unit ?: 'Mét vuông',
                            'details' => ['pet_type' => 'pet_4k', 'lines' => []],
                        ];
                    }
                    $demandList[$pet4kMat->id]['quantity'] = round($demandList[$pet4kMat->id]['quantity'] + $area, 2);
                    $demandList[$pet4kMat->id]['details']['lines'][] = [
                        'item_id' => $item->id,
                        'size' => "{$wCm}x{$hCm}",
                        'quantity' => $photoQty,
                        'm2' => $area,
                    ];
                };

                $resolveCodeForSize = function (int $wCm, int $hCm) use ($useNewPet4kRule, $isStandeePp, $isSan, $isMo, $is4k, $isItemLab, $codeUpper): ?string {
                    if ($useNewPet4kRule) {
                        if ($isStandeePp) {
                            return '3D SẦN';
                        }
                        if ($isSan) {
                            return 'SẦN PP';
                        }
                        if ($isMo) {
                            return '4K MỜ';
                        }
                        if ($is4k) {
                            $isLab4kSize = self::isLab4kEligibleSize($wCm, $hCm, $codeUpper);

                            return ($isLab4kSize && $isItemLab) ? '4K PP' : '4K';
                        }

                        return null;
                    }

                    if ($isSan) {
                        return '3D SẦN';
                    }
                    if ($isMo) {
                        return '4K MỜ';
                    }
                    if ($is4k) {
                        return '4K';
                    }

                    return null;
                };

                if ($isStandeePp || $isSan || $isMo || $is4k) {
                    if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                        foreach ($item->display_size_breakdown as $sub) {
                            $subW = (int) ($sub['width_cm'] ?? 0);
                            $subH = (int) ($sub['height_cm'] ?? 0);
                            $subQty = self::calculateSubItemActualPhotoCount($sub, $item);
                            $targetCode = $resolveCodeForSize($subW, $subH);
                            if ($targetCode !== null) {
                                $addPet4kArea($targetCode, $subW, $subH, $subQty);
                            }
                        }
                    } else {
                        $w = (int) ($item->width_cm ?? 0);
                        $h = (int) ($item->height_cm ?? 0);
                        if (($w <= 0 || $h <= 0) && preg_match('/(\d{2,3})\s*[xX*×]\s*(\d{2,3})/u', (string) $item->product_name, $mSize)) {
                            $w = (int) $mSize[1];
                            $h = (int) $mSize[2];
                        }
                        $qty = $this->getItemPhotoCount($item);
                        $targetCode = $resolveCodeForSize($w, $h);
                        if ($targetCode !== null) {
                            $addPet4kArea($targetCode, $w, $h, $qty);
                        }
                    }
                }
            }

            // Vật tư khác theo BoM (ProductMaterialRule)
            if ($item->product && $item->product->materialRules) {
                foreach ($item->product->materialRules as $rule) {
                    $mat = $rule->material;
                    if (! $mat) {
                        continue;
                    }

                    $qty = $this->calculateRuleUsage($rule, $item);
                    $demandList[$mat->id] = [
                        'material_id' => $mat->id,
                        'material_code' => $mat->code,
                        'material_name' => $mat->name,
                        'category' => $mat->category,
                        'quantity' => ($demandList[$mat->id]['quantity'] ?? 0) + $qty,
                        'unit' => $mat->unit,
                        'details' => ['formula' => $rule->formula_type, 'norm' => (float) $rule->norm_quantity],
                    ];
                }
            }
        }

        // Tính lượng khung theo quy cách cắt & tối ưu thanh
        foreach ($frameRequestsByProfile as $pid => $data) {
            $profile = $data['profile'];
            $result = $this->cuttingService->optimizeCuts($profile, $data['frames']);

            $mat = $profile->material;
            if ($mat) {
                $demandList[$mat->id] = [
                    'material_id' => $mat->id,
                    'material_code' => $mat->code,
                    'material_name' => $mat->name,
                    'category' => $mat->category,
                    'quantity' => $result['total_meters'],
                    'unit' => $mat->unit,
                    'details' => [
                        'total_bars' => $result['total_bars'],
                        'cutting_plan' => $result['cutting_plan'],
                        'precut_reused' => $result['precut_reused'] ?? [],
                        'scraps_generated' => $result['scraps_generated'],
                        'scraps_reused' => $result['scraps_reused'],
                    ],
                ];
            }
        }

        // G. Ti?u th? H?p T (H?p T nh? v? H?p T v?a)
        $boxTDemands = $this->calculateBoxTDemand($order);
        foreach ($boxTDemands as $boxData) {
            if ($boxData['quantity'] > 0 && $boxData['material']) {
                $mat = $boxData['material'];
                $demandList[$mat->id] = [
                    'material_id' => $mat->id,
                    'material_code' => $mat->code,
                    'material_name' => $mat->name,
                    'category' => $mat->category,
                    'quantity' => (float) $boxData['quantity'],
                    'unit' => $mat->unit ?: 'Cái',
                    'details' => $boxData['details'],
                ];
            }
        }

        // H. Ti?u th? v?t t? LED (1 s?n ph?m LED = 1 t?m / c?i LED c?ng c?)
        $ledDemands = $this->calculateLedDemand($order);
        foreach ($ledDemands as $ledData) {
            if ($ledData['quantity'] > 0 && $ledData['material']) {
                $mat = $ledData['material'];
                $demandList[$mat->id] = [
                    'material_id' => $mat->id,
                    'material_code' => $mat->code,
                    'material_name' => $mat->name,
                    'category' => $mat->category,
                    'quantity' => (float) $ledData['quantity'],
                    'unit' => $mat->unit ?: 'Tấm',
                    'details' => $ledData['details'],
                ];
            }
        }

        // I. Ti?u th? v?t t? K?nh c??ng l?c (1 s?n ph?m m?t K?nh / KCL = 1 t?m K?nh c?ng c?)
        $kinhDemands = $this->calculateKinhDemand($order);
        foreach ($kinhDemands as $kinhData) {
            if ($kinhData['quantity'] > 0 && $kinhData['material']) {
                $mat = $kinhData['material'];
                $demandList[$mat->id] = [
                    'material_id' => $mat->id,
                    'material_code' => $mat->code,
                    'material_name' => $mat->name,
                    'category' => $mat->category,
                    'quantity' => (float) $kinhData['quantity'],
                    'unit' => $mat->unit ?: 'Tấm',
                    'details' => $kinhData['details'],
                ];
            }
        }

        // J. Ti?u th? v?t t? Standee (t?nh t? ng?y 17-10-2026 cho 2 c? 60x160 v? 80x180)
        $standeeDemands = $this->calculateStandeeDemand($order);
        foreach ($standeeDemands as $stdData) {
            if ($stdData['quantity'] > 0 && $stdData['material']) {
                $mat = $stdData['material'];
                $demandList[$mat->id] = [
                    'material_id' => $mat->id,
                    'material_code' => $mat->code,
                    'material_name' => $mat->name,
                    'category' => $mat->category,
                    'quantity' => (float) $stdData['quantity'],
                    'unit' => $mat->unit ?: 'Cái',
                    'details' => $stdData['details'],
                ];
            }
        }

        return $demandList;
    }

    /**
     * Nhận diện nhóm hộp đựng tương ứng với loại khung (Yêu cầu 3)
     */
    private function resolveBoxCategory(OrderItem $item): ?string
    {
        $w = (int) ($item->width_cm ?? 0);
        $h = (int) ($item->height_cm ?? 0);
        $pName = mb_strtoupper(trim((string) ($item->product_name ?? '')), 'UTF-8');
        $is60x90 = ($w === 60 && $h === 90) || ($w === 90 && $h === 60) || str_contains($pName, '60X90') || str_contains($pName, '90X60');

        // Chỉ sản phẩm cỡ 60x90 mới có hộp đựng
        if (! $is60x90) {
            return null;
        }

        $fType = mb_strtoupper(trim((string) ($item->frame_type_name ?? '')), 'UTF-8');
        $fGroup = mb_strtoupper(trim((string) ($item->frame_group_name ?? '')), 'UTF-8');
        $pCode = mb_strtoupper(trim((string) ($item->product_code ?? '')), 'UTF-8');
        $rawFrameCode = mb_strtoupper(trim((string) ($item->product?->frameType?->code ?? '')), 'UTF-8');
        $faceName = mb_strtoupper(trim((string) ($item->face_type_name ?? '')), 'UTF-8');
        $combined = "{$fType} {$fGroup} {$pName}";
        $allCombined = "{$combined} {$pCode} {$rawFrameCode} {$faceName}";
        $asciiCombined = strtoupper(Str::ascii($allCombined));

        $normFrame = self::normalizeFrameCode(
            $item->frame_type_name,
            $item->frame_group_name,
            $item->product_name,
            $rawFrameCode ?: $item->product_code
        );

        // 0. Khung AL5 (4 màu: AL5V, AL5X, AL5B, AL5D) cỡ 60x90: tính tiêu thụ cho Hộp 4K
        if (self::isAL5($normFrame) || preg_match('/\bAL\s*0?5[VXBD]?\b/i', $asciiCombined)) {
            return 'hop_4k';
        }

        // 1. Khung AL1 (2 màu: AL1V, AL1X) và AL2 (2 màu: AL2V, AL2B) cỡ 60x90: CHỈ tính riêng cho Hộp AL
        if (self::isAL12($normFrame) || preg_match('/\bAL\s*0?[12][VXB]?\b/i', $asciiCombined)) {
            return 'hop_al';
        }

        // 2. Khung LT cỡ 60x90: MẶC ĐỊNH tiêu thụ Hộp LT
        if (str_contains($fType, 'LT') || str_contains($fGroup, 'LT') || str_contains($asciiCombined, 'LONG TRONG')) {
            return 'hop_lt';
        }

        // 3. Khung Q cỡ 60x90: MẶC ĐỊNH tiêu thụ Hộp Q
        if (preg_match('/^Q\d/i', $fType) || preg_match('/^Q\d/i', $fGroup) || str_contains($asciiCombined, 'KHUNG Q')) {
            return 'hop_q';
        }

        // 4. Khung 60x90 4K bọc viền trắng và bạc: tính cho Hộp 4K (khi đơn có chọn hộp đựng)
        $hasBox = ((int) ($item->album_box ?? 0) === 1 || trim((string) ($item->album_box_type ?? '')) === 'photo' || (int) ($item->box_price ?? 0) > 0);
        if ($hasBox) {
            $is4k = str_contains($asciiCombined, '4K');
            $isKhongVien = str_contains($asciiCombined, 'KHONG VIEN') || str_contains($asciiCombined, 'KHONG BOC VIEN');
            $isVien = ! $isKhongVien && (str_contains($asciiCombined, 'VIEN') || str_contains($asciiCombined, 'BOC VIEN'));
            $isBacTrang = str_contains($asciiCombined, 'BAC') || str_contains($asciiCombined, 'TRANG') || preg_match('/\b(VB|VT)\b/i', $asciiCombined);
            if ($is4k && $isVien && $isBacTrang) {
                return 'hop_4k';
            }
        }

        return null;
    }

    /**
     * Tính tổng số ảnh thực tế khách đặt của một dòng đơn hàng (OrderItem)
     */
    private function getItemPhotoCount(OrderItem $item): int
    {
        return self::calculateActualPhotoCount($item);
    }

    public static function calculateSubItemActualPhotoCount(array $sub, ?OrderItem $item = null): int
    {
        $itemQty = max(1, (int) ($item?->quantity ?? 1));
        $subUploaded = (int) ($sub['uploaded_quantity'] ?? 0);
        if ($subUploaded <= 0 && ! empty($sub['uploaded_images']) && is_array($sub['uploaded_images'])) {
            $subUploaded = count($sub['uploaded_images']);
        }
        $subIncluded = (int) ($sub['included_total'] ?? $sub['included_quantity'] ?? $sub['quantity'] ?? 1);
        $subExtra = (int) ($sub['extra_quantity'] ?? 0);

        return max(
            $subUploaded * $itemQty,
            ($subIncluded * $itemQty) + $subExtra,
            $subUploaded,
            $subIncluded
        );
    }

    public static function calculateActualPhotoCount(OrderItem $item): int
    {
        $itemQty = max(1, (int) ($item->quantity ?? 1));
        $uploadedQty = (int) ($item->uploaded_quantity ?? 0);
        $extraQty = (int) ($item->extra_quantity ?? 0);
        $boxQty = (int) ($item->box_quantity ?? 0);

        $breakdownTotal = 0;
        if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
            foreach ($item->display_size_breakdown as $sub) {
                if (is_array($sub)) {
                    $breakdownTotal += self::calculateSubItemActualPhotoCount($sub, $item);
                }
            }
        }

        $imageCount = is_array($item->images) ? count($item->images) : 0;

        return max(
            $itemQty,
            $uploadedQty * $itemQty,
            ($itemQty + $extraQty),
            $boxQty,
            $breakdownTotal,
            $imageCount * $itemQty
        );
    }

    /**
     * Tìm vật tư Hộp theo category và kích thước
     */
    private function resolveBoxMaterial(string $boxCategory, int $w = 0, int $h = 0): ?Material
    {
        // 1. Tìm trong nhóm hop_60x90 theo tên hoặc mã
        $searchKey = match ($boxCategory) {
            'hop_lt', 'lt' => 'LT',
            'hop_al', 'al' => 'AL',
            'hop_q', 'q' => 'Q',
            'hop_4k', '4k' => '4K',
            default => $boxCategory,
        };

        $mat = Material::where('category', 'hop_60x90')
            ->where(function ($q) use ($searchKey) {
                $q->where('code', 'LIKE', "%{$searchKey}%")
                    ->orWhere('name', 'LIKE', "%{$searchKey}%");
            })
            ->first();

        if ($mat) {
            return $mat;
        }

        // 2. Fallback tìm theo category cũ nếu có
        $query = Material::where('category', $boxCategory)->where('status', 'active');
        if ($w > 0 && $h > 0) {
            $dim1 = min($w, $h);
            $dim2 = max($w, $h);
            $candidates = (clone $query)->get();
            foreach ($candidates as $c) {
                $clean = strtoupper(preg_replace('/[^0-9X]/i', '', $c->code.' '.$c->name));
                if (str_contains($clean, "{$dim1}X{$dim2}") || str_contains($clean, "{$dim2}X{$dim1}")) {
                    return $c;
                }
            }
        }

        return $query->first();
    }

    /**
     * Tìm vật tư Pet 8k theo kích thước (1 ảnh = 1 tấm cùng cỡ)
     */
    private function resolvePet8kMaterial(int $w, int $h): ?Material
    {
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        $dim1 = min($w, $h);
        $dim2 = max($w, $h);

        $materials = Material::where('category', 'pet_8k')->where('status', 'active')->get();
        foreach ($materials as $m) {
            $clean = strtoupper(preg_replace('/[^0-9X]/i', '', $m->code.' '.$m->name));
            if (str_contains($clean, "{$dim1}X{$dim2}") || str_contains($clean, "{$dim2}X{$dim1}")) {
                return $m;
            }
        }

        foreach ($materials as $m) {
            $str = strtoupper($m->code.' '.$m->name);
            if (preg_match("/\b{$dim1}\b/", $str) && preg_match("/\b{$dim2}\b/", $str)) {
                return $m;
            }
        }

        return null;
    }

    public static function isLarge4kSize(float $w, float $h, string $productCode = ''): bool
    {
        if ($w > 0 && $h > 0) {
            $short = min($w, $h);
            $long = max($w, $h);

            return ($short >= 38.0 && $long >= 58.0) || $short >= 58.0 || $long >= 60.0;
        }

        return str_starts_with(strtoupper(trim($productCode)), 'AP');
    }

    /**
     * Kiểm tra kích thước ảnh 4K nhỏ có thuộc diện in máy LAB (chỉ từ cỡ 20x30 trở xuống: <= 20x30cm).
     * Các cỡ trên 20x30 (như 25x35, 25x38, 30x40, 30x45, 35x50...) đi theo luồng 4K nhỏ bình thường (auto ghép khung).
     */
    public static function isLab4kEligibleSize(float $w, float $h, string $productCode = ''): bool
    {
        if (self::isLarge4kSize($w, $h, $productCode)) {
            return false;
        }
        if ($w > 0 && $h > 0) {
            $short = min($w, $h);
            $long = max($w, $h);

            return $short <= 21.5 && $long <= 31.5;
        }

        return false;
    }

    public function isOrderLabMachine(Order $order): bool
    {
        $togglesFile = storage_path('app/compositor_toggles_config.json');
        if (is_file($togglesFile)) {
            $togglesRaw = @file_get_contents($togglesFile);
            $togglesData = is_string($togglesRaw) ? json_decode($togglesRaw, true) : null;
            if (is_array($togglesData) && ! empty($togglesData['lab_4k_all_customers'])) {
                return true;
            }
        }

        $orderUser = $order->user;
        if ($orderUser) {
            $owner = $orderUser->isSubaccount() ? ($orderUser->parentAccount ?? $orderUser) : $orderUser;
            if ($owner?->convention?->print_lab_machine) {
                return true;
            }
            $ownerText = mb_strtoupper(trim((string) ($owner?->shop_name ?? '').' '.(string) ($owner?->name ?? '')), 'UTF-8');
            if (str_contains($ownerText, 'NGỌC ANH') || str_contains(strtoupper(Str::ascii($ownerText)), 'NGOC ANH')) {
                return true;
            }
        }

        $custText = mb_strtoupper(trim((string) ($order->shop_name ?? '').' '.(string) ($order->customer_name ?? '')), 'UTF-8');
        $custAscii = strtoupper(Str::ascii($custText));
        if (preg_match('/\bLAB\b/i', $custAscii) || str_contains($custAscii, 'NGOC ANH')) {
            return true;
        }

        return false;
    }

    public function isItemExplicitLab(OrderItem $item): bool
    {
        $text = strtoupper(Str::ascii(implode(' ', [
            (string) $item->product_code,
            (string) $item->product_name,
            (string) $item->face_type_name,
            (string) ($item->notes ?? ''),
            (string) ($item->print_note ?? ''),
        ])));

        return (bool) preg_match('/\b(4K\s*LAB|IN\s*LAB|MAY\s*LAB|LAB)\b/i', $text);
    }

    public function resolvePet4kMaterial(string $targetCode): ?Material
    {
        $targetUpper = mb_strtoupper(trim($targetCode), 'UTF-8');
        $targetAscii = strtoupper(Str::ascii($targetUpper));

        // 1. 4K PP (4K nhỏ in LAB)
        if ($targetUpper === '4K PP' || $targetAscii === '4K PP' || (str_contains($targetAscii, '4K') && str_contains($targetAscii, 'PP'))) {
            $mat = Material::where('category', 'pet_4k')
                ->where('status', 'active')
                ->where(function ($q) {
                    $q->where('code', '4K PP')
                        ->orWhere('name', '4K PP')
                        ->orWhere(function ($q2) {
                            $q2->where('code', 'like', '%4K%')->where('code', 'like', '%PP%');
                        })
                        ->orWhere(function ($q2) {
                            $q2->where('name', 'like', '%4k%')->where('name', 'like', '%pp%');
                        });
                })
                ->first();
            if ($mat) {
                return $mat;
            }
        }

        // 2. SẦN PP (Các ảnh sần ngoài Standee PP từ 28/11/2026)
        if ($targetUpper === 'SẦN PP' || $targetAscii === 'SAN PP' || ((str_contains($targetUpper, 'SẦN') || str_contains($targetAscii, 'SAN')) && str_contains($targetAscii, 'PP'))) {
            $mat = Material::where('category', 'pet_4k')
                ->where('status', 'active')
                ->where(function ($q) {
                    $q->where('code', 'SẦN PP')
                        ->orWhere('code', 'SAN PP')
                        ->orWhere('name', 'Sần PP')
                        ->orWhere(function ($q2) {
                            $q2->where(function ($q3) {
                                $q3->where('code', 'like', '%SẦN%')->orWhere('code', 'like', '%SAN%')->orWhere('name', 'like', '%sần%');
                            })->where(function ($q3) {
                                $q3->where('code', 'like', '%PP%')->orWhere('name', 'like', '%PP%');
                            });
                        });
                })
                ->first();
            if ($mat) {
                return $mat;
            }
        }

        // 3. 3D SẦN (Standee PP từ 28/11/2026 hoặc ảnh sần trước 28/11/2026)
        if (str_contains($targetUpper, 'SẦN') || str_contains($targetAscii, 'SAN') || str_contains($targetAscii, '3D')) {
            $mat = Material::where('category', 'pet_4k')
                ->where('status', 'active')
                ->where('code', 'not like', '%PP%')
                ->where('name', 'not like', '%PP%')
                ->where(function ($q) {
                    $q->where('code', 'like', '%SẦN%')
                        ->orWhere('name', 'like', '%sần%')
                        ->orWhere('code', 'like', '%SAN%')
                        ->orWhere('name', 'like', '%san%')
                        ->orWhere('code', 'like', '%3D%')
                        ->orWhere('name', 'like', '%3d%');
                })
                ->first();
            if ($mat) {
                return $mat;
            }
        }

        // 4. 4K MỜ
        if (str_contains($targetUpper, 'MỜ') || str_contains($targetAscii, 'MO') || str_contains($targetAscii, '4KM')) {
            $mat = Material::where('category', 'pet_4k')
                ->where('status', 'active')
                ->where(function ($q) {
                    $q->where('code', '4K MỜ')
                        ->orWhere('code', 'like', '%MỜ%')
                        ->orWhere('name', 'like', '%mờ%');
                })
                ->first();
            if ($mat) {
                return $mat;
            }
        }

        // 5. 4K (4K to & 4K nhỏ thường)
        $mat = Material::where('category', 'pet_4k')
            ->where('status', 'active')
            ->where(function ($q) use ($targetUpper) {
                $q->where('code', $targetUpper)->orWhere('name', $targetUpper);
            })
            ->first();

        if (! $mat) {
            $mat = Material::where('category', 'pet_4k')
                ->where('status', 'active')
                ->where('code', 'not like', '%PP%')
                ->where('code', 'not like', '%MỜ%')
                ->where('code', 'not like', '%SẦN%')
                ->where(function ($q) use ($targetUpper) {
                    $q->where('code', 'like', "%{$targetUpper}%")->orWhere('name', 'like', "%{$targetUpper}%");
                })
                ->first();
        }

        if (! $mat) {
            $mat = Material::where('category', 'pet_4k')
                ->where('status', 'active')
                ->first();
        }

        return $mat;
    }

    public function calculatePet4kAreaM2(int $w, int $h, int $qty): float
    {
        if ($w <= 0 || $h <= 0 || $qty <= 0) {
            return 0.0;
        }

        return round(($w * $h / 10000.0) * $qty, 2);
    }

    private function calculateRuleUsage(ProductMaterialRule $rule, OrderItem $item): float
    {
        $norm = (float) $rule->norm_quantity;
        $itemQty = $this->getItemPhotoCount($item);
        $w_m = ((float) ($item->width_cm ?? 0)) / 100.0;
        $h_m = ((float) ($item->height_cm ?? 0)) / 100.0;

        switch ($rule->formula_type) {
            case ProductMaterialRule::FORMULA_AREA:
                $area = $w_m * $h_m;

                return round($area * $norm * $itemQty, 3);
            case ProductMaterialRule::FORMULA_PERIMETER:
                $perimeter = 2 * ($w_m + $h_m);

                return round($perimeter * $norm * $itemQty, 3);
            case ProductMaterialRule::FORMULA_FIXED:
            default:
                return round($norm * $itemQty, 3);
        }
    }

    /**
     * Chuan hoa ma khung de nhan dien quy tac Hop T (ASCII-safe)
     */
    public static function normalizeFrameCode(?string $ftName, ?string $fgName = null, ?string $pName = null, ?string $rawCode = null): ?string
    {
        $raw = "{$rawCode} {$ftName} {$fgName} {$pName}";
        $folded = strtolower(Str::ascii($raw));
        $folded = preg_replace('/[^a-z0-9]+/i', ' ', $folded);
        $folded = " {$folded} ";

        // AL5 (4 mau: Vang, Xanh, Bac, Den)
        if (preg_match('/ al\s*0?5\s*v | al5v | al\s*0?5.*?\bvang\b/i', $folded)) {
            return 'AL5V';
        }
        if (preg_match('/ al\s*0?5\s*x | al5x | al\s*0?5.*?\bxanh\b/i', $folded)) {
            return 'AL5X';
        }
        if (preg_match('/ al\s*0?5\s*b | al5b | al\s*0?5.*?\bbac\b/i', $folded)) {
            return 'AL5B';
        }
        if (preg_match('/ al\s*0?5\s*d | al5d | al\s*0?5.*?\bden\b/i', $folded)) {
            return 'AL5D';
        }
        if (preg_match('/ al\s*0?5\b/i', $folded)) {
            return 'AL5';
        }

        // AL1 (2 mau: Vang, Xanh), AL2 (2 mau: Vang, Bac)
        if (preg_match('/ al\s*0?1\s*v | al1v | al\s*0?1.*?\bvang\b/i', $folded)) {
            return 'AL1V';
        }
        if (preg_match('/ al\s*0?1\s*x | al1x | al\s*0?1.*?\bxanh\b/i', $folded)) {
            return 'AL1X';
        }
        if (preg_match('/ al\s*0?1\b/i', $folded)) {
            return 'AL1';
        }
        if (preg_match('/ al\s*0?2\s*v | al2v | al\s*0?2.*?\bvang\b/i', $folded)) {
            return 'AL2V';
        }
        if (preg_match('/ al\s*0?2\s*b | al2b | al\s*0?2.*?\bbac\b/i', $folded)) {
            return 'AL2B';
        }
        if (preg_match('/ al\s*0?2\b/i', $folded)) {
            return 'AL2';
        }

        // NK
        if (preg_match('/\bnk\s*3\s*a\b/i', $folded)) {
            return 'NK3A';
        }
        if (preg_match('/\bnk\s*3\s*c\b/i', $folded)) {
            return 'NK3C';
        }
        if (preg_match('/\bnk\s*2\s*a\b/i', $folded)) {
            return 'NK2A';
        }
        if (preg_match('/\bnk\s*4\s*a\b/i', $folded)) {
            return 'NK4A';
        }
        if (preg_match('/\bnk\s*4\s*b\b/i', $folded)) {
            return 'NK4B';
        }
        if (preg_match('/\bnk\s*1\s*b\b/i', $folded)) {
            return 'NK1B';
        }
        if (preg_match('/\bnk\s*1\b/i', $folded)) {
            return 'NK1';
        }

        return null;
    }

    public static function isAL5(?string $code): bool
    {
        return in_array($code, ['AL5', 'AL5V', 'AL5X', 'AL5B', 'AL5D'], true);
    }

    public static function isAL12(?string $code): bool
    {
        return in_array($code, ['AL1', 'AL1V', 'AL1X', 'AL2', 'AL2V', 'AL2B'], true);
    }

    public static function isSmallStdFrame(?string $code): bool
    {
        return in_array($code, ['NK3A', 'NK3C', 'NK1']) || self::isAL5($code);
    }

    public static function isSmallExtFrame(?string $code): bool
    {
        return in_array($code, ['NK2A', 'NK4A', 'NK4B']);
    }

    public static function isMediumFrame(?string $code): bool
    {
        return in_array($code, ['NK3A', 'NK3C', 'NK1', 'NK2A', 'NK4A', 'NK4B', 'AL1V', 'AL1X', 'AL2V', 'AL2B']) || self::isAL5($code);
    }

    /**
     * Tim vat tu Hop T (nho hoac vua)
     */
    public function resolveBoxTMaterial(string $type): ?Material
    {
        $isVua = in_array($type, ['hop_t_vua', 't_vua', 'vua']);
        $targetId = $isVua ? 81 : 80;
        $mat = Material::find($targetId);
        if ($mat) {
            return $mat;
        }

        $searchKey = $isVua ? 'VUA' : 'NHO';

        return Material::where('category', 'hop_60x90')
            ->get()
            ->first(function ($m) use ($searchKey) {
                $codeAscii = strtoupper(Str::ascii($m->code.' '.$m->name));

                return str_contains($codeAscii, 'HOP T') && str_contains($codeAscii, $searchKey);
            });
    }

    /**
     * Tinh toan tieu thu Hop T (Hop T nho va Hop T vua) cho mot don hang
     */
    public function calculateBoxTDemand(Order $order): array
    {
        $matTNho = $this->resolveBoxTMaterial('hop_t_nho');
        $matTVua = $this->resolveBoxTMaterial('hop_t_vua');

        $nhoQty = 0;
        $vuaQty = 0;
        $nhoDetails = [];
        $vuaDetails = [];

        $looseAL5_2030 = 0;
        $looseAL5_1521 = 0;
        $loose1521_std = 0;
        $loose1521_ext = 0;

        if (! $order->relationLoaded('items')) {
            $order->load(['items.product.frameType']);
        }

        foreach ($order->items as $item) {
            $pn = strtoupper(trim((string) ($item->product_name ?? '')));
            $ft = trim((string) ($item->frame_type_name ?? ''));
            $fg = trim((string) ($item->frame_group_name ?? ''));
            $rawCode = $item->product?->frameType?->code;
            $frameCode = self::normalizeFrameCode($ft, $fg, $pn, $rawCode);
            $qty = max(1, (int) ($item->quantity ?? 1));

            // 1. Kiem tra Bo khung tu chon (BKTC)
            if (preg_match('/BKTC|BỘ KHUNG TỰ CHỌN/iu', $pn) || str_contains($pn, 'BKTC')) {
                $totalPhotos = 0;
                $has3550 = false;
                if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                    foreach ($item->display_size_breakdown as $b) {
                        $w = (int) ($b['width_cm'] ?? 0);
                        $h = (int) ($b['height_cm'] ?? 0);
                        $q = self::calculateSubItemActualPhotoCount($b, $item);
                        $totalPhotos += $q;
                        if (($w == 35 && $h == 50) || ($w == 50 && $h == 35)) {
                            $has3550 = true;
                        }
                    }
                } else {
                    $totalPhotos = $this->getItemPhotoCount($item);
                    $w = (int) ($item->width_cm ?? 0);
                    $h = (int) ($item->height_cm ?? 0);
                    if (($w == 35 && $h == 50) || ($w == 50 && $h == 35)) {
                        $has3550 = true;
                    }
                }

                if ($totalPhotos < 13) {
                    if (! $has3550 && self::isSmallStdFrame($frameCode)) {
                        $nhoQty += $qty;
                        $nhoDetails[] = [
                            'item_id' => $item->id,
                            'type' => 'BKTC',
                            'photos' => $totalPhotos,
                            'frame' => $frameCode,
                            'quantity' => $qty,
                        ];
                    }
                } else { // >= 13
                    if (self::isMediumFrame($frameCode)) {
                        $vuaQty += $qty;
                        $vuaDetails[] = [
                            'item_id' => $item->id,
                            'type' => 'BKTC',
                            'photos' => $totalPhotos,
                            'frame' => $frameCode,
                            'quantity' => $qty,
                        ];
                    }
                }

                continue;
            }

            // 2. Kiem tra Bo khung T (T1 den T8)
            if (preg_match('/^(?:T([1-8])\b|.*?\bT([1-8])\b)/iu', $pn, $m)) {
                $tNum = (int) $m[1];
                if ($tNum >= 1 && $tNum <= 4) {
                    if (in_array($tNum, [1, 2])) {
                        if (self::isSmallStdFrame($frameCode) || self::isSmallExtFrame($frameCode)) {
                            $nhoQty += $qty;
                            $nhoDetails[] = [
                                'item_id' => $item->id,
                                'type' => "T{$tNum}",
                                'frame' => $frameCode,
                                'quantity' => $qty,
                            ];
                        }
                    } else { // T3, T4
                        if (self::isSmallStdFrame($frameCode)) {
                            $nhoQty += $qty;
                            $nhoDetails[] = [
                                'item_id' => $item->id,
                                'type' => "T{$tNum}",
                                'frame' => $frameCode,
                                'quantity' => $qty,
                            ];
                        }
                    }
                } elseif ($tNum >= 5 && $tNum <= 8) {
                    $isT6SmallFrame = ($tNum === 6 && in_array($frameCode, ['NK3A', 'NK3C', 'NK1'], true));
                    if (self::isAL5($frameCode) || $isT6SmallFrame) {
                        $nhoQty += $qty;
                        $nhoDetails[] = [
                            'item_id' => $item->id,
                            'type' => "T{$tNum}",
                            'frame' => $frameCode,
                            'quantity' => $qty,
                        ];
                    } elseif (self::isMediumFrame($frameCode)) {
                        $vuaQty += $qty;
                        $vuaDetails[] = [
                            'item_id' => $item->id,
                            'type' => "T{$tNum}",
                            'frame' => $frameCode,
                            'quantity' => $qty,
                        ];
                    }
                }

                continue;
            }

            // 3. Anh de ban le (khong thuoc BKTC hay T1-T8)
            if (self::isAL5($frameCode)) {
                $w = (int) ($item->width_cm ?? 0);
                $h = (int) ($item->height_cm ?? 0);
                $itPhotos = $this->getItemPhotoCount($item);
                if (($w == 20 && $h == 30) || ($w == 30 && $h == 20)) {
                    $looseAL5_2030 += $itPhotos;
                } elseif (($w == 15 && $h == 21) || ($w == 21 && $h == 15)) {
                    $looseAL5_1521 += $itPhotos;
                }
            } else {
                $w = (int) ($item->width_cm ?? 0);
                $h = (int) ($item->height_cm ?? 0);
                if (($w == 15 && $h == 21) || ($w == 21 && $h == 15)) {
                    $itPhotos = $this->getItemPhotoCount($item);
                    if (self::isSmallStdFrame($frameCode)) {
                        $loose1521_std += $itPhotos;
                    } elseif (self::isMediumFrame($frameCode)) {
                        $loose1521_ext += $itPhotos;
                    }
                }
            }
        }

        // Xu ly AL5 de ban: cu 4 anh 20x30 va 7 anh 15x21 tieu thu 1 hop T nho
        if ($looseAL5_2030 > 0 && $looseAL5_1521 > 0) {
            $combos = intval(min(floor($looseAL5_2030 / 4), floor($looseAL5_1521 / 7)));
            if ($combos > 0) {
                $nhoQty += $combos;
                $nhoDetails[] = [
                    'type' => 'AL5_COMBO_4_7',
                    'photos_2030' => $looseAL5_2030,
                    'photos_1521' => $looseAL5_1521,
                    'combos' => $combos,
                    'quantity' => $combos,
                ];
                $looseAL5_1521 -= ($combos * 7);
            }
        }

        if ($looseAL5_1521 > 0) {
            $loose1521_std += $looseAL5_1521;
        }

        // Quy tac anh le 15x21:
        // - NK3A, NK3C, NK1, AL5: 7-12 anh -> 1 Hop T nho; > 12 anh -> 1 Hop T vua
        if ($loose1521_std >= 7 && $loose1521_std <= 12) {
            $nhoQty += 1;
            $nhoDetails[] = [
                'type' => 'LOOSE_15X21_STD',
                'photos' => $loose1521_std,
                'quantity' => 1,
            ];
        } elseif ($loose1521_std > 12) {
            $vuaQty += 1;
            $vuaDetails[] = [
                'type' => 'LOOSE_15X21_STD',
                'photos' => $loose1521_std,
                'quantity' => 1,
            ];
        }

        // - NK2A, NK4A, NK4B, AL1V, AL1X, AL2V, AL2B: > 12 anh -> 1 Hop T vua
        if ($loose1521_ext > 12) {
            $vuaQty += 1;
            $vuaDetails[] = [
                'type' => 'LOOSE_15X21_EXT',
                'photos' => $loose1521_ext,
                'quantity' => 1,
            ];
        }

        return [
            'hop_t_nho' => [
                'material' => $matTNho,
                'quantity' => $nhoQty,
                'details' => ['box_type' => 'hop_t_nho', 'lines' => $nhoDetails],
            ],
            'hop_t_vua' => [
                'material' => $matTVua,
                'quantity' => $vuaQty,
                'details' => ['box_type' => 'hop_t_vua', 'lines' => $vuaDetails],
            ],
        ];
    }

    /**
     * Bu tru tieu thu Hop T hoi to cho cac don hang tu moc thoi gian chi dinh
     */
    public function retroactivelyDeductBoxT(string $startDate = '2026-09-15 00:00:00', bool $dryRun = false): array
    {
        $matTNho = $this->resolveBoxTMaterial('hop_t_nho');
        $matTVua = $this->resolveBoxTMaterial('hop_t_vua');

        if (! $matTNho || ! $matTVua) {
            throw new \RuntimeException('Không tìm thấy vật tư HOP T NHO hoặc HOP T VUA trong hệ thống.');
        }

        $orders = Order::where('created_at', '>=', $startDate)
            ->whereIn('status', [
                Order::STATUS_PRINTING,
                Order::STATUS_PRINTED,
                'in_production',
                'produced',
                'delivering',
                Order::STATUS_DELIVERED,
            ])
            ->with(['items.product.frameType'])
            ->orderBy('id', 'asc')
            ->get();

        $processedCount = 0;
        $totalNho = 0;
        $totalVua = 0;
        $orderLogs = [];

        foreach ($orders as $order) {
            $demands = $this->calculateBoxTDemand($order);
            $nhoQty = (float) ($demands['hop_t_nho']['quantity'] ?? 0);
            $vuaQty = (float) ($demands['hop_t_vua']['quantity'] ?? 0);

            if ($nhoQty <= 0 && $vuaQty <= 0) {
                continue;
            }

            // Kiem tra xem don nay da tung tru Hop T chua (tranh trung)
            $existingConsumptions = MaterialConsumption::where('order_id', $order->id)
                ->whereIn('material_id', [$matTNho->id, $matTVua->id])
                ->where('type', MaterialConsumption::TYPE_ACTUAL)
                ->where('status', MaterialConsumption::STATUS_CONFIRMED)
                ->pluck('material_id')
                ->toArray();

            $needDeductNho = ($nhoQty > 0 && ! in_array($matTNho->id, $existingConsumptions));
            $needDeductVua = ($vuaQty > 0 && ! in_array($matTVua->id, $existingConsumptions));

            if (! $needDeductNho && ! $needDeductVua) {
                continue;
            }

            if ($needDeductNho) {
                $totalNho += $nhoQty;
            }
            if ($needDeductVua) {
                $totalVua += $vuaQty;
            }
            $processedCount++;

            $orderLogs[] = [
                'order_code' => $order->code,
                'nho' => $needDeductNho ? $nhoQty : 0,
                'vua' => $needDeductVua ? $vuaQty : 0,
            ];

            if (! $dryRun) {
                DB::transaction(function () use ($order, $matTNho, $matTVua, $demands, $needDeductNho, $needDeductVua, $nhoQty, $vuaQty) {
                    if ($needDeductNho) {
                        $material = Material::lockForUpdate()->find($matTNho->id);
                        $beforeStock = (float) $material->current_stock;
                        $afterStock = $beforeStock - $nhoQty;

                        $tx = MaterialTransaction::create([
                            'material_id' => $material->id,
                            'type' => MaterialTransaction::TYPE_CONSUMPTION,
                            'quantity' => -$nhoQty,
                            'before_stock' => $beforeStock,
                            'after_stock' => $afterStock,
                            'unit' => $material->unit ?: 'Cái',
                            'transaction_date' => $order->created_at ?: now(),
                            'source_type' => 'order',
                            'source_id' => (string) $order->id,
                            'reference_code' => $order->code,
                            'creator_name' => 'Hệ thống (Bù trừ Hộp T từ 15-9-2026)',
                            'notes' => "Tiêu thụ Hộp T nhỏ sản xuất đơn hàng #{$order->code}",
                        ]);

                        $material->update(['current_stock' => $afterStock]);

                        MaterialConsumption::updateOrCreate(
                            [
                                'order_id' => $order->id,
                                'material_id' => $material->id,
                                'type' => MaterialConsumption::TYPE_ACTUAL,
                            ],
                            [
                                'quantity' => $nhoQty,
                                'unit' => $material->unit ?: 'Cái',
                                'details' => $demands['hop_t_nho']['details'],
                                'status' => MaterialConsumption::STATUS_CONFIRMED,
                                'confirmed_at' => $order->created_at ?: now(),
                                'transaction_id' => $tx->id,
                            ]
                        );
                    }

                    if ($needDeductVua) {
                        $material = Material::lockForUpdate()->find($matTVua->id);
                        $beforeStock = (float) $material->current_stock;
                        $afterStock = $beforeStock - $vuaQty;

                        $tx = MaterialTransaction::create([
                            'material_id' => $material->id,
                            'type' => MaterialTransaction::TYPE_CONSUMPTION,
                            'quantity' => -$vuaQty,
                            'before_stock' => $beforeStock,
                            'after_stock' => $afterStock,
                            'unit' => $material->unit ?: 'Cái',
                            'transaction_date' => $order->created_at ?: now(),
                            'source_type' => 'order',
                            'source_id' => (string) $order->id,
                            'reference_code' => $order->code,
                            'creator_name' => 'Hệ thống (Bù trừ Hộp T từ 15-9-2026)',
                            'notes' => "Tiêu thụ Hộp T vừa sản xuất đơn hàng #{$order->code}",
                        ]);

                        $material->update(['current_stock' => $afterStock]);

                        MaterialConsumption::updateOrCreate(
                            [
                                'order_id' => $order->id,
                                'material_id' => $material->id,
                                'type' => MaterialConsumption::TYPE_ACTUAL,
                            ],
                            [
                                'quantity' => $vuaQty,
                                'unit' => $material->unit ?: 'Cái',
                                'details' => $demands['hop_t_vua']['details'],
                                'status' => MaterialConsumption::STATUS_CONFIRMED,
                                'confirmed_at' => $order->created_at ?: now(),
                                'transaction_id' => $tx->id,
                            ]
                        );
                    }
                });
            }
        }

        $freshNho = Material::find($matTNho->id);
        $freshVua = Material::find($matTVua->id);

        return [
            'dry_run' => $dryRun,
            'start_date' => $startDate,
            'orders_processed' => $processedCount,
            'total_hop_t_nho' => $totalNho,
            'total_hop_t_vua' => $totalVua,
            'stock_nho' => [
                'before' => (float) $matTNho->current_stock,
                'after' => (float) $freshNho->current_stock,
            ],
            'stock_vua' => [
                'before' => (float) $matTVua->current_stock,
                'after' => (float) $freshVua->current_stock,
            ],
            'sample_orders' => array_slice($orderLogs, 0, 10),
        ];
    }

    /**
     * T?nh to?n nhu c?u v?t t? LED cho ??n h?ng
     */
    public function calculateLedDemand(Order $order): array
    {
        $ledDemands = [];

        if (! $order->relationLoaded('items')) {
            $order->load(['items.product']);
        }

        foreach ($order->items as $item) {
            $pn = strtoupper(trim((string) ($item->product_name ?? '')));
            $pc = strtoupper(trim((string) ($item->product_code ?? '')));
            $fn = strtoupper(trim((string) ($item->face_type_name ?? '')));

            $isLed = str_contains($pn, 'LED') || str_contains($pc, 'LED') || str_contains($fn, 'LED');
            if (! $isLed) {
                continue;
            }

            if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                foreach ($item->display_size_breakdown as $sub) {
                    $w = (int) ($sub['width_cm'] ?? 0);
                    $h = (int) ($sub['height_cm'] ?? 0);
                    $qty = self::calculateSubItemActualPhotoCount($sub, $item);
                    $mat = $this->resolveLedMaterial($w, $h, $pn, $pc);
                    if ($mat) {
                        $this->accumulateLedDemand($ledDemands, $mat, $qty, $item, "{$w}x{$h}");
                    }
                }
            } else {
                $w = (int) ($item->width_cm ?? 0);
                $h = (int) ($item->height_cm ?? 0);
                $qty = $this->getItemPhotoCount($item);
                $mat = $this->resolveLedMaterial($w, $h, $pn, $pc);
                if ($mat) {
                    $this->accumulateLedDemand($ledDemands, $mat, $qty, $item, "{$w}x{$h}");
                }
            }
        }

        return $ledDemands;
    }

    private function accumulateLedDemand(array &$ledDemands, Material $mat, int $qty, OrderItem $item, string $size): void
    {
        if (! isset($ledDemands[$mat->id])) {
            $ledDemands[$mat->id] = [
                'material' => $mat,
                'quantity' => 0,
                'details' => [
                    'material_code' => $mat->code,
                    'material_name' => $mat->name,
                    'lines' => [],
                ],
            ];
        }
        $ledDemands[$mat->id]['quantity'] += $qty;
        $ledDemands[$mat->id]['details']['lines'][] = [
            'item_id' => $item->id,
            'product' => $item->product_name,
            'size' => $size,
            'quantity' => $qty,
        ];
    }

    /**
     * T?m v?t t? LED theo k?ch th??c v? t?n/m? s?n ph?m
     */
    public function resolveLedMaterial(int $w, int $h, string $pn = '', string $pc = ''): ?Material
    {
        if ($w <= 0 || $h <= 0) {
            $text = "{$pn} {$pc}";
            if (preg_match('/(\d+)\s*[xX*]\s*(\d+)/', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            } elseif (preg_match('/LED(\d{2,3})(\d{2,3})/i', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            }
        }

        if ($w <= 0 || $h <= 0) {
            return null;
        }

        $dim1 = min($w, $h);
        $dim2 = max($w, $h);

        $materials = Material::where('category', 'led')->where('status', 'active')->get();
        foreach ($materials as $m) {
            $clean = strtoupper(preg_replace('/[^0-9X]/i', '', $m->code.' '.$m->name));
            if (str_contains($clean, "{$dim1}X{$dim2}") || str_contains($clean, "{$dim2}X{$dim1}")) {
                return $m;
            }
        }

        foreach ($materials as $m) {
            $str = strtoupper($m->code.' '.$m->name);
            if (preg_match("/{$dim1}/", $str) && preg_match("/{$dim2}/", $str)) {
                return $m;
            }
        }

        return null;
    }

    /**
     * B? tr? ti?u th? v?t t? LED h?i t? cho c?c ??n h?ng t? m?c th?i gian ch? ??nh
     */
    public function retroactivelyDeductLed(string $startDate = '2026-09-19 00:00:00', bool $dryRun = false): array
    {
        $orders = Order::where('created_at', '>=', $startDate)
            ->whereIn('status', [
                Order::STATUS_PRINTING,
                Order::STATUS_PRINTED,
                'in_production',
                'produced',
                'delivering',
                Order::STATUS_DELIVERED,
            ])
            ->with(['items.product'])
            ->orderBy('id', 'asc')
            ->get();

        $processedOrders = 0;
        $totalDeducted = [];
        $orderLogs = [];

        foreach ($orders as $order) {
            $demands = $this->calculateLedDemand($order);
            if (empty($demands)) {
                continue;
            }

            // Ki?m tra c?c v?t t? LED trong ??n n?y ?? ???c tr? ch?a
            $existingLedConsumptions = MaterialConsumption::where('order_id', $order->id)
                ->whereIn('material_id', array_keys($demands))
                ->where('type', MaterialConsumption::TYPE_ACTUAL)
                ->where('status', MaterialConsumption::STATUS_CONFIRMED)
                ->pluck('material_id')
                ->toArray();

            $toDeduct = [];
            foreach ($demands as $matId => $d) {
                if ($d['quantity'] > 0 && ! in_array($matId, $existingLedConsumptions)) {
                    $toDeduct[$matId] = $d;
                }
            }

            if (empty($toDeduct)) {
                continue;
            }

            $processedOrders++;
            $orderLog = [
                'order_code' => $order->code,
                'items' => [],
            ];

            foreach ($toDeduct as $matId => $d) {
                $qty = (float) $d['quantity'];
                $mat = $d['material'];
                $totalDeducted[$mat->code] = ($totalDeducted[$mat->code] ?? 0) + $qty;
                $orderLog['items'][] = [
                    'material_code' => $mat->code,
                    'quantity' => $qty,
                    'unit' => $mat->unit,
                ];
            }
            $orderLogs[] = $orderLog;

            if (! $dryRun) {
                DB::transaction(function () use ($order, $toDeduct) {
                    foreach ($toDeduct as $matId => $d) {
                        $material = Material::lockForUpdate()->find($matId);
                        if (! $material) {
                            continue;
                        }

                        $qty = (float) $d['quantity'];
                        $beforeStock = (float) $material->current_stock;
                        $afterStock = $beforeStock - $qty;

                        $tx = MaterialTransaction::create([
                            'material_id' => $material->id,
                            'type' => MaterialTransaction::TYPE_CONSUMPTION,
                            'quantity' => -$qty,
                            'before_stock' => $beforeStock,
                            'after_stock' => $afterStock,
                            'unit' => $material->unit ?: 'Tấm',
                            'transaction_date' => $order->created_at ?: now(),
                            'source_type' => 'order',
                            'source_id' => (string) $order->id,
                            'reference_code' => $order->code,
                            'creator_name' => 'Hệ thống (Bù trừ LED hồi tố)',
                            'notes' => "Tiêu thụ vật tư LED sản xuất đơn hàng #{$order->code}",
                        ]);

                        $material->update(['current_stock' => $afterStock]);

                        MaterialConsumption::updateOrCreate(
                            [
                                'order_id' => $order->id,
                                'material_id' => $material->id,
                                'type' => MaterialConsumption::TYPE_ACTUAL,
                            ],
                            [
                                'quantity' => $qty,
                                'unit' => $material->unit ?: 'Tấm',
                                'details' => $d['details'] ?? null,
                                'status' => MaterialConsumption::STATUS_CONFIRMED,
                                'confirmed_at' => $order->created_at ?: now(),
                                'transaction_id' => $tx->id,
                            ]
                        );
                    }
                });
            }
        }

        $freshMaterials = Material::where('category', 'led')->get();
        $stockSummary = [];
        foreach ($freshMaterials as $fm) {
            $stockSummary[$fm->code] = (float) $fm->current_stock;
        }

        return [
            'dry_run' => $dryRun,
            'start_date' => $startDate,
            'orders_processed' => $processedOrders,
            'total_deducted' => $totalDeducted,
            'current_stocks' => $stockSummary,
            'order_logs' => $orderLogs,
        ];
    }

    /**
     * T?nh to?n nhu c?u v?t t? K?nh c??ng l?c cho ??n h?ng
     */
    public function calculateKinhDemand(Order $order): array
    {
        $kinhDemands = [];

        if (! $order->relationLoaded('items')) {
            $order->load(['items.product']);
        }

        foreach ($order->items as $item) {
            $ascii = strtoupper(Str::ascii("{$item->product_name} {$item->product_code} {$item->face_type_name}"));
            $isKinh = str_contains($ascii, 'KINH') || str_contains($ascii, 'KCL');
            if (! $isKinh) {
                continue;
            }

            $pn = strtoupper(trim((string) ($item->product_name ?? '')));
            $pc = strtoupper(trim((string) ($item->product_code ?? '')));

            if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                foreach ($item->display_size_breakdown as $sub) {
                    $w = (int) ($sub['width_cm'] ?? 0);
                    $h = (int) ($sub['height_cm'] ?? 0);
                    $qty = self::calculateSubItemActualPhotoCount($sub, $item);
                    $mat = $this->resolveKinhMaterial($w, $h, $pn, $pc);
                    if ($mat) {
                        $this->accumulateKinhDemand($kinhDemands, $mat, $qty, $item, "{$w}x{$h}");
                    }
                }
            } else {
                $w = (int) ($item->width_cm ?? 0);
                $h = (int) ($item->height_cm ?? 0);
                $qty = $this->getItemPhotoCount($item);
                $mat = $this->resolveKinhMaterial($w, $h, $pn, $pc);
                if ($mat) {
                    $this->accumulateKinhDemand($kinhDemands, $mat, $qty, $item, "{$w}x{$h}");
                }
            }
        }

        return $kinhDemands;
    }

    private function accumulateKinhDemand(array &$kinhDemands, Material $mat, int $qty, OrderItem $item, string $size): void
    {
        if (! isset($kinhDemands[$mat->id])) {
            $kinhDemands[$mat->id] = [
                'material' => $mat,
                'quantity' => 0,
                'details' => [
                    'material_code' => $mat->code,
                    'material_name' => $mat->name,
                    'lines' => [],
                ],
            ];
        }
        $kinhDemands[$mat->id]['quantity'] += $qty;
        $kinhDemands[$mat->id]['details']['lines'][] = [
            'item_id' => $item->id,
            'product' => $item->product_name,
            'size' => $size,
            'quantity' => $qty,
        ];
    }

    /**
     * T?m v?t t? K?nh theo k?ch th??c v? t?n/m? s?n ph?m
     */
    public function resolveKinhMaterial(int $w, int $h, string $pn = '', string $pc = ''): ?Material
    {
        if ($w <= 0 || $h <= 0) {
            $text = "{$pn} {$pc}";
            if (preg_match('/(\d+)\s*[xX*]\s*(\d+)/', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            } elseif (preg_match('/(?:KINH|KCL|LED)(\d{2,3})(\d{2,3})/i', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            }
        }

        if ($w <= 0 || $h <= 0) {
            return null;
        }

        $dim1 = min($w, $h);
        $dim2 = max($w, $h);

        $materials = Material::where('category', 'kinh')->where('status', 'active')->get();
        foreach ($materials as $m) {
            $clean = strtoupper(preg_replace('/[^0-9X]/i', '', $m->code.' '.$m->name));
            if (str_contains($clean, "{$dim1}X{$dim2}") || str_contains($clean, "{$dim2}X{$dim1}")) {
                return $m;
            }
        }

        foreach ($materials as $m) {
            $str = strtoupper($m->code.' '.$m->name);
            if (preg_match("/{$dim1}/", $str) && preg_match("/{$dim2}/", $str)) {
                return $m;
            }
        }

        return null;
    }

    /**
     * B? tr? ti?u th? v?t t? K?nh c??ng l?c h?i t? cho c?c ??n h?ng t? m?c th?i gian ch? ??nh
     */
    public function retroactivelyDeductKinh(string $startDate = '2026-09-01 00:00:00', bool $dryRun = false): array
    {
        $orders = Order::where('created_at', '>=', $startDate)
            ->whereIn('status', [
                Order::STATUS_PRINTING,
                Order::STATUS_PRINTED,
                'in_production',
                'produced',
                'delivering',
                Order::STATUS_DELIVERED,
            ])
            ->with(['items.product'])
            ->orderBy('id', 'asc')
            ->get();

        $processedOrders = 0;
        $totalDeducted = [];
        $orderLogs = [];

        foreach ($orders as $order) {
            $demands = $this->calculateKinhDemand($order);
            if (empty($demands)) {
                continue;
            }

            // Ki?m tra c?c v?t t? K?nh trong ??n n?y ?? ???c tr? ch?a
            $existingKinhConsumptions = MaterialConsumption::where('order_id', $order->id)
                ->whereIn('material_id', array_keys($demands))
                ->where('type', MaterialConsumption::TYPE_ACTUAL)
                ->where('status', MaterialConsumption::STATUS_CONFIRMED)
                ->pluck('material_id')
                ->toArray();

            $toDeduct = [];
            foreach ($demands as $matId => $d) {
                if ($d['quantity'] > 0 && ! in_array($matId, $existingKinhConsumptions)) {
                    $toDeduct[$matId] = $d;
                }
            }

            if (empty($toDeduct)) {
                continue;
            }

            $processedOrders++;
            $orderLog = [
                'order_code' => $order->code,
                'items' => [],
            ];

            foreach ($toDeduct as $matId => $d) {
                $qty = (float) $d['quantity'];
                $mat = $d['material'];
                $totalDeducted[$mat->code] = ($totalDeducted[$mat->code] ?? 0) + $qty;
                $orderLog['items'][] = [
                    'material_code' => $mat->code,
                    'quantity' => $qty,
                    'unit' => $mat->unit ?: 'Tấm',
                ];
            }
            $orderLogs[] = $orderLog;

            if (! $dryRun) {
                DB::transaction(function () use ($order, $toDeduct) {
                    foreach ($toDeduct as $matId => $d) {
                        $material = Material::lockForUpdate()->find($matId);
                        if (! $material) {
                            continue;
                        }

                        $qty = (float) $d['quantity'];
                        $beforeStock = (float) $material->current_stock;
                        $afterStock = $beforeStock - $qty;

                        $tx = MaterialTransaction::create([
                            'material_id' => $material->id,
                            'type' => MaterialTransaction::TYPE_CONSUMPTION,
                            'quantity' => -$qty,
                            'before_stock' => $beforeStock,
                            'after_stock' => $afterStock,
                            'unit' => $material->unit ?: 'Tấm',
                            'transaction_date' => $order->created_at ?: now(),
                            'source_type' => 'order',
                            'source_id' => (string) $order->id,
                            'reference_code' => $order->code,
                            'creator_name' => 'Hệ thống (Bù trừ Kính hồi tố)',
                            'notes' => "Tiêu thụ vật tư Kính sản xuất đơn hàng #{$order->code}",
                        ]);

                        $material->update(['current_stock' => $afterStock]);

                        MaterialConsumption::updateOrCreate(
                            [
                                'order_id' => $order->id,
                                'material_id' => $material->id,
                                'type' => MaterialConsumption::TYPE_ACTUAL,
                            ],
                            [
                                'quantity' => $qty,
                                'unit' => $material->unit ?: 'Tấm',
                                'details' => $d['details'] ?? null,
                                'status' => MaterialConsumption::STATUS_CONFIRMED,
                                'confirmed_at' => $order->created_at ?: now(),
                                'transaction_id' => $tx->id,
                            ]
                        );
                    }
                });
            }
        }

        $freshMaterials = Material::where('category', 'kinh')->get();
        $stockSummary = [];
        foreach ($freshMaterials as $fm) {
            $stockSummary[$fm->code] = (float) $fm->current_stock;
        }

        return [
            'dry_run' => $dryRun,
            'start_date' => $startDate,
            'orders_processed' => $processedOrders,
            'total_deducted' => $totalDeducted,
            'current_stocks' => $stockSummary,
            'order_logs' => $orderLogs,
        ];
    }

    /**
     * Ki?m tra d?ng s?n ph?m c? thu?c nh?m danh m?c Standee (bao g?m c? Standee khung v? Ru?t Standee)
     */
    public function isStandeeAnyItem(OrderItem $item): bool
    {
        $catId = (int) ($item->product?->product_category_id ?? 0);
        if ($catId === 13) {
            return true;
        }

        $ascii = strtoupper(Str::ascii(
            "{$item->product_name} {$item->product_code} {$item->frame_group_name} {$item->frame_type_name}"
        ));
        $pCode = strtoupper(trim((string) ($item->product_code ?? '')));
        $pName = strtoupper(trim((string) ($item->product_name ?? '')));

        return
            str_starts_with($pCode, 'STD') ||
            str_starts_with($pName, 'STD') ||
            str_starts_with($pCode, 'RUOTSTD') ||
            str_starts_with($pName, 'RUOTSTD') ||
            preg_match('/\b(STD|STANDEE)\b/i', $ascii) === 1 ||
            str_contains($ascii, 'STANDEE') ||
            str_contains($ascii, 'KHUNG NHOM TINH DIEN');
    }

    /**
     * Ki?m tra d?ng s?n ph?m c? ph?i l? Standee ti?u th? ch?n/khung Standee (kh?ng t?nh Ru?t Standee in r?i)
     */
    public function isStandeeConsumptionItem(OrderItem $item): bool
    {
        if (! $this->isStandeeAnyItem($item)) {
            return false;
        }

        $ascii = strtoupper(Str::ascii(
            "{$item->product_name} {$item->product_code} {$item->frame_group_name} {$item->frame_type_name}"
        ));

        if (str_contains($ascii, 'RUOT')) {
            return false;
        }

        return true;
    }

    /**
     * T?nh to?n nhu c?u v?t t? Standee (std) cho ??n h?ng (?p d?ng t? ng?y 17-10-2026)
     */
    public function calculateStandeeDemand(Order $order): array
    {
        $standeeDemands = [];

        $orderDate = $order->created_at ? Carbon::parse($order->created_at) : null;
        if ($orderDate && $orderDate->lt('2026-10-17 00:00:00')) {
            return $standeeDemands;
        }

        if (! $order->relationLoaded('items')) {
            $order->load(['items.product']);
        }

        foreach ($order->items as $item) {
            $itemDate = $item->created_at ? Carbon::parse($item->created_at) : $orderDate;
            if ($itemDate && $itemDate->lt('2026-10-17 00:00:00')) {
                continue;
            }

            if (! $this->isStandeeConsumptionItem($item)) {
                continue;
            }

            $pn = strtoupper(trim((string) ($item->product_name ?? '')));
            $pc = strtoupper(trim((string) ($item->product_code ?? '')));

            if (! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown) && count($item->display_size_breakdown) > 1) {
                $itemQty = max(1, (int) ($item->quantity ?? 1));
                foreach ($item->display_size_breakdown as $sub) {
                    $w = (int) ($sub['width_cm'] ?? 0);
                    $h = (int) ($sub['height_cm'] ?? 0);
                    $subUploaded = (int) ($sub['uploaded_quantity'] ?? 0);
                    if ($subUploaded <= 0 && ! empty($sub['uploaded_images']) && is_array($sub['uploaded_images'])) {
                        $subUploaded = count($sub['uploaded_images']);
                    }
                    $subIncluded = (int) ($sub['included_total'] ?? $sub['included_quantity'] ?? $sub['quantity'] ?? 1);
                    $subExtra = (int) ($sub['extra_quantity'] ?? 0);
                    $qty = max(
                        $subUploaded * $itemQty,
                        ($subIncluded * $itemQty) + $subExtra,
                        $subUploaded,
                        $subIncluded
                    );
                    $mat = $this->resolveStandeeMaterial($w, $h, $pn, $pc);
                    if ($mat && $qty > 0) {
                        $this->accumulateStandeeDemand($standeeDemands, $mat, $qty, $item, "{$w}x{$h}");
                    }
                }
            } else {
                $w = (int) ($item->width_cm ?? 0);
                $h = (int) ($item->height_cm ?? 0);
                if (($w <= 0 || $h <= 0) && ! empty($item->display_size_breakdown) && is_array($item->display_size_breakdown)) {
                    $firstSub = reset($item->display_size_breakdown);
                    $w = (int) ($firstSub['width_cm'] ?? 0);
                    $h = (int) ($firstSub['height_cm'] ?? 0);
                }
                $qty = self::calculateActualPhotoCount($item);
                $mat = $this->resolveStandeeMaterial($w, $h, $pn, $pc);
                if ($mat && $qty > 0) {
                    $dim1 = $w > 0 && $h > 0 ? min($w, $h) : 0;
                    $dim2 = $w > 0 && $h > 0 ? max($w, $h) : 0;
                    $sizeStr = ($dim1 > 0 && $dim2 > 0) ? "{$dim1}x{$dim2}" : "{$w}x{$h}";
                    $this->accumulateStandeeDemand($standeeDemands, $mat, $qty, $item, $sizeStr);
                }
            }
        }

        return $standeeDemands;
    }

    private function accumulateStandeeDemand(array &$standeeDemands, Material $mat, int $qty, OrderItem $item, string $size): void
    {
        if (! isset($standeeDemands[$mat->id])) {
            $standeeDemands[$mat->id] = [
                'material' => $mat,
                'quantity' => 0,
                'details' => [
                    'material_code' => $mat->code,
                    'material_name' => $mat->name,
                    'lines' => [],
                ],
            ];
        }
        $standeeDemands[$mat->id]['quantity'] += $qty;
        $standeeDemands[$mat->id]['details']['lines'][] = [
            'item_id' => $item->id,
            'product' => $item->product_name,
            'size' => $size,
            'quantity' => $qty,
        ];
    }

    /**
     * T?m v?t t? Standee (nh?m 'std') theo k?ch th??c 60x160 ho?c 80x180
     */
    public function resolveStandeeMaterial(int $w, int $h, string $pn = '', string $pc = ''): ?Material
    {
        if ($w <= 0 || $h <= 0) {
            $text = "{$pn} {$pc}";
            if (preg_match('/(\d{2,3})\s*[xX*]\s*(\d{2,3})/', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            } elseif (preg_match('/(?:STD|STANDEE)\s*(\d{2})(\d{3})/i', $text, $m)) {
                $w = (int) $m[1];
                $h = (int) $m[2];
            }
        }

        if ($w <= 0 || $h <= 0) {
            return null;
        }

        $dim1 = min($w, $h);
        $dim2 = max($w, $h);

        $materials = Material::where('category', 'std')->where('status', 'active')->get();
        foreach ($materials as $m) {
            $clean = strtoupper(preg_replace('/[^0-9X]/i', '', $m->code.' '.$m->name));
            if (str_contains($clean, "{$dim1}X{$dim2}") || str_contains($clean, "{$dim2}X{$dim1}")) {
                return $m;
            }
        }

        foreach ($materials as $m) {
            $str = strtoupper($m->code.' '.$m->name);
            if (preg_match("/\b{$dim1}\b/", $str)) {
                return $m;
            }
        }

        return null;
    }
}
