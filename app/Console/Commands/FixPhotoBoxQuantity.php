<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Truy thu tiền HỘP ĐỰNG ẢNH PHÓNG của các đơn tạo TRƯỚC 09/09/2026.
 *
 * Luật của khách: **mỗi ảnh in ra một hộp** ("tổng số ảnh = giá từng ảnh + số hộp cho mỗi
 * ảnh"). Nhưng `OrderCreationService` cũ nhân MỌI phụ kiện với `quantity` (số BỘ đặt), mà
 * ảnh phóng thì `quantity` gần như luôn bằng 1 và ảnh thêm nằm ở `extra_quantity` — nên
 * khách gửi 2 ảnh 60x90 chỉ bị thu 1 hộp. Quét 09/09/2026: 6 dòng có hộp ảnh phóng, 3 dòng
 * thiếu đúng 1 hộp (26016M, 2601BI, 2601HA); 3 dòng còn lại đúng do `quantity` tình cờ
 * bằng số ảnh.
 *
 * Số hộp KHÔNG hard-code: suy từ `OrderItem::printedPhotoCount()`, đúng hàm hoá đơn dùng.
 * Đơn tạo từ 09/09/2026 đã ghi sẵn `order_items.box_quantity` nên lệnh này bỏ qua chúng —
 * chỉ đơn `box_quantity IS NULL` mới là đơn tính theo luật cũ.
 *
 * 🚨 MẶC ĐỊNH CHỈ IN BẢNG. `--apply` mới ghi vào DB, và ghi là ĐỔI SỐ TIỀN ĐÃ CHỐT với
 * khách. Lệnh KHÔNG đụng phần mềm kế toán: SO/HD đã phát hành phải sửa tay bên đó, nên
 * bảng cuối in ra đúng danh sách cần sửa.
 */
class FixPhotoBoxQuantity extends Command
{
    protected $signature = 'orders:fix-photo-box-quantity
        {--order=* : Chỉ xử lý các mã đơn này (mặc định: quét hết)}
        {--apply : Ghi THẬT vào order_items + orders; bỏ cờ này thì chỉ in bảng}';

    protected $description = 'Truy thu hộp đựng ảnh phóng của đơn cũ (1 hộp cho mỗi ảnh in ra)';

    public function handle(): int
    {
        // Fail-safe về phía KHÔNG LÀM GÌ: khoá thiếu / giá trị lạ ⇒ chạy thử.
        $apply = (bool) $this->option('apply');
        $codes = array_filter(array_map('trim', (array) $this->option('order')));

        $shortfalls = $this->findShortfalls($codes);

        if ($shortfalls === []) {
            $this->info('Không có dòng nào thiếu tiền hộp đựng ảnh phóng.');

            return self::SUCCESS;
        }

        $this->table(
            ['Đơn', 'Dòng', 'Sản phẩm', 'Ảnh in', 'Hộp đã thu', 'Hộp đúng', 'Truy thu', 'Tổng đơn cũ', 'Tổng đơn mới'],
            array_map(fn (array $row): array => [
                $row['order']->code,
                '#'.$row['item']->id,
                mb_strimwidth((string) $row['item']->product_name, 0, 28, '…'),
                $row['printed'],
                $row['charged'],
                $row['printed'],
                number_format($row['delta']),
                number_format((int) $row['order']->total_amount),
                number_format((int) $row['order']->total_amount + $row['delta']),
            ], $shortfalls)
        );

        $this->line('Tổng truy thu: <options=bold>'.number_format(array_sum(array_column($shortfalls, 'delta'))).'đ</>');

        if (! $apply) {
            $this->warn('CHẠY THỬ — chưa ghi gì. Thêm --apply để ghi thật.');

            return self::SUCCESS;
        }

        foreach ($shortfalls as $row) {
            $this->applyShortfall($row);
        }

        $this->info('Đã ghi '.count($shortfalls).' dòng.');
        $this->printAccountantWorklist($shortfalls);

        return self::SUCCESS;
    }

    /**
     * Các dòng đơn còn thiếu tiền hộp, kèm số tiền phải bù.
     *
     * @param  array<int, string>  $codes
     * @return array<int, array{item: OrderItem, order: Order, printed: int, charged: int, delta: int}>
     */
    private function findShortfalls(array $codes): array
    {
        $query = OrderItem::query()
            ->where('album_box_type', 'photo')
            ->where('box_price', '>', 0)
            ->whereNull('box_quantity')
            ->with(['order', 'product.category']);

        if ($codes !== []) {
            $query->whereHas('order', fn ($builder) => $builder->whereIn('code', $codes));
        }

        $shortfalls = [];

        foreach ($query->get() as $item) {
            $order = $item->order;

            if ($order === null) {
                continue;
            }

            $printed = $item->printedPhotoCount();
            // Luật CŨ: mọi phụ kiện nhân số bộ. Đó là số hộp đã thật sự thu tiền.
            $charged = max((int) $item->quantity, 1);
            $delta = ($printed - $charged) * (int) $item->box_price;

            if ($delta <= 0) {
                continue;
            }

            $shortfalls[] = compact('item', 'order', 'printed', 'charged', 'delta');
        }

        return $shortfalls;
    }

    /**
     * @param  array{item: OrderItem, order: Order, printed: int, charged: int, delta: int}  $row
     */
    private function applyShortfall(array $row): void
    {
        /** @var OrderItem $item */
        $item = $row['item'];
        /** @var Order $order */
        $order = $row['order'];

        DB::transaction(function () use ($item, $order, $row): void {
            $item->forceFill([
                'box_quantity' => $row['printed'],
                'line_total' => (int) $item->line_total + $row['delta'],
            ])->save();

            $goodsTotal = (int) $order->items()->sum('line_total');
            $surcharge = (int) $order->rush_surcharge;

            // Phụ phí đơn gấp là 10% TIỀN HÀNG, nên tiền hàng đổi thì phụ phí đổi theo —
            // để nguyên là hoá đơn cộng không ra tổng. Đơn không thu phụ phí thì giữ 0.
            if ($surcharge > 0) {
                $surcharge = (int) round($goodsTotal * Order::RUSH_SURCHARGE_RATE);
                $order->rush_surcharge = $surcharge;
            }

            $order->total_amount = $goodsTotal + $surcharge;
            $order->save();
        });

        Log::info('orders:fix-photo-box-quantity', [
            'order_code' => $order->code,
            'order_item_id' => $item->id,
            'box_quantity' => $row['printed'],
            'delta' => $row['delta'],
            'new_total_amount' => (int) $order->total_amount,
        ]);

        $this->line("  ✔ {$order->code} — dòng #{$item->id}: +".number_format($row['delta']).'đ');
    }

    /**
     * Việc phải làm TAY bên phần mềm kế toán.
     *
     * `accountant_synced_at = null` KHÔNG ép đồng bộ lại được (bên kia trả `skipped`), và
     * chứng từ đã phát hành thì cũng không nên bị ghi đè bằng máy. Đơn chưa lên sổ thì
     * không cần làm gì: job dựng chứng từ đọc số mới lúc đơn tới `produced`.
     *
     * @param  array<int, array{item: OrderItem, order: Order, printed: int, charged: int, delta: int}>  $shortfalls
     */
    private function printAccountantWorklist(array $shortfalls): void
    {
        $rows = [];

        foreach ($shortfalls as $row) {
            /** @var Order $order */
            $order = $row['order'];

            if ($order->accountant_synced_at === null && $order->accountant_invoiced_at === null) {
                continue;
            }

            $rows[] = [
                $order->code,
                $order->accountant_synced_at !== null ? 'SO' : '—',
                $order->accountant_invoiced_at !== null ? 'HD' : '—',
                number_format($row['delta']),
                number_format((int) $order->total_amount),
            ];
        }

        if ($rows === []) {
            $this->info('Không đơn nào đã lên sổ kế toán — không phải sửa tay bên đó.');

            return;
        }

        $this->newLine();
        $this->warn('CẦN SỬA TAY BÊN PHẦN MỀM KẾ TOÁN (chứng từ đã phát hành):');
        $this->table(['Đơn', 'SO', 'HD', 'Cộng thêm', 'Tổng đúng'], $rows);
        $this->line('Cách sửa: mở chứng từ, sửa dòng hộp/ảnh 60x90 cho khớp "Tổng đúng" ở trên.');
    }
}
