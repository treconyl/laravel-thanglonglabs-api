<?php

namespace App\Jobs;

use App\Models\Order;
use App\Support\AccountantSyncMilestone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Báo phần mềm kế toán dựng Hoá đơn bán hàng (HD) khi đơn đã đóng gói xong
 * (`delivering` trở đi).
 *
 * CỐ Ý CHỈ BẮN TÍN HIỆU, không đẩy lại order + items: kế toán tự dựng HD từ
 * SO đã đồng bộ trước đó (khớp theo `doc_no` = mã đơn). Nhờ vậy kết quả
 * tách/gộp chứng từ bên kế toán không bị ghi đè, và logic giá không bị lặp lại
 * ở hai nơi.
 */
class CreateAccountantInvoiceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Cột chốt idempotent — có thể CHƯA tồn tại trên production (chưa migrate). */
    public const INVOICED_COLUMN = 'accountant_invoiced_at';

    /** Path của endpoint sync SO / tạo HD bên kế toán (dùng để suy ra endpoint dự phòng). */
    private const SYNC_PATH = '/order-sync';

    private const INVOICE_PATH = '/order-invoice';

    /**
     * Ngân sách thử lại ~23,5 phút: 8 lượt, tổng các bậc `$backoff` = 1.410 giây.
     *
     * Mức cũ (3 lượt / `[10, 30, 60]`, cộng `release(30)`) chỉ chịu được sự cố ~90
     * GIÂY — `failed_jobs` từng chứa 1.254 job này chết vì đúng lý do đó. Hết bậc thang
     * thì `failed()` bên dưới ghi lại MÃ ĐƠN để `orders:accountant-backlog` dựng lại,
     * chứ không nới vô hạn: job hỏng vĩnh viễn mà thử mãi là ngốn worker lúc vào vụ.
     */
    public int $tries = 8;

    /** @var array<int, int> */
    public array $backoff = [30, 60, 120, 300, 300, 300, 300];

    /**
     * Số lượt tối đa được phép tiêu vào việc CHỜ SO (lớp 2), tách khỏi `$tries`.
     *
     * Chờ bằng cả `$tries` (nếp cũ) nghĩa là đơn nhảy thẳng vào `delivering` sẽ đốt hết
     * ngân sách cho việc chờ, rồi lần POST THẬT chỉ còn đúng một lượt — tức là mọi thứ
     * vừa nới ở trên đều vô hiệu đúng ở ca hay hỏng nhất.
     */
    private const WAIT_FOR_SO_ATTEMPTS = 4;

    /**
     * Chỉ nhớ khi cột ĐÃ tồn tại. Kết quả `false` không được nhớ để queue worker
     * dài hơi tự nhận ra cột mới ngay sau khi production chạy migration.
     */
    private static bool $invoicedColumnExists = false;

    public function __construct(
        public int $orderId
    ) {}

    public function handle(): void
    {
        $enabled = config('services.accountant_sync.enabled', false);
        if (! $enabled) {
            Log::info('[AccountantInvoice] Disabled, skipping.', ['order_id' => $this->orderId]);

            return;
        }

        $order = Order::query()->find($this->orderId);
        if (! $order) {
            Log::warning('[AccountantInvoice] Order not found.', ['order_id' => $this->orderId]);

            return;
        }

        /**
         * Lớp 0: đơn con của một lần tách không có chứng từ riêng — HD phải dựng từ
         * SO của ĐƠN GỐC (SO đó đã bao trọn cả phần bị tách). Chuyển hướng thay vì
         * bỏ qua, để lô hàng vẫn được xuất hoá đơn khi đơn con giao trước đơn cha.
         * Bên kế toán còn chặn trùng lần nữa theo `related_so_id`.
         */
        $coveringOrderId = $order->accountantCoveredByOrderId();
        if ($coveringOrderId !== null && $coveringOrderId !== $order->id) {
            Log::info('[AccountantInvoice] Đơn con của một lần tách — chuyển tín hiệu HD về đơn gốc.', [
                'order_id' => $this->orderId,
                'order_code' => $order->code,
                'covered_by' => $coveringOrderId,
            ]);

            self::dispatch($coveringOrderId);

            return;
        }

        // Lớp 1: đơn phải vào "Đang in" (`printed`) trở đi (luật 18/11/2026, xem AccountantSyncMilestone).
        if (! AccountantSyncMilestone::readyForInvoice($order)) {
            Log::info('[AccountantInvoice] Order has not reached PRINTED (Đang in) yet, skipping.', [
                'order_id' => $this->orderId,
                'order_code' => $order->code,
                'status' => $order->status,
            ]);

            return;
        }

        // Lớp 2: chưa có SO bên kế toán thì không có gì để dựng HD.
        // Đơn nhảy thẳng vào delivering có thể chạy job này TRƯỚC khi
        // SyncOrderToAccountantJob kịp xong, nên chờ lại vài nhịp rồi mới bỏ.
        if ($order->accountant_synced_at === null) {
            if ($this->attempts() < self::WAIT_FOR_SO_ATTEMPTS) {
                Log::info('[AccountantInvoice] SO chưa đồng bộ, chờ rồi thử lại.', [
                    'order_id' => $this->orderId,
                    'attempt' => $this->attempts(),
                ]);

                $this->release($this->retryDelay());

                return;
            }

            // Bỏ cuộc ở đây là job KẾT THÚC BÌNH THƯỜNG: không dòng `failed_jobs`, không
            // gọi `failed()`. Không ghi ra kênh 60 ngày thì đơn biến mất khỏi mọi dấu
            // vết — đúng cách 7 đơn ngày 05/09 lọt lưới.
            Log::channel('important')->warning('[AccountantInvoice] SO vẫn chưa đồng bộ sau nhiều lần chờ, BỎ QUA — đơn sẽ KHÔNG tự có hoá đơn. Chạy `orders:accountant-backlog`.', [
                'order_id' => $this->orderId,
                'order_code' => $order->code,
                'waited_attempts' => $this->attempts(),
            ]);

            return;
        }

        // Lớp 3: đã báo kế toán rồi thì thôi (bên kế toán còn chặn trùng lần nữa).
        if ($this->alreadyInvoiced($order)) {
            Log::info('[AccountantInvoice] Already invoiced, skipping.', [
                'order_id' => $this->orderId,
                'invoiced_at' => $order->{self::INVOICED_COLUMN} ?? 'cache',
            ]);

            return;
        }

        $endpoint = $this->resolveEndpoint();
        $token = (string) config('services.accountant_sync.token');
        $tokenHeader = (string) config('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN');

        if ($endpoint === '') {
            Log::error('[AccountantInvoice] Endpoint not configured.', ['order_id' => $this->orderId]);

            return;
        }

        $payload = $this->buildPayload($order);

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    $tokenHeader => $token,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, $payload);

            $body = $response->json();

            if ($response->successful() && ($body['status'] ?? false)) {
                $this->markInvoiced($order);

                Log::info('[AccountantInvoice] Invoice signal sent successfully.', [
                    'order_id' => $this->orderId,
                    'order_code' => $order->code,
                    'result' => $body['result'] ?? [],
                ]);
            } else {
                Log::error('[AccountantInvoice] Invoice signal failed.', [
                    'order_id' => $this->orderId,
                    'order_code' => $order->code,
                    'http_status' => $response->status(),
                    'response' => $body,
                ]);

                // Let the job retry
                $this->release($this->retryDelay());
            }
        } catch (\Throwable $exception) {
            Log::error('[AccountantInvoice] HTTP error.', [
                'order_id' => $this->orderId,
                'order_code' => $order->code,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    /**
     * Hết lượt thử lại — đơn đã có SO nhưng KHÔNG có hoá đơn bên kế toán.
     *
     * Dấu vết DUY NHẤT tra được theo mã đơn: `failed_jobs` chỉ chở payload serialize +
     * stack trace. Kênh `important` (giữ 60 ngày) vì kế toán phát hiện thiếu vào kỳ đối
     * chiếu cuối tháng, quá 14 ngày của log chính là đã xoay mất đúng lúc cần nhất.
     */
    public function failed(\Throwable $exception): void
    {
        try {
            Log::channel('important')->error('[AccountantInvoice] HẾT LƯỢT THỬ LẠI — đơn CHƯA có hoá đơn bên kế toán. Chạy `orders:accountant-backlog` để dựng lại.', [
                'order_id' => $this->orderId,
                'order_code' => $this->orderCodeForLog(),
                'tries' => $this->tries,
                'error' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        } catch (\Throwable) {
            // `Job::fail()` KHÔNG bắt exception của `failed()`, nên ghi log mà ném là kéo
            // theo cả lượt xử lý của worker — mà lý do ném thường LẠI LÀ sự cố log hỏng
            // quyền ghi, đúng thủ phạm ngày 05/09.
        }
    }

    /**
     * Độ trễ cho lượt thử kế tiếp, lấy đúng bậc thang `$backoff` mà queue worker dùng
     * cho nhánh ném exception (`Worker::calculateBackoff()`).
     *
     * Hai nhánh `release()` bên trên truyền số giây TƯỜNG MINH nên KHÔNG tự hưởng
     * `$backoff`; hằng số 30 giây cũ khiến chúng có ngân sách ngắn hơn hẳn nhánh ném
     * exception dù cùng một `$tries`.
     */
    private function retryDelay(): int
    {
        $ladder = $this->backoff;

        return (int) ($ladder[max(1, $this->attempts()) - 1] ?? last($ladder));
    }

    /**
     * Mã đơn cho dòng log — `failed()` chỉ có `orderId`, mà người đọc log tra theo mã.
     */
    private function orderCodeForLog(): string
    {
        try {
            return (string) (Order::query()->whereKey($this->orderId)->value('code') ?? '?');
        } catch (\Throwable) {
            return '?';
        }
    }

    /**
     * Payload tối giản — kế toán tự tra SO theo `code`.
     *
     * @return array<string, mixed>
     */
    private function buildPayload(Order $order): array
    {
        return [
            'order' => [
                'code' => $order->code,
                'status' => $order->status,
                'ready_at' => now()->toDateString(),
            ],
        ];
    }

    /**
     * Endpoint tạo HD. Nếu chưa khai biến riêng thì suy ra từ endpoint sync SO
     * (cùng host kế toán) để production không chết lặng vì thiếu 1 dòng .env.
     */
    private function resolveEndpoint(): string
    {
        $endpoint = trim((string) config('services.accountant_sync.invoice_endpoint'));
        if ($endpoint !== '') {
            return $endpoint;
        }

        $syncEndpoint = trim((string) config('services.accountant_sync.endpoint'));
        if ($syncEndpoint === '' || ! str_contains($syncEndpoint, self::SYNC_PATH)) {
            return '';
        }

        return str_replace(self::SYNC_PATH, self::INVOICE_PATH, $syncEndpoint);
    }

    private function alreadyInvoiced(Order $order): bool
    {
        if (self::invoicedColumnExists()) {
            return $order->{self::INVOICED_COLUMN} !== null;
        }

        return Cache::has(self::cacheKey($order->id));
    }

    private function markInvoiced(Order $order): void
    {
        if (self::invoicedColumnExists()) {
            $order->update([self::INVOICED_COLUMN => now()]);

            return;
        }

        // Production chưa migrate: giữ cờ tạm trong cache để các bước sau
        // (delivering/delivered) không bắn trùng. Kế toán vẫn chặn trùng lần nữa.
        Cache::put(self::cacheKey($order->id), now()->toDateTimeString(), now()->addDays(30));
    }

    /**
     * Xoá cờ "đã tạo HD" để bắn lại (nút bấm tay của admin).
     */
    public static function resetInvoicedFlag(Order $order): void
    {
        if (self::invoicedColumnExists()) {
            $order->forceFill([self::INVOICED_COLUMN => null])->save();

            return;
        }

        Cache::forget(self::cacheKey($order->id));
    }

    public static function invoicedColumnExists(): bool
    {
        if (self::$invoicedColumnExists) {
            return true;
        }

        try {
            $exists = Schema::hasColumn('orders', self::INVOICED_COLUMN);
        } catch (\Throwable $exception) {
            return false;
        }

        if ($exists) {
            self::$invoicedColumnExists = true;
        }

        return $exists;
    }

    private static function cacheKey(int $orderId): string
    {
        return 'accountant_invoiced:'.$orderId;
    }
}
