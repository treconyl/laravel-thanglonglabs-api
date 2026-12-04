<?php

namespace App\Jobs\Order;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Services\OrderRecognitionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class GenerateOrderRecognitionArtifactsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Trần thời gian mặc định cho MỘT lượt chạy (giây).
     *
     * Mỗi ảnh gốc cỡ 9843x6890 tốn 8–10 giây bên FastAPI nhận diện, nên đơn 108 ảnh
     * (26013G, 03/09/2026) cần khoảng 1000 giây. Mức 180 giây cũ không tài nào đi hết
     * một đơn lớn, mà lúc đó job lại KHÔNG nhớ tiến độ nên mỗi lượt retry bắt đầu lại
     * từ ảnh đầu tiên ⇒ hết 3 lượt là mất trắng artifact của cả đơn.
     */
    private const DEFAULT_TIMEOUT = 900;

    /**
     * Cứ bấy nhiêu ảnh đi qua thì ghi một dòng log tiến độ.
     *
     * Đủ thưa để không phình log (mỗi lần extract thành công service đã tự ghi một
     * dòng riêng), nhưng đủ dày để đọc log biết job đang đứng ở đâu khi nó chạy hàng
     * chục phút — trước đây job im lặng suốt rồi chết, không lần được nó tới ảnh nào.
     */
    private const PROGRESS_LOG_EVERY = 20;

    /**
     * Số lần extract hỏng LIÊN TIẾP thì bỏ dở lượt chạy.
     *
     * Một ảnh lỗi lẻ (file hỏng, FastAPI trả 422) không được phép chặn 107 ảnh còn
     * lại. Nhưng cả dịch vụ chết (ZeroTier rớt) thì đi nốt vòng lặp chỉ để chờ timeout
     * từng ảnh là vô ích — dừng sớm cho lượt retry sau vào việc.
     */
    private const MAX_CONSECUTIVE_FAILURES = 3;

    public int $tries = 3;

    public int $backoff = 30;

    public int $timeout = self::DEFAULT_TIMEOUT;

    /**
     * Tạo lại artifact cho CẢ ảnh đã có — dùng khi đổi model SigLIP, vì embedding cũ
     * không so sánh được với embedding mới.
     *
     * CỐ Ý khai ở đây kèm giá trị mặc định thay vì dùng constructor property promotion.
     * `SerializesModels::__unserialize()` bỏ qua (`continue`) khoá vắng mặt trong payload,
     * còn deserialize thì KHÔNG gọi constructor — nên với thuộc tính promoted (không có
     * default ở phần khai báo) mọi payload đã nằm sẵn trong `jobs`/`failed_jobs` từ trước
     * khi deploy sẽ để `$this->force` ở trạng thái uninitialized, và lần đọc đầu tiên ném
     * `Error: Typed property ... must not be accessed before initialization`. Hậu quả nặng
     * nhất: `orders:rescue-zerotier-stuck` chạy `queue:retry` trên đúng payload cũ đó, lỗi
     * mới KHÔNG khớp `NETWORK_PATTERNS` nên dòng failed_jobs cũ bị thay bằng dòng vĩnh viễn
     * không rescue được. Có default ở phần khai báo thì unserialize trả về `false` sạch sẽ.
     */
    public bool $force = false;

    /**
     * @param  int  $orderId  Đơn cần sinh artifact nhận diện.
     * @param  bool  $force  Bỏ qua cơ chế "đã có artifact thì thôi" và extract lại tất cả.
     */
    public function __construct(
        public int $orderId,
        bool $force = false,
    ) {
        $this->force = $force;
        $this->timeout = $this->resolveTimeout();
    }

    public function handle(OrderRecognitionService $recognition): void
    {
        $order = Order::query()
            ->with(['items.photos'])
            ->find($this->orderId);

        if (! $order) {
            return;
        }

        $stats = [
            'photo_total' => (int) $order->items->sum(static fn (OrderItem $item): int => $item->photos->count()),
            'processed' => 0,
            'extracted' => 0,
            'reused' => 0,
            'missing' => 0,
            'failed' => 0,
        ];

        $consecutiveFailures = 0;
        $lastFailure = null;

        $this->logSummary('artifacts.start', $order, $stats);

        foreach ($order->items as $item) {
            if (! $item instanceof OrderItem) {
                continue;
            }

            $images = is_array($item->images) ? $item->images : [];

            // Payload QR nhóm là hàm thuần của (mã đơn, id dòng đơn) và không tốn gì để
            // tính, nên tính một lần cho cả dòng đơn rồi gán cho từng ảnh bên dưới.
            $groupQrPayload = $recognition->buildGroupQrPayload($order->code, $item);

            foreach ($item->photos as $photo) {
                if (! $photo instanceof OrderItemPhoto) {
                    continue;
                }

                $stats['processed']++;

                // Quét QR ở xưởng chỉ cần payload nhóm, KHÔNG cần embedding. Vì vậy MỌI
                // ảnh đều phải được gán payload — kể cả ảnh bỏ qua bước extract hoặc ảnh
                // đã mất file gốc — nếu không thì việc tiết kiệm lời gọi extract sẽ vô
                // tình giết luôn đường quét QR vốn đang chạy tốt.
                $photo->group_qr_payload = $groupQrPayload;

                $failure = null;

                // Đây mới là thứ chữa được bệnh "retry mãi không xong": ảnh đã có artifact
                // thì bỏ qua đúng cuộc gọi extract đắt tiền, nhờ vậy mỗi lượt retry đi
                // tiếp từ chỗ lượt trước dừng thay vì làm lại từ ảnh số 1.
                if (! $this->force && $this->hasRecognitionArtifact($photo)) {
                    $stats['reused']++;
                    $photo->save();
                } else {
                    $imagePath = $this->resolveAbsoluteImagePath($images, $photo);

                    if ($imagePath === null) {
                        $stats['missing']++;
                        $photo->save();

                        Log::warning('[OrderRecognition] Source image missing for photo artifact', [
                            'order_id' => $order->id,
                            'item_id' => $item->id,
                            'photo_id' => $photo->id,
                        ]);
                    } else {
                        try {
                            $artifact = $recognition->extractFromAbsolutePath(
                                $imagePath,
                                $photo->filename ?: basename($imagePath)
                            );

                            $consecutiveFailures = 0;

                            $photo->fill([
                                'image_fingerprint' => $artifact['image_fingerprint'],
                                'image_embedding' => $artifact['image_embedding'],
                                'recognition_generated_at' => now(),
                            ]);
                            $photo->save();
                            $stats['extracted']++;
                        } catch (Throwable $exception) {
                            $stats['failed']++;
                            $consecutiveFailures++;
                            $lastFailure = $exception;
                            $failure = $exception;
                            $photo->save();

                            Log::warning('[OrderRecognition] Extract failed for photo artifact', [
                                'order_id' => $order->id,
                                'item_id' => $item->id,
                                'photo_id' => $photo->id,
                                'message' => $exception->getMessage(),
                            ]);
                        }
                    }
                }

                // Nhịp log phải đếm MỌI ảnh đi qua, không riêng ảnh extract thành công:
                // lượt retry gần như toàn "reused" mới là lúc người ta cần biết job đang
                // ở đâu, mà đó lại đúng là lượt sẽ không có dòng tiến độ nào nếu đặt nhịp
                // này bên trong nhánh thành công.
                if ($stats['processed'] % self::PROGRESS_LOG_EVERY === 0) {
                    $this->logSummary('artifacts.progress', $order, $stats);
                }

                if ($failure !== null && $consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                    $this->logSummary('artifacts.aborted', $order, $stats);

                    throw $failure;
                }
            }
        }

        $this->logSummary('artifacts.done', $order, $stats);

        // Ném lại ĐÚNG exception gốc chứ không bọc lại: `orders:rescue-zerotier-stuck`
        // dò `failed_jobs` bằng chuỗi lỗi mạng ("Recognition service is unavailable",
        // "cURL error 28"…) nên bọc lại là mất cơ chế tự cứu đó. Cũng không được nuốt
        // lỗi cho job "xanh": đơn sẽ thiếu artifact mà không ai hay.
        if ($lastFailure !== null) {
            throw $lastFailure;
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('[OrderRecognition] Artifact generation job failed', [
            'order_id' => $this->orderId,
            'message' => $exception->getMessage(),
        ]);
    }

    /**
     * Ảnh đã có artifact dùng được hay chưa.
     *
     * Chỉ mốc thời gian thôi thì chưa đủ: một lượt extract trả về rỗng vẫn đóng dấu
     * `recognition_generated_at`, mà ảnh không có fingerprint lẫn embedding thì
     * `matchImageWithDiagnostics()` không chấm điểm được — coi như chưa có, phải làm lại.
     */
    private function hasRecognitionArtifact(OrderItemPhoto $photo): bool
    {
        if ($photo->recognition_generated_at === null) {
            return false;
        }

        if (is_string($photo->image_fingerprint) && trim($photo->image_fingerprint) !== '') {
            return true;
        }

        return is_array($photo->image_embedding) && $photo->image_embedding !== [];
    }

    /**
     * Trần thời gian cho một lượt chạy, ưu tiên cấu hình rồi mới tới hằng số mặc định.
     *
     * Chỉ đọc `env()` khi khoá config CHƯA tồn tại — đối số mặc định của `config()` luôn
     * được tính trước nên nhét `env()` vào đó là đọc thừa mỗi lần dựng job. Khi lane sở
     * hữu `config/services.php` thêm `services.recognition.artifacts_timeout` thì khoá đó
     * tự thắng; nếu config bị cache (khiến `.env` không được nạp) thì rơi về hằng số mặc
     * định — chậm hơn cấu hình mong muốn nhưng vẫn cao hơn hẳn mức 180 giây cũ.
     */
    private function resolveTimeout(): int
    {
        $configured = config('services.recognition.artifacts_timeout');

        if ($configured === null) {
            $configured = env('RECOGNITION_ARTIFACTS_TIMEOUT');
        }

        $timeout = (int) $configured;

        return $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT;
    }

    /**
     * @param  array{photo_total: int, processed: int, extracted: int, reused: int, missing: int, failed: int}  $stats
     */
    private function logSummary(string $event, Order $order, array $stats): void
    {
        Log::info('[OrderRecognition] '.$event, [
            'order_id' => $order->id,
            'order_code' => $order->code,
            'attempt' => $this->attempts(),
            'timeout' => $this->timeout,
            'force' => $this->force,
            ...$stats,
        ]);
    }

    /**
     * @param  array<int, mixed>  $images
     */
    private function resolveAbsoluteImagePath(array $images, OrderItemPhoto $photo): ?string
    {
        $index = max(((int) $photo->sequence) - 1, 0);
        $path = $images[$index] ?? null;

        if (! is_string($path) || trim($path) === '') {
            return null;
        }

        $path = trim($path);
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            $path = (string) parse_url($path, PHP_URL_PATH);
        }

        $path = str_replace('\\', '/', $path);
        $path = ltrim($path, '/');
        if (str_starts_with($path, 'storage/')) {
            $path = substr($path, strlen('storage/'));
        }

        if ($path === '' || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return Storage::disk('public')->path($path);
    }
}
