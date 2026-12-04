<?php

namespace App\Jobs;

use App\Jobs\Order\DeleteOriginalOrderImagesJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Support\ResolvesOriginalImage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @deprecated Not dispatched anywhere. Superseded by \App\Jobs\Order\ComposeOrderImagesJob,
 * which sends order images to the upscale `/compose` endpoint. This old `/enhance` upload flow
 * and the \App\Jobs\Order\DeleteOriginalOrderImagesJob it dispatches are kept for reference only.
 * Do NOT re-enable original-file deletion without coordinating: ComposeOrderImagesJob now relies
 * on the originals remaining on disk (kept ~48h by the storage:cleanup-public command).
 */
class ProcessOrderImages implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use ResolvesOriginalImage;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        if (! config('workshop.enabled')) {
            return;
        }

        $baseUrl = trim((string) config('workshop.base_url'));
        if ($baseUrl === '') {
            return;
        }

        $order = Order::query()
            ->with(['items.product', 'user'])
            ->find($this->orderId);

        if (! $order || $order->status !== Order::STATUS_CREATED) {
            return;
        }

        $payload = $this->buildPayload($order);
        if ($payload['files'] === []) {
            $this->markFailed($order, 'Không tìm thấy ảnh để gửi AI.');

            return;
        }

        $callbackUrl = $this->resolveCallbackUrl();
        $callbackToken = (string) config('workshop.callback_token');
        $timeout = (int) config('workshop.timeout', 600);
        $outscale = (float) config('workshop.outscale', 2);
        $batchSize = (int) config('workshop.batch_size', 0);

        $batches = $batchSize > 0
            ? array_chunk($payload['files'], $batchSize)
            : [$payload['files']];

        foreach ($batches as $batchIndex => $batchFiles) {
            $batchPaths = array_map(
                static fn (array $item) => $item['relative'],
                $batchFiles
            );

            $this->sendBatch(
                rtrim($baseUrl, '/').'/enhance',
                $batchFiles,
                $batchPaths,
                $order,
                $payload['customer'],
                $callbackUrl,
                $callbackToken,
                $timeout,
                $outscale,
                $batchIndex + 1,
                count($batches)
            );
        }

        // Dispatch delayed job to delete original images after 1 hour
        DeleteOriginalOrderImagesJob::dispatch($order->id)->delay(now()->addHour());
    }

    public function failed(\Throwable $exception): void
    {
        $order = Order::query()->find($this->orderId);
        if (! $order) {
            return;
        }

        $this->markFailed($order, 'Gửi ảnh sang AI thất bại: '.$exception->getMessage());
    }

    private function sendBatch(
        string $endpoint,
        array $files,
        array $paths,
        Order $order,
        array $customer,
        string $callbackUrl,
        string $callbackToken,
        int $timeout,
        float $outscale,
        int $batchIndex,
        int $batchTotal
    ): void {
        $payload = [
            'paths' => $paths,
            'outscale' => $outscale,
            'order_id' => $order->id,
            'order_code' => $order->code,
            'user_id' => $customer['id'],
            'username' => $customer['username'],
            'callback_url' => $callbackUrl,
            'batch_index' => $batchIndex,
            'batch_total' => $batchTotal,
        ];

        if ($customer['name'] !== '') {
            $payload['customer_name'] = $customer['name'];
        }

        if ($callbackToken !== '') {
            $payload['callback_token'] = $callbackToken;
        }

        $handles = [];

        $request = Http::timeout($timeout);
        foreach ($files as $file) {
            $handle = fopen($file['path'], 'r');
            if ($handle === false) {
                throw new RuntimeException('Không thể đọc file: '.$file['path']);
            }

            $handles[] = $handle;
            $request = $request->attach('files', $handle, $file['name']);
        }
        $response = $request->post($endpoint, $payload);

        foreach ($handles as $handle) {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if (! $response->successful()) {
            throw new RuntimeException('AI response failed: '.$response->status().' '.$response->body());
        }
    }

    private function buildPayload(Order $order): array
    {
        $files = [];
        $customer = $this->resolveCustomer($order);

        foreach ($order->items as $item) {
            if (! $item instanceof OrderItem) {
                continue;
            }

            $images = is_array($item->images) ? $item->images : [];
            foreach ($images as $image) {
                if (! is_string($image) || trim($image) === '') {
                    continue;
                }

                $normalized = $this->normalizeStoragePath($image);
                if ($normalized === null) {
                    continue;
                }

                $storageRelative = $normalized['storage'];

                // Find the original image if this is a preview WebP file
                $originalRelative = $this->resolveOriginalPathFromPreview($storageRelative);

                // Determine which file to send (prefer original, fallback to preview if missing)
                $targetRelative = $storageRelative;
                if ($originalRelative && Storage::disk('public')->exists($originalRelative)) {
                    $targetRelative = $originalRelative;
                } elseif (! Storage::disk('public')->exists($storageRelative)) {
                    continue;
                }

                $absolutePath = Storage::disk('public')->path($targetRelative);
                $filename = basename($absolutePath);

                // Clean the relative path parameter so it matches the target filename
                $cleanRelativePath = $normalized['relative'];
                if ($targetRelative !== $storageRelative) {
                    $cleanRelativePath = dirname($normalized['relative']).'/'.$filename;
                }

                $relative = $this->buildRelativePath(
                    $order,
                    $item,
                    $cleanRelativePath,
                    $filename,
                    $customer['username']
                );

                $files[] = [
                    'path' => $absolutePath,
                    'name' => $filename,
                    'relative' => $relative,
                ];
            }
        }

        return [
            'files' => $files,
            'customer' => $customer,
        ];
    }

    private function normalizeStoragePath(string $path): ?array
    {
        $value = trim($path);
        if ($value === '') {
            return null;
        }

        $parsed = parse_url($value, PHP_URL_PATH);
        if (is_string($parsed) && $parsed !== '') {
            $value = $parsed;
        }

        $value = str_replace('\\', '/', $value);
        $value = str_replace('/public/storage/', '/storage/', $value);
        $value = ltrim($value, '/');

        if ($value === '' || str_contains($value, '..')) {
            return null;
        }

        if (! Str::startsWith($value, 'storage/')) {
            $value = 'storage/'.$value;
        }

        $storageRelative = substr($value, strlen('storage/'));
        if ($storageRelative === '') {
            return null;
        }

        return [
            'relative' => $value,
            'storage' => $storageRelative,
        ];
    }

    private function buildRelativePath(
        Order $order,
        OrderItem $item,
        string $storageRelative,
        string $filename,
        string $username
    ): string {
        $mode = (string) config('workshop.path_mode', 'storage');
        if ($mode !== 'order') {
            return $storageRelative;
        }

        $date = $order->created_at ?? now();
        $monthYear = $date->format('m-Y');
        $day = $date->format('d');
        $group = $this->resolveGroupFolder($item);

        return trim($username.'/'.$monthYear.'/'.$day.'/'.$order->code.'/'.$group.'/'.$filename, '/');
    }

    private function resolveGroupFolder(OrderItem $item): string
    {
        $parts = array_filter([
            $this->resolveCatalogPrefix($item),
            $this->resolveSizeLabel($item),
            $this->resolveVariantCode($item),
            $this->resolveFaceOption($item),
        ], static fn (string $value) => $value !== '');

        if ($parts === []) {
            return 'group_'.$item->id;
        }

        return implode(' ', $parts);
    }

    private function resolveCatalogPrefix(OrderItem $item): string
    {
        $name = trim((string) ($item->product?->name ?: $item->product_name));
        if ($name !== '') {
            $words = preg_split('/\s+/', trim(Str::ascii($name)), -1, PREG_SPLIT_NO_EMPTY);
            if (is_array($words) && $words !== []) {
                $letters = array_map(
                    static fn (string $word) => mb_substr($word, 0, 1),
                    $words
                );

                return Str::lower(implode('', $letters));
            }
        }

        $code = trim((string) ($item->product?->code ?: $item->product_code));
        if ($code === '') {
            return '';
        }

        $normalized = $this->normalizeToken($code, '');

        return Str::lower($normalized);
    }

    private function resolveSizeLabel(OrderItem $item): string
    {
        if ($item->width_cm && $item->height_cm) {
            return $this->normalizeToken($item->width_cm.'x'.$item->height_cm, '');
        }

        return '';
    }

    private function resolveVariantCode(OrderItem $item): string
    {
        $frameType = trim((string) $item->frame_type_name);
        if ($frameType !== '') {
            return $this->normalizeToken($frameType, '');
        }

        return '';
    }

    private function resolveFaceOption(OrderItem $item): string
    {
        $face = trim((string) $item->face_type_name);
        if ($face === '') {
            return '';
        }

        $normalized = $this->normalizeToken($face, ' ');
        if ($normalized === '') {
            return '';
        }

        $parts = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($parts)) {
            return '';
        }

        $parts = array_map(function (string $part): string {
            if (preg_match('/\d/', $part) === 1) {
                return Str::lower($part);
            }

            return Str::upper($part);
        }, $parts);

        return implode(' ', $parts);
    }

    private function normalizeToken(string $value, string $separator): string
    {
        $normalized = Str::ascii($value);
        $pattern = $separator === '' ? '/[^A-Za-z0-9]+/' : '/[^A-Za-z0-9]+/';
        $normalized = preg_replace($pattern, $separator, $normalized);
        if (! is_string($normalized)) {
            return '';
        }

        $normalized = trim($normalized);
        if ($separator === ' ') {
            $normalized = preg_replace('/\s+/', ' ', $normalized);
        }

        return $normalized ?? '';
    }

    /**
     * @return array{id: int, username: string, name: string}
     */
    private function resolveCustomer(Order $order): array
    {
        $user = $order->user;
        $owner = $user?->parentAccount ?: $user;

        $username = $user instanceof User
            ? $user->storageFolderSlug()
            : 'guest';

        $name = '';
        $displayName = $owner?->shop_name ?: $owner?->name;
        if (is_string($displayName) && trim($displayName) !== '') {
            $name = trim($displayName);
        }

        return [
            'id' => $owner?->id ?? $user?->id ?? 0,
            'username' => $username,
            'name' => $name,
        ];
    }

    private function resolveCallbackUrl(): string
    {
        $callback = trim((string) config('workshop.callback_url'));
        if ($callback !== '') {
            return $callback;
        }

        return route('api.workshop.callback');
    }

    private function markFailed(Order $order, string $detail): void
    {
        // Same rule as WorkshopCallbackController: the raw detail (hosts, IPs) goes to the log only;
        // fail_reason and the status-log note (shown to customers) get a fixed sentence.
        Log::error('[ProcessOrderImages] Order processing failed', ['order_code' => $order->code, 'detail' => $detail]);
        $reason = 'Gửi ảnh sang AI thất bại.';

        $order->fill([
            'fail_reason' => $reason,
        ]);
        $order->save();

        OrderStatusLog::create([
            'order_id' => $order->id,
            'status' => $order->status,
            'note' => $reason,
        ]);
    }
}
