<?php

namespace App\Services\Order;

use App\Models\Address;
use App\Models\Order;
use App\Models\OrderDeliveryProof;
use App\Models\OrderStatusLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;

/**
 * Nút đỏ "Xác nhận giao" — shipper chốt đơn Quầy đã bàn giao (chốt 22/10/2026).
 *
 * Luồng: Quầy quét mã → `delivering` (+ gán shipper, không bắt buộc) → shipper bấm
 * "Xác nhận giao" → `delivered`. Ảnh giao hàng tuỳ chọn; nhà xe lấy từ mục Nhà xe trong
 * hồ sơ khách (`addresses.address_type = 'carrier'` của chủ shop) và chốt vào
 * `orders.delivery_carrier` để khách xem ở "Đơn hàng của bạn".
 *
 * Đi bằng `ProductionStatusSync::walkTo()` nên đơn chưa qua `delivering` vẫn ghi đủ log
 * và chứng từ HD vẫn sinh (HD chỉ chạy một lần nhờ `accountant_invoiced_at`). Proof,
 * nhà xe và `delivered_at` phải ghi TRƯỚC bước cuối: thông báo khách đếm số ảnh lúc đó.
 *
 * CỐ Ý không bọc `DB::transaction` (giống `setStatus`): `OrderObserver` bắn
 * `OrderStatusChanged` trong `afterCommit` và đọc `$order->fresh()->status`, nên gói cả
 * chuỗi bước vào một transaction thì MỌI event đều báo `delivered` — bước `delivering`
 * mất dấu với các listener.
 */
class ConfirmDeliveryService
{
    /** Các trạng thái được chốt giao từ nút này. */
    public const CONFIRMABLE_STATUSES = [
        Order::STATUS_IN_PRODUCTION,
        Order::STATUS_PRODUCED,
        Order::STATUS_DELIVERING,
    ];

    /**
     * Ảnh nhận một trong hai dạng: file gửi thẳng, hoặc URL đã tải qua `/upload` (cách
     * admin web làm — proxy Next.js chỉ chuyển JSON).
     *
     * @return array{ok: bool, code: int, message: string, order: Order}
     */
    public function confirm(Order $order, User $user, ?UploadedFile $image, ?string $url, ?string $note): array
    {
        if ($user->isShipper() && (int) $order->delivery_user_id !== (int) $user->id) {
            return $this->fail($order, 403, 'Đơn này không được giao cho bạn.');
        }

        if (! in_array($order->status, self::CONFIRMABLE_STATUSES, true)) {
            return $this->fail($order, 422, 'Đơn không ở trạng thái chờ giao, không xác nhận giao được.');
        }

        if ($order->requiresPaymentConfirmation()) {
            return $this->fail($order, 422, Order::PAYMENT_HOLD_MESSAGE);
        }

        $savedCarrierAddr = $this->resolveCustomerCarrierAddress($order);

        $proofUrl = $image
            ? '/storage/'.$image->store('delivery_proofs', 'public')
            : (trim((string) $url) !== '' ? trim((string) $url) : null);

        // Nếu nhân viên không gửi ảnh mới mà trong thông tin nhà xe của khách có sẵn ảnh nhà xe -> gán mặc định ảnh nhà xe có sẵn
        if ($proofUrl === null && $savedCarrierAddr !== null && trim((string) $savedCarrierAddr->image) !== '') {
            $proofUrl = trim((string) $savedCarrierAddr->image);
        }

        if ($proofUrl !== null) {
            OrderDeliveryProof::create([
                'order_id' => $order->id,
                'user_id' => $user->id,
                'url' => $proofUrl,
                'media_type' => 'image',
                'note' => $note,
            ]);
        }

        $now = now();
        $order->delivery_carrier = $this->resolveCustomerCarrier($order) ?? $order->delivery_carrier;
        $order->carrier_assigned_at = $now;
        $order->delivered_at = $now;

        if (! (new ProductionStatusSync)->walkTo($order, Order::STATUS_DELIVERED)) {
            $order->status = Order::STATUS_DELIVERED;
            $order->save();

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => Order::STATUS_DELIVERED,
                'user_id' => $user->id,
                'note' => Order::getStatusNote(Order::STATUS_DELIVERED),
            ]);
        }

        return [
            'ok' => true,
            'code' => 200,
            'message' => 'Đã xác nhận giao đơn #'.$order->code.'.',
            'order' => $order->refresh(),
        ];
    }

    /**
     * Dòng Nhà xe trong hồ sơ khách — tài khoản con dùng chung nhà xe của chủ shop.
     */
    public function resolveCustomerCarrier(Order $order): ?string
    {
        $addr = $this->resolveCustomerCarrierAddress($order);
        if (! $addr) {
            return null;
        }

        $line = trim((string) $addr->address_line);

        return $line === '' ? null : mb_substr($line, 0, 255);
    }

    public function resolveCustomerCarrierAddress(Order $order): ?Address
    {
        if (! $order->user_id) {
            return null;
        }

        $owner = User::query()->find($order->user_id);
        $ownerId = $owner?->parent_user_id ?: $order->user_id;

        return Address::query()
            ->where('user_id', $ownerId)
            ->where('address_type', 'carrier')
            ->orderByDesc('is_default')
            ->latest('updated_at')
            ->first();
    }

    /**
     * @return array{ok: bool, code: int, message: string, order: Order}
     */
    private function fail(Order $order, int $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'order' => $order];
    }
}
