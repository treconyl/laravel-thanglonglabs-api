<?php

namespace App\Jobs;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * `POST {accountant}/api/order-cancel` (contract: docs/handover/accountant-order-cancel.md).
 * Retries on non-2xx or `status:false` (423 period lock, 500); stops on 2xx + `status:true`.
 * `needs_credit_note` / `needs_manual_review` (nothing changed in the books) and a 423 raise a
 * staff alert in `system_alerts`, because only an accountant can fix them by hand.
 */
class CancelAccountantOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const ALERT_SOURCE = 'ACCOUNTANT_CANCEL';

    /** Same budget as CreateAccountantInvoiceJob (~23.5 min). */
    public int $tries = 8;

    /** @var array<int, int> */
    public array $backoff = [30, 60, 120, 300, 300, 300, 300];

    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        if (! config('services.accountant_sync.enabled', false)) {
            return;
        }

        $order = Order::query()->find($this->orderId);
        if (! $order || $order->status !== Order::STATUS_CANCELLED) {
            return; // restored before the job ran: nothing to cancel
        }

        $endpoint = $this->resolveEndpoint();
        if ($endpoint === '') {
            Log::error('[AccountantCancel] Endpoint not configured.', ['order_code' => $order->code]);

            return;
        }

        $response = Http::timeout(15)
            ->withHeaders([(string) config('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN') => (string) config('services.accountant_sync.token')])
            ->acceptJson()
            ->post($endpoint, array_filter([
                'order' => ['code' => $order->code],
                'reason' => mb_substr(trim((string) $order->cancel_reason), 0, 500) ?: null,
            ]));

        $body = (array) $response->json();
        $action = (string) data_get($body, 'result.action', '');

        if ($response->successful() && ($body['status'] ?? false)) {
            if (in_array($action, ['needs_credit_note', 'needs_manual_review'], true)) {
                $this->alert($order, (string) ($body['message'] ?? $action));
            }
            Log::info('[AccountantCancel] Done.', ['order_code' => $order->code, 'action' => $action]);

            return;
        }

        if ($response->status() === 423) {
            $this->alert($order, (string) ($body['message'] ?? 'Kỳ kế toán đã khoá.'));
        }

        // Throwing (not release()) lets the worker apply $backoff and call failed() after the last try.
        throw new RuntimeException("[AccountantCancel] {$order->code}: HTTP {$response->status()} ".json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    public function failed(\Throwable $exception): void
    {
        Log::channel('important')->error('[AccountantCancel] Out of retries: SO/HD of a cancelled order may still be live in the accountant.', [
            'order_id' => $this->orderId,
            'error' => $exception->getMessage(),
        ]);
    }

    private function alert(Order $order, string $message): void
    {
        Log::warning('[AccountantCancel] Needs an accountant.', ['order_code' => $order->code, 'message' => $message]);

        DB::table('system_alerts')->updateOrInsert(
            ['source' => self::ALERT_SOURCE, 'order_code' => $order->code, 'status' => 'pending'],
            [
                'severity' => 'warning',
                'customer_name' => $order->shop_name ?: $order->customer_name,
                'title' => 'Đơn đã huỷ nhưng chứng từ kế toán cần xử lý tay',
                'message' => $message,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ],
        );
    }

    /** `ACCOUNTANT_CANCEL_ENDPOINT`, else derived from the SO endpoint (/order-sync → /order-cancel). */
    private function resolveEndpoint(): string
    {
        $endpoint = trim((string) config('services.accountant_sync.cancel_endpoint'));
        if ($endpoint !== '') {
            return $endpoint;
        }

        $syncEndpoint = trim((string) config('services.accountant_sync.endpoint'));

        return str_contains($syncEndpoint, '/order-sync') ? str_replace('/order-sync', '/order-cancel', $syncEndpoint) : '';
    }
}
