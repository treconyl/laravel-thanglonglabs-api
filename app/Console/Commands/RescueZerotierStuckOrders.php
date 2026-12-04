<?php

namespace App\Console\Commands;

use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Quét failed_jobs liên quan đến ComposeOrderImagesJob / GenerateOrderRecognitionArtifactsJob
 * có exception khớp pattern lỗi mạng ZeroTier (No route to host, cURL error 7/28, Recognition
 * service is unavailable) và retry nếu cả 2 service AI đã up trở lại. Tránh churn bằng:
 *   - Health-check 2 service trước; service nào down thì skip pass này.
 *   - Cache đếm số lần đã rescue mỗi order trong cửa sổ 6h, giới hạn 5 lần.
 *   - Bỏ qua nếu order không còn ở status `created` (đã admin xử lý tay).
 */
class RescueZerotierStuckOrders extends Command
{
    protected $signature = 'orders:rescue-zerotier-stuck
        {--limit=20 : Số failed_jobs xử lý tối đa mỗi pass}
        {--max-attempts=5 : Số lần rescue tối đa cho 1 order trong 6h}
        {--dry-run : Chỉ in ra dự định, không gọi queue:retry}';

    protected $description = 'Retry ComposeOrderImagesJob / GenerateOrderRecognitionArtifactsJob đã fail do mất kết nối ZeroTier khi 2 service AI đã online lại.';

    private const TARGET_JOBS = [
        ComposeOrderImagesJob::class,
        GenerateOrderRecognitionArtifactsJob::class,
    ];

    private const NETWORK_PATTERNS = [
        'No route to host',
        'cURL error 7',
        'cURL error 28',
        'Recognition service is unavailable',
        'Connection failed',
        'Could not resolve host',
        'Connection refused',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = max((int) $this->option('limit'), 1);
        $maxAttempts = max((int) $this->option('max-attempts'), 1);

        if (! $this->servicesHealthy()) {
            $this->line('[rescue] AI service(s) still DOWN — skip this pass.');

            return self::SUCCESS;
        }

        $failed = DB::table('failed_jobs')
            ->where(function ($q) {
                foreach (self::NETWORK_PATTERNS as $p) {
                    $q->orWhere('exception', 'like', '%'.$p.'%');
                }
            })
            ->orderBy('id', 'desc')
            ->limit($limit)
            ->get(['id', 'uuid', 'payload', 'exception', 'failed_at']);

        if ($failed->isEmpty()) {
            $this->line('[rescue] No matching failed_jobs.');

            return self::SUCCESS;
        }

        $seenOrders = [];
        $retried = 0;
        $skipped = 0;

        foreach ($failed as $row) {
            try {
                $payload = json_decode($row->payload, true);
                $class = $payload['displayName'] ?? null;

                if (! in_array($class, self::TARGET_JOBS, true)) {
                    continue;
                }

                $orderId = $this->extractOrderId($payload);
                if (! $orderId) {
                    continue;
                }

                $dedupeKey = $orderId.'|'.$class;
                if (isset($seenOrders[$dedupeKey])) {
                    continue;
                }
                $seenOrders[$dedupeKey] = true;

                $order = Order::query()->find($orderId);
                if (! $order) {
                    $this->line("[rescue] failed_job={$row->id} order={$orderId} not found — skip.");
                    $skipped++;

                    continue;
                }

                if ($order->status !== Order::STATUS_CREATED) {
                    $this->line("[rescue] failed_job={$row->id} order={$orderId} status={$order->status} ≠ created — skip.");
                    $skipped++;

                    continue;
                }

                $cacheKey = "rescue:order:{$orderId}:count";
                $count = (int) Cache::get($cacheKey, 0);
                if ($count >= $maxAttempts) {
                    Log::warning("[RescueZerotier] order={$orderId} reached max-attempts ({$maxAttempts}) within 6h — skipping.", [
                        'failed_job_id' => $row->id,
                    ]);
                    $skipped++;

                    continue;
                }

                if ($dryRun) {
                    $this->line("[rescue] DRY-RUN would retry failed_job={$row->id} order={$orderId} class={$class}");

                    continue;
                }

                Artisan::call('queue:retry', ['id' => [(string) $row->uuid]]);
                Cache::put($cacheKey, $count + 1, now()->addHours(6));

                Log::info("[RescueZerotier] retried failed_job={$row->id} uuid={$row->uuid} order={$orderId} class={$class}", [
                    'attempt_in_window' => $count + 1,
                ]);
                $this->line("[rescue] retried failed_job={$row->id} order={$orderId} class={$class}");
                $retried++;
            } catch (Throwable $e) {
                Log::error('[RescueZerotier] error processing failed_job', [
                    'failed_job_id' => $row->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->info("[rescue] done. retried={$retried} skipped={$skipped}");

        return self::SUCCESS;
    }

    private function servicesHealthy(): bool
    {
        $workshopUrl = rtrim((string) config('services.workshop.url'), '/');
        $recogUrl = rtrim((string) config('services.recognition.url'), '/');
        if ($workshopUrl === '' || $recogUrl === '') {
            return false;
        }

        try {
            $compose = Http::timeout(3)->connectTimeout(2)->get("{$workshopUrl}/health");
            if (! $compose->successful()) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        try {
            $recog = Http::timeout(3)->connectTimeout(2)->get("{$recogUrl}/docs");
            if (! $recog->successful()) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function extractOrderId(array $payload): ?int
    {
        try {
            $cmd = unserialize($payload['data']['command'] ?? '');
            if (! is_object($cmd)) {
                return null;
            }
            if (isset($cmd->order) && is_object($cmd->order) && isset($cmd->order->id)) {
                return (int) $cmd->order->id;
            }
            if (isset($cmd->orderId)) {
                return (int) $cmd->orderId;
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }
}
