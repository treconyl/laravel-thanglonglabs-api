<?php

namespace App\Jobs\Order;

use App\Jobs\PrintOrderReceiptJob;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Điểm vào DUY NHẤT để bắt đầu xử lý AI cho đơn: compose ảnh + sinh artifacts nhận diện
 * + in phiếu. Được gọi từ 3 nguồn:
 *   - DispatchOrderCreationJobs: dispatch NGAY khi đơn được tạo (không chờ cửa sổ sửa đơn).
 *   - OrderConfirmationService: khách bấm "xác nhận xử lý ngay" trên web
 *     (`OrderController@confirmNow`, dispatchSync) hoặc admin xác nhận hộ.
 *   - OrderPaymentConfirmationService: nhân viên bấm "[ĐÃ NHẬN TIỀN]" cho đơn của khách thuộc
 *     diện thanh toán trước khi sản xuất (đi qua OrderConfirmationService, dispatchSync).
 *
 * Đơn còn chờ thanh toán (`Order::requiresPaymentConfirmation()`) thì KHÔNG claim được: job
 * hẹn giờ tới lượt chỉ ghi log rồi thôi, đơn nằm yên ở "Nhận in" chờ nhân viên.
 *
 * Chốt idempotent bằng UPDATE atomic trên cột ai_dispatched_at: chỉ nguồn ĐẦU TIÊN thắng,
 * nguồn còn lại no-op → không bao giờ chạy AI/in phiếu 2 lần.
 */
class StartOrderProcessingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public int $orderId
    ) {}

    public function handle(): void
    {
        // Atomic claim: chỉ thành công khi đơn còn `created`, CHƯA từng đẩy AI, và KHÔNG còn
        // bị giữ vì chờ thanh toán (chính sách "thanh toán trước khi sản xuất", 13/09/2026 —
        // cùng điều kiện với `Order::requiresPaymentConfirmation()`, viết thành SQL để chốt
        // trong CÙNG câu UPDATE với cờ `ai_dispatched_at`).
        $claimed = Order::query()
            ->where('id', $this->orderId)
            ->where('status', Order::STATUS_CREATED)
            ->whereNull('ai_dispatched_at')
            ->where(function ($query) {
                $query->where('payment_required_before_production', false)
                    ->orWhere('payment_confirmed', true);
            })
            ->update(['ai_dispatched_at' => now()]);

        if ($claimed === 0) {
            $heldForPayment = Order::query()
                ->where('id', $this->orderId)
                ->where('status', Order::STATUS_CREATED)
                ->whereNull('ai_dispatched_at')
                ->where('payment_required_before_production', true)
                ->where('payment_confirmed', false)
                ->exists();

            Log::info($heldForPayment
                ? '[StartOrderProcessing] Giữ lại: đơn chờ thanh toán trước khi sản xuất, chạy khi nhân viên bấm "Đã nhận tiền".'
                : '[StartOrderProcessing] Bỏ qua: đơn đã đẩy AI trước đó hoặc không còn ở trạng thái created.', [
                    'order_id' => $this->orderId,
                ]);

            return;
        }

        $order = Order::find($this->orderId);
        if (! $order) {
            return;
        }

        Log::info('[StartOrderProcessing] Bắt đầu xử lý AI cho đơn.', [
            'order_id' => $this->orderId,
            'order_code' => $order->code,
        ]);

        ComposeOrderImagesJob::dispatch($order);
        GenerateOrderRecognitionArtifactsJob::dispatch($order->id);
        PrintOrderReceiptJob::dispatch($order->id, 'order_created');
    }
}
