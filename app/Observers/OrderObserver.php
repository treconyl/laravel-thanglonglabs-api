<?php

namespace App\Observers;

use App\Events\Order\OrderStatusChanged;
use App\Jobs\Order\SendOrderPushJob;
use App\Models\Order;
use App\Models\User;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Support\Facades\DB;

class OrderObserver
{
    /**
     * Cờ tạm: bỏ qua ĐÚNG phần thông báo "đơn mới" gửi cho khách.
     *
     * Bật khi admin tạo đơn hộ khách — khách không được nhận notification trong
     * app / push cho đơn mà chính họ không bấm tạo. Mọi việc khác của
     * observer (tăng version cache thống kê, event đổi trạng thái, sync kế toán ở
     * updated()) VẪN CHẠY: đơn admin tạo là đơn thật.
     *
     * Dùng cờ tĩnh phạm vi closure thay cho `Order::withoutEvents()`: tắt event là
     * tắt luôn MỌI side-effect, không chỉ thông báo.
     */
    private static bool $skipCustomerNotifications = false;

    public function __construct(protected UserNotificationService $notifications) {}

    /**
     * Chạy $callback với phần thông báo "đơn mới" cho khách bị tắt.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function withoutCustomerNotifications(callable $callback): mixed
    {
        $previous = self::$skipCustomerNotifications;
        self::$skipCustomerNotifications = true;

        try {
            return $callback();
        } finally {
            self::$skipCustomerNotifications = $previous;
        }
    }

    /**
     * Cờ tạm: bỏ qua ĐÚNG phần thông báo "đơn đổi trạng thái" gửi cho khách.
     *
     * Bật khi một thao tác đẩy đơn qua NHIỀU trạng thái liên tiếp (xem
     * ProductionStatusSync::walkTo) — khách chỉ cần biết mốc cuối, không cần hai
     * push cách nhau vài phần nghìn giây. Event OrderStatusChanged và sync kế
     * toán VẪN CHẠY đủ mọi bước.
     */
    private static bool $skipStatusNotifications = false;

    /**
     * Chạy $callback với phần thông báo đổi trạng thái cho khách bị tắt.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function withoutStatusNotifications(callable $callback): mixed
    {
        $previous = self::$skipStatusNotifications;
        self::$skipStatusNotifications = true;

        try {
            return $callback();
        } finally {
            self::$skipStatusNotifications = $previous;
        }
    }

    public function created(Order $order): void
    {
        cache()->forever('admin_overview_stats_version', (int) cache()->get('admin_overview_stats_version', 1) + 1);

        // Đơn được tách ra từ đơn cha không cần gửi thông báo "đơn mới tạo".
        if ($order->parent_order_id !== null) {
            return;
        }

        // Admin tạo đơn hộ khách → im lặng. Phải chốt cờ NGAY tại đây chứ không
        // đọc trong afterCommit: callback dưới chỉ chạy lúc commit, khi đó closure
        // withoutCustomerNotifications() đã trả cờ về giá trị cũ.
        if (self::$skipCustomerNotifications) {
            return;
        }

        DB::afterCommit(function () use ($order) {
            $freshOrder = $order->fresh(['user']);
            if (! $freshOrder || ! $freshOrder->user) {
                return;
            }

            $this->notifications->orderCreated($freshOrder);

            // Đổ chuông cho nhân viên biết có đơn mới về (notification DB ở trên
            // chỉ hiện khi mở app, không đánh động máy).
            SendOrderPushJob::dispatch($freshOrder->id);
        });
    }

    public function updated(Order $order): void
    {
        $statusChanged = $order->wasChanged('status');
        // The admin overview paid/unpaid KPIs read `payment_confirmed`, so flipping it busts the cache too.
        $paymentChanged = $order->wasChanged('payment_confirmed');
        $deliveryChanged = $order->wasChanged('delivery_user_id');

        if (! $statusChanged && ! $paymentChanged && ! $deliveryChanged) {
            return;
        }

        cache()->forever('admin_overview_stats_version', (int) cache()->get('admin_overview_stats_version', 1) + 1);

        if (! $statusChanged && ! $deliveryChanged) {
            return;
        }

        $previousStatus = $order->getOriginal('status');
        $deliveryUserId = $order->delivery_user_id;

        // Chốt cờ NGAY tại đây, cùng lý do như created(): callback dưới chỉ chạy
        // lúc commit, khi đó withoutStatusNotifications() đã trả cờ về cũ.
        $skipStatusNotification = self::$skipStatusNotifications;

        // NGUỒN DUY NHẤT bắn OrderStatusChanged. Mọi đường đổi trạng thái đều
        // qua Eloquent save() nên đều chạy vào đây: admin setStatus/advanceStatus,
        // maybeAdvanceToChecked() tự động khi đủ In ấn + CNC, shipper xác nhận giao.
        //
        // Trước 2026-07-28 event chỉ được dispatch TAY đúng 1 chỗ (lúc giao xong)
        // nên listener SyncCheckedOrder gần như không chạy → 104 đơn đã qua CHECKED
        // mà kế toán không có hoá đơn. Đừng bỏ chỗ này để quay lại dispatch tay.
        //
        // Tách khỏi block afterCommit bên dưới vì block đó return sớm khi đơn
        // không có `user` — sync kế toán không được phụ thuộc điều kiện đó.
        if ($statusChanged) {
            DB::afterCommit(function () use ($order, $previousStatus) {
                $freshOrder = $order->fresh();
                if (! $freshOrder) {
                    return;
                }

                OrderStatusChanged::dispatch(
                    $freshOrder,
                    (string) $previousStatus,
                    (string) $freshOrder->status
                );
            });
        }

        DB::afterCommit(function () use ($order, $statusChanged, $deliveryChanged, $previousStatus, $deliveryUserId, $skipStatusNotification) {
            $freshOrder = $order->fresh(['user']);
            if (! $freshOrder || ! $freshOrder->user) {
                return;
            }

            if ($statusChanged && ! $skipStatusNotification) {
                $this->notifications->orderStatusChanged($freshOrder, (string) $freshOrder->status, $previousStatus);
            }

            if ($deliveryChanged && $deliveryUserId) {
                $deliveryUser = User::query()->find($deliveryUserId);
                if ($deliveryUser) {
                    $this->notifications->deliveryAssigned($freshOrder, $deliveryUser);
                }
            }
        });
    }
}
