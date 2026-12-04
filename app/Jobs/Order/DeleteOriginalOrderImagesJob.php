<?php

namespace App\Jobs\Order;

use App\Models\Order;
use App\Models\OrderItem;
use App\Support\ResolvesOriginalImage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Dormant: currently only dispatched by the deprecated \App\Jobs\ProcessOrderImages.
 * Deletes the original (non-preview) order files. Do NOT re-enable without
 * coordinating — ComposeOrderImagesJob now depends on the originals remaining on
 * disk (kept ~48h by the storage:cleanup-public command).
 */
class DeleteOriginalOrderImagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use ResolvesOriginalImage;

    public int $tries = 3;

    public function __construct(
        public int $orderId
    ) {}

    public function handle(): void
    {
        $order = Order::query()
            ->with(['items'])
            ->find($this->orderId);

        if (! $order) {
            return;
        }

        Log::info('[DeleteOriginalOrderImages] Starting cleanup of original files for order', [
            'order_id' => $order->id,
            'order_code' => $order->code,
        ]);

        $deletedCount = 0;

        foreach ($order->items as $item) {
            if (! $item instanceof OrderItem) {
                continue;
            }

            $images = is_array($item->images) ? $item->images : [];
            foreach ($images as $image) {
                if (! is_string($image) || trim($image) === '') {
                    continue;
                }

                // Resolve the original image file path from the preview URL
                $storageRelative = $image;
                if (str_starts_with($storageRelative, '/storage/')) {
                    $storageRelative = substr($storageRelative, strlen('/storage/'));
                }
                if (str_starts_with($storageRelative, 'storage/')) {
                    $storageRelative = substr($storageRelative, strlen('storage/'));
                }

                $originalRelative = $this->resolveOriginalPathFromPreview($storageRelative);
                if ($originalRelative && Storage::disk('public')->exists($originalRelative)) {
                    if (Storage::disk('public')->delete($originalRelative)) {
                        $deletedCount++;
                        Log::info('[DeleteOriginalOrderImages] Deleted original file from VPS disk', [
                            'path' => $originalRelative,
                        ]);
                    }
                }
            }
        }

        Log::info('[DeleteOriginalOrderImages] Finished cleanup of original files for order', [
            'order_id' => $order->id,
            'deleted_count' => $deletedCount,
        ]);
    }
}
