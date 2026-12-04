<?php

namespace App\Console\Commands;

use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Models\Order;
use Illuminate\Console\Command;

class BackfillOrderRecognitionArtifacts extends Command
{
    protected $signature = 'orders:backfill-recognition-artifacts
        {--chunk= : Number of orders to process per chunk}
        {--queue= : Queue name for recognition backfill jobs}';

    protected $description = 'Dispatch recognition artifact regeneration jobs for all orders that have photos';

    public function handle(): int
    {
        $chunkSize = max((int) ($this->option('chunk') ?: config('services.recognition.backfill_chunk', 100)), 1);
        $queue = (string) ($this->option('queue') ?: config('services.recognition.backfill_queue', 'recognition'));
        $dispatched = 0;

        Order::query()
            ->whereHas('items.photos')
            ->orderBy('id')
            ->chunkById($chunkSize, function ($orders) use (&$dispatched, $queue) {
                foreach ($orders as $order) {
                    GenerateOrderRecognitionArtifactsJob::dispatch($order->id)
                        ->onQueue($queue);
                    $dispatched++;
                }

                $this->info("Dispatched {$dispatched} recognition job(s) so far...");
            });

        $this->info("Done. Total recognition jobs dispatched: {$dispatched}.");

        return self::SUCCESS;
    }
}
