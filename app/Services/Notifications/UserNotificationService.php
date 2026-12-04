<?php

namespace App\Services\Notifications;

use App\Models\Order;
use App\Models\OrderDeliveryProof;
use App\Models\OrderItemPhoto;
use App\Models\User;
use App\Notifications\UserDatabaseNotification;

class UserNotificationService
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function notify(User $user, string $title, string $message, string $type, array $meta = []): void
    {
        $user->notify(new UserDatabaseNotification($title, $message, $type, $meta));
    }

    public function orderCreated(Order $order): void
    {
        $totalImages = $this->countOrderImages($order);

        $title = "Đơn #{$order->code} đã được tạo";
        $message = $order->payment_confirmed
            ? "Đã nhận {$totalImages} ảnh. Đơn đã được thanh toán và AI đang xử lý."
            : "Đã nhận {$totalImages} ảnh. Đơn đã được tạo, vui lòng thanh toán.";

        $this->notify(
            $order->user,
            $title,
            $message,
            'order_created',
            $this->orderMeta($order, ['total_images' => $totalImages])
        );
    }

    public function orderStatusChanged(Order $order, string $newStatus, ?string $previousStatus = null): void
    {
        // Chỉ bắn thông báo ở các mốc khách quan tâm. `printing` / `printed` là
        // việc nội bộ của xưởng nên cố tình BỎ QUA (thêm vào đây là khách nhận
        // thêm 2 push mỗi đơn). Tiêu đề lấy nhãn từ `Order::statusMeta()`.
        if (! in_array($newStatus, [
            Order::STATUS_IN_PRODUCTION,
            Order::STATUS_PRODUCED,
            Order::STATUS_DELIVERING,
            Order::STATUS_DELIVERED,
            Order::STATUS_CANCELLED,
        ], true)) {
            return;
        }

        $reason = $order->cancel_reason ?: $order->failReasonFor(false) ?: 'Không rõ';
        $proofsCount = $newStatus === Order::STATUS_DELIVERED
            ? $this->countDeliveryProofs($order)
            : 0;
        $carrier = trim((string) $order->delivery_carrier);

        // Giao không kèm ảnh (ảnh tuỳ chọn từ 22/10/2026): đừng báo khách "Bằng chứng: 0" —
        // báo nhà xe đã gửi nếu có, không thì câu trơn.
        $message = match (true) {
            $newStatus === Order::STATUS_IN_PRODUCTION => "Đơn #{$order->code} đã in xong, chuẩn bị sản xuất.",
            $newStatus === Order::STATUS_PRODUCED => "Đơn #{$order->code} đã hoàn thiện và đóng gói, chờ bàn giao cho shipper.",
            $newStatus === Order::STATUS_DELIVERING => "Đơn #{$order->code} đang được giao đến bạn.",
            $newStatus === Order::STATUS_CANCELLED => "Đơn #{$order->code} đã hủy: {$reason}.",
            $proofsCount > 0 => "Đơn #{$order->code} đã giao thành công. Bằng chứng: {$proofsCount}.",
            $carrier !== '' => "Đơn #{$order->code} đã giao thành công qua nhà xe: {$carrier}.",
            default => "Đơn #{$order->code} đã giao thành công.",
        };
        $title = "Đơn #{$order->code}: ".Order::statusLabel($newStatus);

        $meta = $this->orderMeta($order, [
            'status' => $newStatus,
            'previous_status' => $previousStatus,
            'proofs_count' => $proofsCount,
        ]);

        $this->notify($order->user, $title, $message, 'order_status', $meta);
    }

    public function orderImagesMissing(Order $order, int $missingGroups): void
    {
        if ($missingGroups <= 0) {
            return;
        }

        $title = "Đơn #{$order->code} thiếu ảnh";
        $message = "Đơn #{$order->code} còn thiếu ảnh ở {$missingGroups} nhóm.";

        $this->notify(
            $order->user,
            $title,
            $message,
            'order_images_missing',
            $this->orderMeta($order, ['missing_groups' => $missingGroups])
        );
    }

    public function orderImagesComplete(Order $order, int $totalImages): void
    {
        $title = "Đơn #{$order->code} đã đủ ảnh";
        $message = "Đơn #{$order->code} đã nhận đủ ảnh.";

        $this->notify(
            $order->user,
            $title,
            $message,
            'order_images_complete',
            $this->orderMeta($order, ['total_images' => $totalImages])
        );
    }

    public function deliveryAssigned(Order $order, User $deliveryUser): void
    {
        $title = "Bạn đã nhận đơn giao #{$order->code}";
        $message = 'Vui lòng bắt đầu giao khi sẵn sàng.';

        $this->notify(
            $deliveryUser,
            $title,
            $message,
            'delivery_assigned',
            $this->orderMeta($order, ['delivery_user_id' => $deliveryUser->id])
        );
    }

    /**
     * @param  array<int, string>  $fields
     */
    public function accountUpdated(User $user, array $fields): void
    {
        $title = 'Thông tin tài khoản đã cập nhật';
        $message = 'Thông tin tài khoản của bạn vừa được cập nhật.';

        $this->notify($user, $title, $message, 'account_updated', [
            'fields' => $fields,
        ]);
    }

    public function passwordChanged(User $user): void
    {
        $title = 'Mật khẩu đã thay đổi';
        $message = 'Mật khẩu của bạn vừa được thay đổi.';

        $this->notify($user, $title, $message, 'password_changed');
    }

    public function login(User $user, string $ip, string $userAgent): void
    {
        $cleanAgent = trim($userAgent);
        if ($cleanAgent === '') {
            $cleanAgent = 'Thiết bị không xác định';
        }

        if (mb_strlen($cleanAgent) > 120) {
            $cleanAgent = mb_substr($cleanAgent, 0, 120).'…';
        }

        $title = 'Đăng nhập mới';
        $message = 'Đăng nhập từ '.($ip ?: 'IP không xác định')." ({$cleanAgent}).";

        $this->notify($user, $title, $message, 'login', [
            'ip' => $ip,
            'user_agent' => $userAgent,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function orderMeta(Order $order, array $extra = []): array
    {
        return array_merge([
            'order_id' => $order->id,
            'order_code' => $order->code,
            'status' => $order->status,
            'payment_confirmed' => (bool) $order->payment_confirmed,
            'total_amount' => $order->total_amount,
        ], $extra);
    }

    private function countOrderImages(Order $order): int
    {
        return OrderItemPhoto::query()
            ->whereHas('item', function ($query) use ($order) {
                $query->where('order_id', $order->id);
            })
            ->count();
    }

    private function countDeliveryProofs(Order $order): int
    {
        return OrderDeliveryProof::query()
            ->where('order_id', $order->id)
            ->count();
    }
}
