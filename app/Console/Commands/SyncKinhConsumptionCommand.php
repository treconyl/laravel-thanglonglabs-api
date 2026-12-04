<?php

namespace App\Console\Commands;

use App\Services\Material\MaterialConsumptionService;
use Illuminate\Console\Command;

class SyncKinhConsumptionCommand extends Command
{
    protected $signature = 'materials:sync-kinh {--from=2026-09-01 00:00:00 : Ngay bat dau tinh tru} {--dry-run : Chi xem truoc ket qua khong ghi DB}';

    protected $description = 'Bu tru tieu thu vat tu Kinh cuong luc hoi to tu moc thoi gian chi dinh';

    public function handle(MaterialConsumptionService $service): int
    {
        $startDate = (string) $this->option('from');
        $dryRun = (bool) $this->option('dry-run');

        $this->info("Bat dau tinh bu tru vat tu Kinh tu: {$startDate}" . ($dryRun ? ' (DRY RUN)' : ''));

        $result = $service->retroactivelyDeductKinh($startDate, $dryRun);

        $tableRows = [
            ['Che do Dry Run', $result['dry_run'] ? 'Bat (Khong ghi DB)' : 'Tat (Da ghi DB)'],
            ['Moc bat dau', $result['start_date']],
            ['So don da xu ly', (string) $result['orders_processed']],
        ];

        foreach ($result['total_deducted'] as $code => $qty) {
            $tableRows[] = ["Tong tieu thu {$code}", "{$qty}"];
        }

        foreach ($result['current_stocks'] as $code => $stock) {
            $tableRows[] = ["Ton kho hien tai {$code}", "{$stock}"];
        }

        $this->table(['Chi so', 'Gia tri'], $tableRows);

        if (!empty($result['order_logs'])) {
            $this->info("\nChi tiet cac don hang phat sinh Kinh:");
            foreach ($result['order_logs'] as $log) {
                $itemsStr = collect($log['items'])->map(fn($i) => "{$i['material_code']}: {$i['quantity']} {$i['unit']}")->join(', ');
                $this->line(" - Don #{$log['order_code']}: {$itemsStr}");
            }
        }

        $this->info('Hoan tat xu ly bu tru Kinh.');
        return Command::SUCCESS;
    }
}
