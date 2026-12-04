<?php

namespace App\Jobs\Order;

use App\Models\DeviceToken;
use App\Models\Order;
use App\Models\User;
use App\Services\Push\FcmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Gửi push "có đơn mới" cho NHÂN VIÊN khi khách đặt đơn.
 *
 * App RN là app nội bộ nhân viên (không có màn đơn cho khách) nên chỉ báo cho
 * user is_staff có đăng ký device token, trừ chính người tạo đơn — khỏi tự báo mình.
 * Shipper vốn không đăng ký được device token (middleware ForbidShipper) nên
 * tự nhiên không nằm trong danh sách nhận.
 *
 * No-op nếu chưa cấu hình FCM hoặc không nhân viên nào có device token.
 */
class SendOrderPushJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 30;

    public function __construct(protected int $orderId)
    {
        $this->afterCommit = true;
    }

    public function handle(FcmService $fcm): void
    {
        if (! $fcm->isConfigured()) {
            return;
        }

        $order = Order::with('user:id,name')->find($this->orderId);
        if (! $order) {
            return;
        }

        $tokens = DeviceToken::whereHas('user', fn ($q) => $q->where('is_staff', User::IS_STAFF))
            ->where('user_id', '!=', (int) $order->user_id)
            ->pluck('token')
            ->all();

        if (empty($tokens)) {
            return;
        }

        $customer = $order->customer_name ?: ($order->user->name ?? 'Khách hàng');
        $amount = number_format((int) $order->total_amount, 0, ',', '.').'đ';
        $title = $order->rush ? 'Đơn hàng mới · GẤP' : 'Đơn hàng mới';

        $fcm->sendToTokens(
            $tokens,
            $title,
            "#{$order->code} · {$customer} · {$amount}",
            [
                'type' => 'new_order',
                'order_id' => (string) $order->id,
                'order_code' => (string) $order->code,
            ],
            config('services.fcm.android_order_channel_id', 'orders'),
        );
    }
}
