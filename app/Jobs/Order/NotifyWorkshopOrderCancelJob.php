<?php

namespace App\Jobs\Order;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Customer cancelled an order the workshop/AI machine already has (`ai_dispatched_at` set):
 * `POST {services.workshop.url}/api/order-cancel-notice` mode `confirm_cancel`, the same call
 * the sidebar `confirm-cancel` makes (machine renames the folders to "HỦY ĐƠN").
 * Staff are alerted by the caller, so a machine that is off or unconfigured is stopped by hand.
 */
class NotifyWorkshopOrderCancelJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [30, 120];

    public function __construct(public int $orderId, public string $customerName) {}

    public function handle(): void
    {
        $order = Order::query()->find($this->orderId);
        if (! $order || $order->status !== Order::STATUS_CANCELLED) {
            return; // restored before the job ran
        }

        $baseUrl = rtrim((string) config('services.workshop.url'), '/');
        if ($baseUrl === '') {
            Log::warning('[WorkshopCancel] WORKSHOP_URL empty: machine not told, staff alert only.', ['order_code' => $order->code]);

            return;
        }

        $response = Http::timeout(12)
            ->withHeaders(['X-API-Key' => (string) config('services.image_composer.api_key', '')])
            ->acceptJson()
            ->post($baseUrl.'/api/order-cancel-notice', [
                'order_code' => $order->code,
                'customer_name' => $this->customerName,
                'created_at' => $order->created_at?->toIso8601String(),
                'reason' => 'Khách hàng hủy đơn trên web',
                'mode' => 'confirm_cancel',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException("[WorkshopCancel] {$order->code}: HTTP {$response->status()}");
        }

        $body = (array) $response->json();
        // Same keys the sidebar `confirm-cancel` reads: laid out on the machine and not cancelled there.
        if (! empty($body['in_ghep_khung']) && empty($body['cancelled'])) {
            Log::warning('[WorkshopCancel] Machine already laid the order out.', ['order_code' => $order->code]);
            DB::table('system_alerts')->insert([
                'source' => 'ORDER_CANCEL',
                'order_code' => $order->code,
                'customer_name' => $this->customerName,
                'severity' => 'critical',
                'title' => "MÁY ĐÃ IN ĐƠN #{$order->code} ĐÃ HỦY: kiểm tra tay",
                'message' => "Khách đã hủy đơn #{$order->code} nhưng máy xưởng báo đơn đã vào ghép khung và chưa hủy được. Bộ phận In và Sản xuất kiểm tra tay, dừng đơn này!",
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        Log::info('[WorkshopCancel] Done.', ['order_code' => $order->code, 'body' => $body]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::channel('important')->error('[WorkshopCancel] Out of retries: the workshop may still print a cancelled order.', [
            'order_id' => $this->orderId,
            'error' => $exception->getMessage(),
        ]);
    }
}
