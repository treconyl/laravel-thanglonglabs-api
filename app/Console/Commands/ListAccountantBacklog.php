<?php

namespace App\Console\Commands;

use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Support\AccountantSyncMilestone;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Liệt kê đơn đã sản xuất/đã giao mà CHƯA vào sổ kế toán, và (khi có `--apply`) bắn lại
 * job dựng chứng từ.
 *
 * Vì sao cần lệnh này: hai job đồng bộ có ngân sách thử lại HỮU HẠN (xem
 * `SyncOrderToAccountantJob::$backoff`). Hết ngân sách là đơn nằm lại vĩnh viễn — trước
 * 07/09/2026 không có đường nào tìm ra chúng ngoài việc tự viết truy vấn: `failed_jobs`
 * chỉ chở payload serialize, còn `orders` không có cột "lý do chưa sync". Ngày 05/09 đúng
 * 7 đơn đã giao (5.367.500đ) nằm im như vậy suốt hai ngày.
 *
 * 🚨 MẶC ĐỊNH CHỈ IN BẢNG. `--apply` mới bắn job — và bắn job là GHI VÀO SỔ KẾ TOÁN THẬT.
 * Hai lớp chặn quá tay: `--limit` (mặc định 50) và `--days` (mặc định 30). Tồn đọng lịch
 * sử tính bằng trăm đơn; dội hết vào queue lúc vào vụ là cướp worker của dây chuyền ảnh.
 */
class ListAccountantBacklog extends Command
{
    protected $signature = 'orders:accountant-backlog
        {--gap=all : Lỗ hổng cần quét: so (thiếu SO) | hd (thiếu HD) | all}
        {--days=30 : Chỉ xét đơn tạo trong N ngày gần đây (0 = hết lịch sử)}
        {--limit=50 : Số đơn tối đa mỗi lỗ hổng, mỗi lượt chạy}
        {--apply : Bắn job dựng chứng từ THẬT; bỏ cờ này thì chỉ in bảng}';

    protected $description = 'Liệt kê đơn đã giao mà chưa vào sổ kế toán (thiếu SO hoặc thiếu HD)';

    private const GAP_SO = 'so';

    private const GAP_HD = 'hd';

    private const GAP_ALL = 'all';

    public function handle(): int
    {
        // Fail-safe về phía KHÔNG LÀM GÌ: khoá thiếu / giá trị lạ ⇒ chạy thử.
        $apply = $this->flag('apply');

        $gap = strtolower(trim((string) $this->option('gap')));
        if (! in_array($gap, [self::GAP_SO, self::GAP_HD, self::GAP_ALL], true)) {
            $this->error("--gap không hợp lệ: '{$gap}'. Chọn một trong: so | hd | all.");

            return self::FAILURE;
        }

        $days = max(0, (int) $this->option('days'));
        $limit = max(1, (int) $this->option('limit'));

        $missingSalesOrder = $gap === self::GAP_HD
            ? new Collection
            : $this->missingSalesOrderQuery($days)->limit($limit)->get();

        $missingInvoice = ($gap === self::GAP_SO || ! $this->canScanInvoiceGap())
            ? new Collection
            : $this->missingInvoiceQuery($days)->limit($limit)->get();

        $this->renderTable($missingSalesOrder, 'THIẾU SO (chưa vào sổ lần nào)', $days, $limit);
        $this->renderTable($missingInvoice, 'THIẾU HD (đã có SO, chưa xuất hoá đơn)', $days, $limit);

        if ($missingSalesOrder->isEmpty() && $missingInvoice->isEmpty()) {
            $this->info('Không đơn nào tồn đọng trong phạm vi đang quét.');

            return self::SUCCESS;
        }

        $summary = [
            'gap' => $gap,
            'days' => $days,
            'limit' => $limit,
            'missing_so' => $missingSalesOrder->pluck('code')->all(),
            'missing_hd' => $missingInvoice->pluck('code')->all(),
            'amount_missing_so' => $this->sumAmount($missingSalesOrder),
            'amount_missing_hd' => $this->sumAmount($missingInvoice),
        ];

        if (! $apply) {
            return $this->reportDryRun($summary);
        }

        return $this->apply($missingSalesOrder, $missingInvoice, $summary);
    }

    /**
     * Đơn đã sản xuất xong mà chưa có SO — `SyncOrderToAccountantJob` chưa bao giờ chạy
     * xong cho nó. Đây là lỗ hổng nặng nhất: doanh thu KHÔNG có mặt trong sổ.
     */
    private function missingSalesOrderQuery(int $days): Builder
    {
        return $this->applyWindow(
            Order::query()
                ->whereIn('status', AccountantSyncMilestone::statuses())
                ->whereNull('accountant_synced_at'),
            $days
        );
    }

    /**
     * Đơn đã rời xưởng, ĐÃ có SO nhưng chưa có HD.
     *
     * Hai tập tách bạch với truy vấn trên nhờ `whereNotNull('accountant_synced_at')` —
     * đơn thiếu SO không được đếm hai lần, và cũng không cần: `SyncOrderToAccountantJob`
     * tự bắn tiếp `CreateAccountantInvoiceJob` khi đơn đã đạt `delivering`.
     */
    private function missingInvoiceQuery(int $days): Builder
    {
        return $this->applyWindow(
            Order::query()
                ->whereIn('status', AccountantSyncMilestone::statuses())
                ->whereNotNull('accountant_synced_at')
                ->whereNull(CreateAccountantInvoiceJob::INVOICED_COLUMN),
            $days
        );
    }

    /**
     * Cột `accountant_invoiced_at` có thể CHƯA tồn tại (xem `CreateAccountantInvoiceJob`):
     * khi đó job giữ cờ "đã xuất HD" trong cache và không tra được bằng SQL. Nói ra rồi bỏ
     * qua lỗ hổng HD, thay vì nổ "unknown column" giữa lượt quét.
     */
    private function canScanInvoiceGap(): bool
    {
        if (CreateAccountantInvoiceJob::invoicedColumnExists()) {
            return true;
        }

        $this->warn('Bỏ qua lỗ hổng HD: database chưa có cột `'.CreateAccountantInvoiceJob::INVOICED_COLUMN.'`.');

        return false;
    }

    /**
     * Cửa sổ thời gian + loại đơn con của một lần tách.
     *
     * Đơn con mang `accountant_covered_by_order_id`: chứng từ nằm ở đơn gốc, hai job đều
     * bỏ qua chúng. Không lọc ở đây thì bảng đầy những đơn "tồn đọng" mà bắn bao nhiêu
     * lần job cũng không đổi gì.
     */
    private function applyWindow(Builder $query, int $days): Builder
    {
        if (Order::accountantCoveredColumnExists()) {
            $query->whereNull(Order::COVERED_BY_COLUMN);
        }

        if ($days > 0) {
            $query->where('created_at', '>=', now()->subDays($days));
        }

        return $query->orderBy('created_at');
    }

    /**
     * @param  Collection<int, Order>  $orders
     */
    private function renderTable(Collection $orders, string $title, int $days, int $limit): void
    {
        if ($orders->isEmpty()) {
            return;
        }

        $window = $days > 0 ? "{$days} ngày gần đây" : 'toàn bộ lịch sử';

        $this->newLine();
        $this->warn(sprintf(
            '%s — %d đơn, %sđ (cửa sổ: %s, trần %d đơn/lượt):',
            $title,
            $orders->count(),
            number_format($this->sumAmount($orders), 0, ',', '.'),
            $window,
            $limit,
        ));

        // `$this->table()` chứ không phải `sprintf('%-Ns')`: `%-Ns` đệm theo BYTE, mà chữ
        // tiếng Việt có dấu là 2-3 byte/ký tự nên cột xô lệch đúng ở dòng cần đọc nhất.
        $rows = [];

        foreach ($orders as $order) {
            $rows[] = [
                $order->code,
                $order->status,
                number_format((int) $order->total_amount, 0, ',', '.'),
                $order->created_at?->format('d/m H:i') ?? '—',
                $order->created_at !== null ? $order->created_at->diffForHumans(short: true) : '—',
                $order->accountant_synced_at?->format('d/m H:i') ?? '—',
            ];
        }

        $this->table(['MÃ ĐƠN', 'TRẠNG THÁI', 'TIỀN', 'TẠO LÚC', 'TỒN', 'CÓ SO LÚC'], $rows);

        if ($orders->count() >= $limit) {
            $this->line("  ⚠️  Chạm trần {$limit} đơn — còn đơn nữa ngoài bảng, chạy lại (hoặc nới --limit) sau khi lượt này xong.");
        }
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function reportDryRun(array $summary): int
    {
        $this->newLine();
        $this->warn('CHẠY THỬ — chưa bắn job nào, sổ kế toán chưa bị đụng. Thêm --apply để dựng chứng từ thật.');

        // Mọi dòng log của nhánh chạy thử BẮT BUỘC chở `dry_run`. Tiền lệ 05/09/2026: một
        // lượt chạy thử đẻ 107 dòng "ghi đè" không phân biệt được với ghi thật, ba tháng
        // sau đi tìm "vì sao đối tượng này đổi" thì log là dấu vết duy nhất.
        Log::channel('important')->info('[AccountantBacklog] Quét đơn chưa vào sổ kế toán.', $summary + ['dry_run' => true]);

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Order>  $missingSalesOrder
     * @param  Collection<int, Order>  $missingInvoice
     * @param  array<string, mixed>  $summary
     */
    private function apply(Collection $missingSalesOrder, Collection $missingInvoice, array $summary): int
    {
        // Cờ tổng tắt thì hai job vẫn chạy nhưng `return` ngay ở dòng đầu — job bắn ra chỉ
        // đốt worker chứ không ghi được gì. Nói thẳng thay vì để người vận hành ngồi chờ.
        if (! config('services.accountant_sync.enabled', false)) {
            $this->error('ACCOUNTANT_SYNC_ENABLED đang TẮT — job bắn ra sẽ tự bỏ qua, không đơn nào vào sổ.');
            $this->line('Bật cờ đó trong .env rồi chạy lại; lượt này KHÔNG bắn job nào.');

            return self::FAILURE;
        }

        foreach ($missingSalesOrder as $order) {
            SyncOrderToAccountantJob::dispatch($order->id);
            $this->line("  → SO  {$order->code}");
        }

        foreach ($missingInvoice as $order) {
            CreateAccountantInvoiceJob::dispatch($order->id);
            $this->line("  → HD  {$order->code}");
        }

        $this->newLine();
        $this->info(sprintf(
            'Đã bắn %d job SO và %d job HD vào queue. Theo dõi bằng `tail -f storage/logs/important-*.log`.',
            $missingSalesOrder->count(),
            $missingInvoice->count(),
        ));

        // Kênh `important` (giữ 60 ngày) chứ không phải kênh mặc định (14 ngày): đây là
        // dấu vết SỬA SỔ KẾ TOÁN, cùng loại với `SyncOrderToAccountantJob`.
        Log::channel('important')->warning('[AccountantBacklog] Đã bắn lại job dựng chứng từ cho đơn tồn đọng.', $summary + ['dry_run' => false]);

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Order>  $orders
     */
    private function sumAmount(Collection $orders): int
    {
        return (int) $orders->sum(static fn (Order $order): int => (int) $order->total_amount);
    }

    /**
     * Đọc một cờ dòng lệnh, LUÔN nghiêng về phía "không làm gì".
     *
     * `(bool)` là bẫy: `(bool) 'false'` ra `true`. Và khoá không khai trong `$signature`
     * làm `option()` ném — bắt lại rồi trả `false` thay vì để lệnh chết giữa chừng ở một
     * chỗ mà người gọi đang tưởng mình vừa chạy thử.
     */
    private function flag(string $name): bool
    {
        try {
            $raw = $this->option($name);
        } catch (\Throwable) {
            return false;
        }

        return filter_var($raw ?? false, FILTER_VALIDATE_BOOL) === true;
    }
}
