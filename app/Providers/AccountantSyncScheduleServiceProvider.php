<?php

namespace App\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Lịch chạy bù đơn chưa lên sổ kế toán: 18:00 và 23:30 giờ Việt Nam, mọi ngày trong tuần.
 *
 * Lưới vét cho mọi đường đẩy SO/HD bị hỏng (job hết lượt thử, worker chết, code bị đè):
 * quét 30 ngày gần nhất, tối đa 200 đơn/lượt. KHÔNG nới `--days` — 7 đơn tháng 9/2026 đang
 * chờ kế toán quyết, và 580 đơn 07–09/2026 thiếu HD đều 0đ.
 *
 * 🔒 VÌ SAO KHÔNG Ở `routes/console.php`: 19/11/2026 file đó bị upload đè từ bản cũ và
 * lịch biến mất im lặng. Provider này được khoá `chattr +i`.
 */
class AccountantSyncScheduleServiceProvider extends ServiceProvider
{
    public const COMMAND = 'orders:accountant-backlog --apply --gap=all --days=30 --limit=200';

    /**
     * @var list<string>
     */
    public const TIMES = ['18:00', '23:30'];

    public function boot(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            foreach (self::TIMES as $time) {
                $schedule->command(self::COMMAND)
                    ->dailyAt($time)
                    ->timezone('Asia/Ho_Chi_Minh')
                    ->withoutOverlapping(30);
            }
        });
    }
}
