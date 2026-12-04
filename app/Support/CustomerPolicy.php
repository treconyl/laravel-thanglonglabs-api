<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * CHÍNH SÁCH KHÁCH HÀNG — điểm đọc DUY NHẤT (khách chốt 13/09/2026).
 *
 * Giai đoạn này chỉ có hai chính sách:
 *  1. Điều chỉnh giá `price_adjustment` (%): giá khách = giá web × (100 + %) / 100.
 *     Bảng giá gốc KHÔNG đổi; 0% = đúng giá web.
 *  2. Thanh toán trước khi sản xuất `payment_before_production`: đơn mới giữ ở "Nhận in"
 *     cho tới khi nhân viên bấm "Đã nhận tiền" (`OrderPaymentConfirmationService`).
 *
 * Chính sách thuộc TÀI KHOẢN CHỦ cửa hàng. Nhân viên (tài khoản phụ) đặt đơn hộ shop thì
 * dùng chính sách của chủ — cùng quy tắc với chiết khấu và combo
 * (`OrderCreationService::create()` tính giá theo `$owner->parentAccount ?? $owner`).
 *
 * ⚠️ Đơn CHỈ đọc chính sách đúng MỘT lần, lúc tạo, rồi chép vào
 * `orders.price_adjustment_applied` / `orders.payment_required_before_production`. Mọi chỗ
 * tính lại tiền hay xét việc giữ đơn về sau PHẢI đọc bản chép trên đơn
 * (`Order::priceAdjustmentPercent()`, `Order::requiresPaymentConfirmation()`), KHÔNG đọc lại
 * ở đây — không thì đổi khách từ +20% về 0% là đơn cũ bị tính lại theo giá mới (quy tắc 4).
 *
 * Chính sách sau này (chiết khấu riêng, tăng theo nhóm hàng, đặt cọc, công nợ, duyệt trước
 * khi sản xuất, bảng giá riêng) thêm vào lớp này + cột snapshot tương ứng trên đơn.
 */
final class CustomerPolicy
{
    /** Trần % điều chỉnh giá — khớp luật validate ở `UpdateCustomerPolicyRequest`. */
    public const MAX_PRICE_ADJUSTMENT = 100;

    private function __construct(private readonly User $owner) {}

    /**
     * Chính sách áp cho `$user`: tài khoản phụ thì lấy của chủ cửa hàng.
     */
    public static function for(User $user): self
    {
        if ($user->parent_user_id === null) {
            return new self($user);
        }

        return new self($user->parentAccount ?? $user);
    }

    /** Tài khoản đang GIỮ chính sách (chủ cửa hàng). */
    public function owner(): User
    {
        return $this->owner;
    }

    public function priceAdjustmentPercent(): float
    {
        return self::normalizePercent($this->owner->price_adjustment);
    }

    public function paymentBeforeProduction(): bool
    {
        return (bool) $this->owner->payment_before_production;
    }

    /**
     * Khách hàng được bật trạng thái "Cho nợ" (allow_debt = true) kèm hạn mức > 0.
     * Mặc định allow_debt = false là "Không giới hạn" (gửi đơn thoải mái).
     */
    public function allowsDebt(): bool
    {
        return (bool) $this->owner->allow_debt && $this->debtLimit() > 0;
    }

    public function debtLimit(): int
    {
        $limit = $this->owner->debt_limit;
        if (! is_numeric($limit)) {
            return 0;
        }

        return max(0, (int) round((float) $limit));
    }

    /**
     * Tổng công nợ thực tế của cửa hàng (gộp cả tài khoản chủ và nhân viên phụ):
     *  = Số dư chốt Sổ Kế Toán (`closing_balance`)
     *  + Tổng các đơn đang xử lý trên Web chưa phát hành Hoá đơn sang Kế toán (`accountant_invoiced_at IS NULL`).
     *
     * Đơn đã `payment_confirmed` (đã nhận tiền) không bao giờ tính là nợ, ở cả hai nhánh.
     * Nếu tạm thời không kết nối được sang Kế toán thì fallback về tổng đơn chưa huỷ, chưa nhận tiền trên Web.
     */
    public function currentOutstandingDebt(?int $excludeOrderId = null): int
    {
        $ownerId = (int) $this->owner->id;
        if ($ownerId <= 0) {
            return 0;
        }

        $accountantBalance = $this->fetchAccountantClosingBalance();
        if ($accountantBalance !== null) {
            $pendingQuery = DB::table('orders')
                ->join('users as debt_owners', 'debt_owners.id', '=', 'orders.user_id')
                ->where('orders.payment_confirmed', false)
                ->whereNull('orders.accountant_invoiced_at')
                ->whereNotIn('orders.status', [
                    Order::STATUS_DELIVERED,
                    Order::STATUS_CANCELLED,
                ])
                ->where(function ($q) use ($ownerId) {
                    $q->where('debt_owners.id', $ownerId)
                        ->orWhere('debt_owners.parent_user_id', $ownerId);
                });

            if ($excludeOrderId !== null && $excludeOrderId > 0) {
                $pendingQuery->where('orders.id', '!=', $excludeOrderId);
            }

            return $accountantBalance + (int) $pendingQuery->sum('orders.total_amount');
        }

        $query = DB::table('orders')
            ->join('users as debt_owners', 'debt_owners.id', '=', 'orders.user_id')
            ->where('orders.payment_confirmed', false)
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->where(function ($q) use ($ownerId) {
                $q->where('debt_owners.id', $ownerId)
                    ->orWhere('debt_owners.parent_user_id', $ownerId);
            });

        if ($excludeOrderId !== null && $excludeOrderId > 0) {
            $query->where('orders.id', '!=', $excludeOrderId);
        }

        return (int) $query->sum('orders.total_amount');
    }

    /**
     * Đọc số dư công nợ thực tế (`closing_balance`) của khách bên Sổ Kế Toán.
     * - HTTP 200: trả về `closing_balance` (có thể âm nếu khách trả dư / ứng trước).
     * - HTTP 404: khách chưa phát sinh đối tượng bên Kế toán => công nợ kế toán = 0.
     * - Lỗi mạng / 5xx / thiếu cấu hình: trả về `null` để caller dùng phương án dự phòng.
     */
    private function fetchAccountantClosingBalance(): ?int
    {
        try {
            $token = trim((string) config('services.accountant_sync.token', ''));
            if ($token === '') {
                return null;
            }

            $partnerCode = trim((string) $this->owner->customer_code);
            if ($partnerCode === '') {
                $partnerCode = 'KH-'.$this->owner->id;
            }

            $orderSyncEndpoint = trim((string) config('services.accountant_sync.endpoint', ''));
            $statementUrl = ($orderSyncEndpoint !== '' && str_contains($orderSyncEndpoint, '/order-sync'))
                ? str_replace('/order-sync', '/partner-statement', $orderSyncEndpoint)
                : config('brand.accountant_url').'/api/partner-statement';

            $headerName = trim((string) config('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN'));
            if ($headerName === '') {
                $headerName = 'X-WORKSHOP-TOKEN';
            }

            $response = Http::withHeaders([
                'Accept' => 'application/json',
                $headerName => $token,
            ])
                ->timeout(4)
                ->get($statementUrl, [
                    'partner_code' => $partnerCode,
                    'date_from' => '2026-01-01',
                    'date_to' => now()->toDateString(),
                ]);

            if ($response->status() === 404) {
                return 0;
            }

            if ($response->successful()) {
                $closing = data_get($response->json(), 'result.totals.closing_balance');
                if (is_numeric($closing)) {
                    return (int) round((float) $closing);
                }
            }
        } catch (Throwable $e) {
            Log::warning('[CustomerPolicy] Không lấy được số dư công nợ từ Kế toán: '.$e->getMessage(), [
                'owner_id' => $this->owner->id,
                'customer_code' => $this->owner->customer_code,
            ]);
        }

        return null;
    }

    /**
     * Kiểm tra đơn mới có làm (công nợ cũ + đơn mới) vượt hạn mức cho nợ (debt_limit) hay không.
     * Nếu khách ở trạng thái "Không giới hạn" (allow_debt = false) thì luôn trả về false.
     */
    public function exceedsDebtLimit(int $newOrderAmount, ?int $excludeOrderId = null): bool
    {
        if (! $this->allowsDebt()) {
            return false;
        }

        $limit = $this->debtLimit();
        $currentDebt = $this->currentOutstandingDebt($excludeOrderId);

        return ($currentDebt + max(0, $newOrderAmount)) > $limit;
    }

    /**
     * % hợp lệ: kẹp về [0, MAX], làm tròn 2 chữ số — đúng độ chính xác của cột
     * `decimal(5,2)`. Giá trị hỏng (null, chuỗi rác) ⇒ 0, tức giá web: thà thu đúng giá web
     * còn hơn thu một con số không ai cấu hình.
     */
    public static function normalizePercent(mixed $value): float
    {
        if (! is_numeric($value)) {
            return 0.0;
        }

        return round(min(max((float) $value, 0.0), (float) self::MAX_PRICE_ADJUSTMENT), 2);
    }

    /**
     * Đơn giá sau điều chỉnh: số nguyên đồng, làm tròn NỬA LÊN.
     *
     * Tính bằng số nguyên (phần vạn) chứ không nhân float: `7.15` không biểu diễn đúng bằng
     * float nên `12345 × 1.0715` có thể ra `…,4999` thay vì `…,5` và làm tròn lệch 1đ so với
     * bản chép ở admin (`orderForm.ts::adjustPriceByPolicy`). Hai bên PHẢI ra cùng số — lệch
     * là màn tạo đơn hộ báo một giá còn đơn thu một giá.
     */
    public static function adjustPrice(int $amount, float $percent): int
    {
        $basisPoints = (int) round(self::normalizePercent($percent) * 100);

        if ($amount <= 0 || $basisPoints === 0) {
            return $amount;
        }

        return intdiv($amount * (10000 + $basisPoints) + 5000, 10000);
    }
}
