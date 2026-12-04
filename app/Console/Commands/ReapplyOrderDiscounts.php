<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Order\AdminOrderEditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Áp lại chiết khấu của khách lên một đơn ĐÃ LẬP, theo bảng chiết khấu HIỆN TẠI.
 *
 * Vì sao cần: đơn chụp ảnh chiết khấu tại thời điểm lập. Khai chiết khấu cho khách SAU khi
 * đơn đã lên thì đơn cũ giữ nguyên giá cũ mãi mãi. Đo trên sổ thật 10/09/2026: đơn `2601FO`
 * lập 08/09 14:59, chiết khấu ảnh bàn 20x30 của khách đó khai 09/09 11:26 ⇒ dòng đó thu
 * 35.000/ảnh thay vì 30.000, cả đơn lệch 25.000đ so với sổ kế toán.
 *
 * 🚨 KHÔNG có công thức tính tiền thứ hai ở đây. Mọi con số lấy từ
 * `AdminOrderEditService::compute()` — chính engine mà luồng tạo đơn và luồng admin sửa đơn
 * dùng. Lệnh này chỉ CHÉP kết quả của nó xuống các cột tiền.
 *
 * 🚨 Chỉ ghi 10 cột tiền/dẫn xuất (`DIFF_FIELDS` của service), KHÔNG đi qua
 * `persistOrderItem()`. Hàm đó còn dọn ảnh vào thư mục đơn và sinh lại mã ảnh — với một đơn
 * đã giao thì đó là rủi ro thừa, mà thứ cần sửa chỉ là tiền.
 * Hệ quả phải biết: `print_note` (ghi chú xưởng, "Chiết khấu KH: …") KHÔNG được viết lại,
 * vì chuỗi đó do engine sinh trong `persistOrderItem()` — tự dựng lại ở đây là đẻ ra công
 * thức thứ hai đúng cái mà service cấm.
 *
 * 🚨 KHÔNG đẩy lại sang kế toán. Đơn đã phát hành hoá đơn thì hoá đơn bên kế toán vẫn giữ số
 * cũ; sửa xong phải tự đối chiếu. Chính vì vậy lệnh đòi `--force-invoiced` cho đơn đã phát
 * hành, chứ không lặng lẽ làm.
 */
class ReapplyOrderDiscounts extends Command
{
    protected $signature = 'orders:reapply-discounts
        {order : Mã đơn (vd 2601FO) hoặc id}
        {--apply : Ghi thật. Không có cờ này thì chỉ xem trước.}
        {--force-invoiced : Cho phép sửa đơn ĐÃ phát hành hoá đơn sang kế toán.}
        {--force-stale-total : Cho phép ghi khi orders.total_amount vốn đã lệch với các dòng.}';

    protected $description = 'Tính lại chiết khấu của một đơn theo bảng chiết khấu hiện tại (mặc định chạy thử)';

    /** Cột được phép ghi — đúng bộ `AdminOrderEditService::DIFF_FIELDS`. */
    private const MONEY_COLUMNS = [
        'quantity', 'included_quantity', 'uploaded_quantity', 'extra_quantity',
        'base_price', 'extra_image_price', 'discount_type', 'discount_value',
        'discount_amount', 'line_total',
    ];

    public function handle(AdminOrderEditService $adminEdit): int
    {
        $key = (string) $this->argument('order');

        $order = Order::with(['items.product', 'user'])
            ->where('code', $key)
            ->orWhere('id', ctype_digit($key) ? (int) $key : 0)
            ->first();

        if (! $order) {
            $this->error("Không tìm thấy đơn [{$key}].");

            return self::FAILURE;
        }

        if ($order->items->isEmpty()) {
            $this->error("Đơn {$order->code} không có dòng hàng nào.");

            return self::FAILURE;
        }

        $owner = $order->user;

        if (! $owner) {
            $this->error("Đơn {$order->code} không còn gắn với tài khoản khách nào.");

            return self::FAILURE;
        }

        $result = $adminEdit->compute($order, $this->payloadFrom($order), $owner->parentAccount ?? $owner);

        if (! $result['ok']) {
            $this->error($result['message']);

            return self::FAILURE;
        }

        /*
         * Payload dựng từ chính các dòng đang có nên MỌI dòng phải ra "unchanged" về cấu
         * trúc. Ra khác là payload dựng sai (thiếu ảnh, thiếu phụ kiện...) — lúc đó phần
         * chênh không còn là "chiết khấu khai muộn" nữa mà là dữ liệu bị mình làm hỏng.
         */
        foreach ($result['rows'] as $row) {
            if (($row['change'] ?? '') !== 'unchanged') {
                $this->error("Dòng [{$row['product_name']}] ra trạng thái '{$row['change']}' chứ không phải 'unchanged'.");
                $this->error('Payload dựng lại chưa khớp dòng đang có — DỪNG, không ghi gì cả.');

                return self::FAILURE;
            }
        }

        $this->table(
            ['Sản phẩm', 'Tiền dòng trước', 'Tiền dòng sau', 'CK trước', 'CK sau', 'Chênh lệch'],
            collect($result['rows'])->map(fn (array $row): array => [
                mb_strimwidth((string) $row['product_name'], 0, 34, '…'),
                number_format((int) ($row['before']['line_total'] ?? 0)),
                number_format((int) ($row['after']['line_total'] ?? 0)),
                number_format((int) ($row['before']['discount_amount'] ?? 0)),
                number_format((int) ($row['after']['discount_amount'] ?? 0)),
                ($row['delta'] > 0 ? '+' : '').number_format((int) $row['delta']),
            ])->all()
        );

        $totals = $result['totals'];
        $goodsBefore = (int) $totals['before']['goods'];
        $goodsAfter = (int) $totals['after']['goods'];
        $rushBefore = (int) $totals['before']['rush_surcharge'];
        $rushAfter = (int) $totals['after']['rush_surcharge'];

        // Phần do CHIẾT KHẤU gây ra — thứ duy nhất lệnh này định sửa.
        $moneyDelta = ($goodsAfter + $rushAfter) - ($goodsBefore + $rushBefore);

        $this->line(sprintf(
            'Tiền hàng: %s -> %s | phụ phí gấp: %s -> %s | do chiết khấu: %s%s',
            number_format($goodsBefore), number_format($goodsAfter),
            number_format($rushBefore), number_format($rushAfter),
            $moneyDelta > 0 ? '+' : '', number_format($moneyDelta)
        ));

        /*
         * 🚨 `orders.total_amount` KHÔNG đáng tin trên đơn cũ: đo 10/09/2026 có 1.066/1.794 đơn
         * (đơn cuối cùng dính là `26013N`, 03/09/2026) lưu 0 trong khi các dòng vẫn đủ tiền —
         * cột này chỉ được ghi từ một mốc nào đó về sau.
         *
         * Vì `AdminOrderEditService` lấy `total_amount` làm mốc "trước", chạy lệnh trên một đơn
         * như thế sẽ khoe "Tổng đơn: 0 -> 1.520.000" — nhìn hệt như đang TĂNG tiền của khách
         * một triệu rưỡi, trong khi chiết khấu có khi chỉ đổi vài nghìn. Người bấm --apply theo
         * con số đó là bấm nhầm.
         *
         * Nên: nói thẳng cột tổng đang lệch, tách bạch phần do chiết khấu, và bắt khai
         * `--force-stale-total` thì mới cho ghi. Sửa cột tổng cũ là việc KHÁC, không nhét lén
         * vào lệnh chiết khấu.
         */
        /*
         * 🚨 Đơn CŨ chưa từng được ghi tiền xuống dòng. Đo 10/09/2026: 2.594/4.416 dòng hàng
         * có `line_total` = 0, rải trên 1.073/1.795 đơn, đơn cuối cùng dính là `26013N`
         * (03/09/2026) — tức bên bán hàng chỉ bắt đầu ghi tiền xuống dòng từ khoảng đó.
         *
         * Chạy lệnh lên một đơn như vậy thì engine định giá lại từ đầu và ra "chênh +570.000"
         * — đó KHÔNG phải chiết khấu khai muộn, đó là ĐỊNH GIÁ LẠI một đơn đã giao xong. Số
         * tiền khách đã chốt hồi đó không nằm ở đâu trong DB để mà đối chiếu.
         *
         * Nên TỪ CHỐI thẳng, không có cờ mở khoá: điền tiền cho đơn cũ là việc khác, phải bàn
         * riêng chứ không đi ké lệnh chiết khấu.
         */
        $dongRong = collect($result['rows'])->filter(fn (array $row): bool => (int) ($row['before']['line_total'] ?? 0) === 0
            && (int) ($row['after']['line_total'] ?? 0) > 0);

        if ($dongRong->isNotEmpty()) {
            $this->newLine();
            $this->error('DỪNG: đơn này có '.$dongRong->count().' dòng CHƯA TỪNG có tiền (line_total = 0).');
            $this->warn('Tính lại sẽ là ĐỊNH GIÁ LẠI cả đơn theo bảng giá hôm nay, không phải áp lại chiết khấu.');
            $this->warn('Đơn cũ chưa ghi tiền xuống dòng là chuyện riêng — đừng sửa bằng lệnh này.');

            return self::FAILURE;
        }

        $storedTotal = (int) $order->total_amount;
        $totalIsStale = $goodsBefore + $rushBefore !== $storedTotal;

        if ($totalIsStale) {
            $this->newLine();
            $this->warn('⚠️ Cột orders.total_amount đang LỆCH với chính các dòng của đơn:');
            $this->warn('   đang lưu '.number_format($storedTotal).' — cộng từ dòng ra '
                .number_format($goodsBefore + $rushBefore).'.');
            $this->warn('   Ghi thật sẽ sửa luôn cột đó thành '.number_format($goodsAfter + $rushAfter)
                .', tức đụng nhiều hơn phần chiết khấu.');
        }

        if ($moneyDelta === 0 && ! $totalIsStale) {
            $this->info('Không có gì để sửa: đơn đã khớp bảng chiết khấu hiện tại.');

            return self::SUCCESS;
        }

        if ($moneyDelta === 0) {
            $this->newLine();
            $this->info('Chiết khấu đã khớp — chỉ còn cột tổng cũ là lệch.');
        }

        if ($totalIsStale && ! $this->option('force-stale-total')) {
            $this->newLine();
            $this->error('DỪNG: cột tổng của đơn lệch sẵn từ trước, không phải do chiết khấu.');
            $this->warn('Xem lại hai con số ở trên rồi chạy lại kèm --force-stale-total nếu vẫn muốn ghi.');

            return self::FAILURE;
        }

        if ($order->accountant_invoiced_at !== null && ! $this->option('force-invoiced')) {
            $this->newLine();
            $this->error('Đơn này ĐÃ phát hành hoá đơn sang kế toán ('.$order->accountant_invoiced_at.').');
            $this->warn('Sửa ở đây KHÔNG tự đẩy lại sang kế toán — hoá đơn bên đó vẫn giữ số cũ.');
            $this->warn('Đối chiếu sổ kế toán trước, rồi chạy lại kèm --force-invoiced.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->newLine();
            $this->info('CHẠY THỬ — chưa ghi gì. Thêm --apply để ghi thật.');

            return self::SUCCESS;
        }

        return $this->write($order, $result);
    }

    /**
     * Dựng payload từ chính các dòng đang có: không đổi cấu trúc gì, chỉ để engine định giá lại.
     *
     * @return array<int, array<string, mixed>>
     */
    private function payloadFrom(Order $order): array
    {
        return $order->items->map(fn ($item): array => [
            'id' => (int) $item->id,
            'product_id' => $item->product_id,
            'extra_product_id' => $item->extra_product_id ?? null,
            'extra_product_id_3' => $item->extra_product_id_3 ?? null,
            'quantity' => max(1, (int) $item->quantity),
            'images' => (array) ($item->images ?? []),
            'extra_images' => [],
            'extra_images_3' => [],
            'has_stand' => (bool) $item->has_stand,
            'album_box' => (bool) $item->album_box,
            'album_box_type' => $item->album_box_type,
            'album_lining' => (bool) $item->album_lining,
            'orientation' => $item->orientation,
            'crop_ratio' => $item->crop_ratio,
            'bleed_mm' => $item->bleed_mm,
            'cnc_note' => $item->cnc_note,
            'notes' => $item->notes,
        ])->all();
    }

    /**
     * @param  array{rows: array<int, mixed>, totals: array<string, mixed>}  $result
     */
    private function write(Order $order, array $result): int
    {
        // `storage/app/backups/` là chỗ dự án đã dành cho bản sao trước khi ghi — và đã nằm
        // trong `.gitignore`, nên chạy lệnh (hoặc chạy test) không đẻ rác vào cây git.
        $backup = storage_path('app/backups/reapply-discounts-'.$order->code.'-'.now()->format('Ymd-His').'.json');

        File::ensureDirectoryExists(dirname($backup));

        file_put_contents($backup, json_encode([
            'order' => $order->only(['id', 'code', 'total_amount', 'rush_surcharge', 'accountant_invoiced_at']),
            'items' => $order->items->map(fn ($item) => $item->only(['id', ...self::MONEY_COLUMNS]))->all(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $this->line('Đã lưu bản sao trước khi sửa: '.$backup);

        try {
            DB::transaction(function () use ($order, $result): void {
                $items = $order->items->keyBy('id');

                foreach ($result['rows'] as $row) {
                    $item = $items->get((int) $row['id']);

                    if (! $item) {
                        continue;
                    }

                    $item->forceFill(collect(self::MONEY_COLUMNS)
                        ->mapWithKeys(fn (string $column): array => [$column => $row['after'][$column] ?? null])
                        ->all())->save();
                }

                $order->forceFill([
                    'total_amount' => $result['totals']['after']['total_amount'],
                    'rush_surcharge' => $result['totals']['after']['rush_surcharge'],
                ])->save();
            });
        } catch (Throwable $exception) {
            $this->error('Ghi hỏng, đã rollback: '.$exception->getMessage());

            return self::FAILURE;
        }

        $fresh = $order->fresh(['items']);
        $goods = (int) $fresh->items->sum('line_total');
        $expected = (int) $result['totals']['after']['total_amount'];
        $actual = (int) $fresh->total_amount;

        $this->newLine();
        $this->info("Đã ghi. Tổng đơn {$order->code} nay là ".number_format($actual).'đ.');

        if ($goods + (int) $fresh->rush_surcharge !== $actual || $actual !== $expected) {
            $this->error('⚠️ Kiểm lại sau khi ghi KHÔNG khớp: tổng dòng '.number_format($goods)
                .' + phụ phí '.number_format((int) $fresh->rush_surcharge)
                .' vs tổng đơn '.number_format($actual).' (mong đợi '.number_format($expected).').');

            return self::FAILURE;
        }

        $this->warn('Ghi chú xưởng (print_note) KHÔNG được viết lại — nó do engine sinh lúc lưu dòng.');

        if ($fresh->accountant_invoiced_at !== null) {
            $this->warn('Đơn đã phát hành hoá đơn: hoá đơn bên KẾ TOÁN vẫn giữ số cũ, phải sửa tay bên đó.');
        }

        return self::SUCCESS;
    }
}
