<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Gives `KH-{id}` to owner customers saved before codes were auto-assigned. That is the code the accountant
 * already uses for them, so nothing is pushed.
 */
class BackfillCustomerCodes extends Command
{
    protected $signature = 'customer:backfill-codes {--apply : Ghi thật; bỏ cờ này thì chỉ liệt kê}';

    protected $description = 'Gán mã KH-{id} cho khách (tài khoản chủ) còn trống mã';

    public function handle(): int
    {
        $users = User::ownerWithoutCustomerCode()->orderBy('id')->get();

        if ($users->isEmpty()) {
            $this->info('Khách nào cũng đã có mã.');

            return self::SUCCESS;
        }

        $holders = User::whereIn('customer_code', $users->map->defaultCustomerCode())->pluck('id', 'customer_code')
            ->mapWithKeys(fn (int $id, string $code) => [mb_strtoupper($code) => $id]);

        $this->table(['ID', 'Khách', 'Mã sẽ gán'], $users->map(fn (User $user) => [
            $user->id, $user->shop_name ?: $user->name, $user->defaultCustomerCode(),
        ]));

        $clashes = $users->filter(fn (User $user) => $holders->has($user->defaultCustomerCode()));

        foreach ($clashes as $user) {
            $this->error("#{$user->id}: mã {$user->defaultCustomerCode()} đang thuộc khách #{$holders[$user->defaultCustomerCode()]}.");
        }

        if ($clashes->isNotEmpty()) {
            $this->error('Trùng mã — KHÔNG ghi gì. Sửa mã các khách trên trong admin rồi chạy lại.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->warn("CHẠY THỬ — {$users->count()} khách, chưa ghi gì. Thêm --apply để ghi thật.");

            return self::SUCCESS;
        }

        DB::transaction(fn () => $users->each->assignCustomerCode());

        $this->info("Đã gán mã cho {$users->count()} khách.");

        return self::SUCCESS;
    }
}
