<?php

namespace App\Services\Order;

use App\Models\CustomerFrameCombo;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * So khớp MỘT dòng "Bộ khung tự chọn" (BKTC) với các combo riêng của khách.
 *
 * Chế độ:
 *  - strict: khớp tuyệt đối chữ ký (mã khung + số ảnh trùng khít 100%).
 *  - flexible:
 *      * Đủ hoặc thừa số lượng: áp giá combo + ảnh thừa tính tiền phát sinh website.
 *      * Thiếu số lượng: nếu giá lẻ website > giá combo thì bảo lưu giá combo;
 *                        nếu giá lẻ website <= giá combo thì tính theo giá lẻ bình thường.
 */
class FrameComboMatcher
{
    /**
     * @var array<int, Collection<int, CustomerFrameCombo>>
     */
    private array $combosByUser = [];

    /**
     * Tìm combo khớp (backward compatible).
     *
     * @param  User  $customer
     * @param  array<int, int>  $photoCountsByProduct
     */
    public function match(User $customer, array $photoCountsByProduct): ?CustomerFrameCombo
    {
        return $this->findMatch($customer, $photoCountsByProduct)?->combo;
    }

    /**
     * Tìm kết quả so khớp chi tiết cho một dòng BKTC.
     *
     * @param  User  $customer
     * @param  array<int, int>  $photoCountsByProduct  [product_id => uploaded_quantity]
     * @param  int  $normalRetailTotal  tổng giá bán lẻ BKTC thông thường của dòng này
     * @param  int  $packageQuantity   số lượng bộ của dòng này
     */
    public function findMatch(
        User $customer,
        array $photoCountsByProduct,
        int $normalRetailTotal = 0,
        int $packageQuantity = 1
    ): ?FrameComboMatch {
        $packageQuantity = max(1, $packageQuantity);
        $combos = $this->combosFor($customer);

        if ($combos->isEmpty()) {
            return null;
        }

        $signature = CustomerFrameCombo::buildSignature($photoCountsByProduct);

        // 1. Khớp chính xác 100% chữ ký (ưu tiên hàng đầu)
        if ($signature !== '') {
            $exactCombo = $combos->first(static fn (CustomerFrameCombo $combo): bool => $combo->signature() === $signature);
            if ($exactCombo) {
                return new FrameComboMatch($exactCombo, FrameComboMatch::TYPE_EXACT);
            }
        }

        // Lọc các mã sản phẩm có ảnh upload thật
        $lineProductIds = collect($photoCountsByProduct)
            ->filter(static fn ($qty, $pid): bool => (int) $pid > 0 && (int) $qty > 0)
            ->keys()
            ->map(static fn ($id): int => (int) $id)
            ->sort()
            ->values()
            ->all();

        if (empty($lineProductIds)) {
            return null;
        }

        // 2. Xét các combo linh hoạt (flexible)
        foreach ($combos as $combo) {
            if (! $combo->isFlexible()) {
                continue;
            }

            // Tập mã khung của combo phải trùng khớp hoàn toàn với tập mã khung trong dòng đơn
            $comboProductIds = $combo->items
                ->pluck('product_id')
                ->map(static fn ($id): int => (int) $id)
                ->sort()
                ->values()
                ->all();

            if ($comboProductIds !== $lineProductIds) {
                continue;
            }

            $isSurplusCandidate = true;
            $totalSurplus = 0;
            $totalShortage = 0;
            $surplusByProduct = [];

            foreach ($combo->items as $item) {
                $pid = (int) $item->product_id;
                $requiredPerSet = (int) $item->quantity;
                $requiredTotal = $requiredPerSet * $packageQuantity;
                $uploaded = (int) ($photoCountsByProduct[$pid] ?? 0);

                if ($uploaded < $requiredTotal) {
                    $isSurplusCandidate = false;
                    $totalShortage += ($requiredTotal - $uploaded);
                } else {
                    $surplus = $uploaded - $requiredTotal;
                    $totalSurplus += $surplus;
                    $surplusByProduct[$pid] = $surplus;
                }
            }

            // Nhánh A: Đủ hoặc Thừa (Mọi cỡ đều >= combo)
            if ($isSurplusCandidate) {
                if (! $combo->allow_surplus && $totalSurplus > 0) {
                    continue;
                }
                if ($combo->max_surplus !== null && $totalSurplus > (int) $combo->max_surplus) {
                    continue;
                }

                return new FrameComboMatch(
                    combo: $combo,
                    type: $totalSurplus > 0 ? FrameComboMatch::TYPE_SURPLUS : FrameComboMatch::TYPE_EXACT,
                    surplusByProduct: $surplusByProduct,
                );
            }

            // Nhánh B: Thiếu số lượng (Ít nhất 1 cỡ < combo)
            if (! $combo->allow_shortage) {
                continue;
            }
            if ($combo->max_shortage !== null && $totalShortage > (int) $combo->max_shortage) {
                continue;
            }

            // Quy tắc: Nếu tính giá bán lẻ cao hơn giá combo thì để nguyên giá là giá combo.
            // Khi nào cộng giá các cỡ lại mà thấp hơn giá combo thì mới tính là BKTC bình thường.
            $comboTotal = (int) $combo->price * $packageQuantity;
            if ($normalRetailTotal > $comboTotal) {
                return new FrameComboMatch(
                    combo: $combo,
                    type: FrameComboMatch::TYPE_SHORTAGE,
                );
            }
        }

        return null;
    }

    /**
     * @return Collection<int, CustomerFrameCombo>
     */
    private function combosFor(User $customer): Collection
    {
        $userId = (int) $customer->id;

        if (! isset($this->combosByUser[$userId])) {
            $this->combosByUser[$userId] = CustomerFrameCombo::query()
                ->where('user_id', $userId)
                ->where('is_active', true)
                ->with('items')
                ->has('items')
                ->orderBy('id')
                ->get();
        }

        return $this->combosByUser[$userId];
    }
}