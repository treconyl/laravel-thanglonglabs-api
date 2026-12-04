<?php

namespace App\Console\Commands;

use App\Services\Material\MaterialConsumptionService;
use Illuminate\Console\Command;

class SyncBoxTConsumptionCommand extends Command
{
    protected $signature = 'materials:sync-box-t {--from=2026-09-15 00:00:00 : Ngay bat dau tinh tru} {--dry-run : Chi xem truoc ket qua khong ghi DB}';

    protected $description = 'Bu tru tieu thu Hop T (Hop T nho va Hop T vua) hoi to tu moc thoi gian chi dinh';

    public function handle(MaterialConsumptionService $service): int
    {
        $startDate = (string) $this->option('from');
        $dryRun = (bool) $this->option('dry-run');

        $this->info("Bat dau tinh bu tru Hop T tu: {$startDate}" . ($dryRun ? ' (DRY RUN)' : ''));

        $result = $service->retroactivelyDeductBoxT($startDate, $dryRun);

        $this->table(
            ['Chi so', 'Gia tri'],
            [
                ['Che do Dry Run', $result['dry_run'] ? 'Bat (Khong ghi DB)' : 'Tat (Da ghi DB)'],
                ['Moc bat dau', $result['start_date']],
                ['So don da xu ly', $result['orders_processed']],
                ['Tong Hop T nho', $result['total_hop_t_nho'] . ' Cai'],
                ['Tong Hop T vua', $result['total_hop_t_vua'] . ' Cai'],
                ['Ton Hop T nho (Truoc -> Sau)', "{$result['stock_nho']['before']} -> {$result['stock_nho']['after']}"],
                ['Ton Hop T vua (Truoc -> Sau)', "{$result['stock_vua']['before']} -> {$result['stock_vua']['after']}"],
            ]
        );

        $this->info('Hoan tat xu ly bu tru Hop T.');
        return Command::SUCCESS;
    }
}
