<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class OrderCodeGenerator
{
    /**
     * Định dạng mã đơn hàng hiện tại (Chốt 09/11/2026):
     * {YY}{MM}{Base36_4_ký_tự} viết liền 8 ký tự không có dấu gạch ngang
     * (ví dụ: 2611066H, sang tháng 12 là 2612..., sang năm 2027 là 27010001).
     * - 4 chữ số đầu: {YY}{MM} (năm 2 chữ số + tháng 2 chữ số, ví dụ 2611 cho tháng 11/2026, 2612 cho tháng 12/2026).
     * - 4 ký tự sau: số thứ tự đơn hàng luỹ kế trong năm đó theo hệ cơ số 36 (Base-36: 0-9, A-Z).
     * - Sang tháng mới trong cùng năm (ví dụ từ 2611 sang 2612): tiếp tục đếm nối tiếp cho hết năm.
     * - Sang năm mới (ví dụ 2027 -> 2701): bảng order_year_counters theo khóa year = 27 tự động bắt đầu đếm lại từ đầu (0001 -> 27010001).
     */
    public function generate(): string
    {
        return DB::transaction(function (): string {
            $now = now('Asia/Ho_Chi_Minh');

            return $this->generateYearMonthBase36Code($now);
        });
    }

    /**
     * Sinh mã 8 ký tự viết liền {YY}{MM}{Base36:4} (ví dụ: 2611067V, 2612070A, 27010001).
     */
    private function generateYearMonthBase36Code(Carbon $now): string
    {
        $year = (int) $now->format('y');
        $yearMonthPrefix = $now->format('ym'); // ví dụ: '2611', '2612', '2701'

        $current = (int) (DB::table('order_year_counters')
            ->where('year', $year)
            ->lockForUpdate()
            ->value('last_seq') ?? 0);

        if ($year === 26 && $current > 0 && $current <= 8011) {
            $dailyCount = (int) (DB::table('order_year_counters')
                ->where('year', 26313)
                ->lockForUpdate()
                ->value('last_seq') ?? 0);
            if ($dailyCount > 0) {
                $current += $dailyCount;
            }
        }

        $next = $current + 1;

        while (true) {
            $seqPart = strtoupper(str_pad(
                base_convert((string) $next, 10, 36),
                4,
                '0',
                STR_PAD_LEFT,
            ));

            $candidate = sprintf('%s%s', $yearMonthPrefix, $seqPart);

            $exists = DB::table('orders')
                ->where('code', $candidate)
                ->exists();

            if (! $exists) {
                break;
            }

            $next++;
        }

        DB::table('order_year_counters')->upsert(
            [[
                'year' => $year,
                'last_seq' => $next,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['year'],
            ['last_seq', 'updated_at'],
        );

        return $candidate;
    }
}
