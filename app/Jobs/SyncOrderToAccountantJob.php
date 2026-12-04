<?php

namespace App\Jobs;

use App\Models\CustomerProductDiscount;
use App\Models\Order;
use App\Support\AccountantSyncMilestone;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncOrderToAccountantJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Ngân sách thử lại ~23,5 phút: 8 lượt, tổng các bậc `$backoff` = 1.410 giây.
     *
     * Mức cũ (3 lượt / `[10, 30, 60]`, cộng `release(30)`) chỉ chịu được sự cố ~90
     * GIÂY. Ngày 05/09/2026 log ngày bị sai chủ sở hữu làm `Log::` ném exception ⇒
     * endpoint kế toán trả HTTP 500 suốt nhiều phút ⇒ 7 đơn đã giao (5.367.500đ) tiêu
     * hết lượt rồi nằm lại vĩnh viễn, không cảnh báo, không lệnh cứu.
     *
     * CỐ Ý KHÔNG nới vô hạn: job hỏng vĩnh viễn (payload sai, đơn bị xoá) mà thử mãi
     * là ngốn worker đúng lúc vào vụ. Hết bậc thang thì rơi vào `failed_jobs` và
     * `failed()` bên dưới ghi lại MÃ ĐƠN, để `orders:accountant-backlog` dựng lại.
     */
    public int $tries = 8;

    /** @var array<int, int> */
    public array $backoff = [30, 60, 120, 300, 300, 300, 300];

    public function __construct(
        public int $orderId
    ) {}

    public function handle(): void
    {
        $enabled = config('services.accountant_sync.enabled', false);
        if (! $enabled) {
            Log::info('[AccountantSync] Disabled, skipping.', ['order_id' => $this->orderId]);

            return;
        }

        $order = Order::with(['items.product.faceType', 'items.product.frameGroup', 'user.parentAccount'])->find($this->orderId);
        if (! $order) {
            Log::warning('[AccountantSync] Order not found.', ['order_id' => $this->orderId]);

            return;
        }

        if ($order->accountant_synced_at !== null) {
            Log::info('[AccountantSync] Already synced, skipping.', [
                'order_id' => $this->orderId,
                'synced_at' => $order->accountant_synced_at,
            ]);

            return;
        }

        /**
         * Đơn con sinh ra do tách một đơn ĐÃ lên sổ: chứng từ nằm ở đơn gốc và SO
         * đó vẫn giữ nguyên mọi dòng (bao trọn cả phần đã tách). Tạo thêm SO ở đây
         * là ghi doanh thu HAI LẦN cho cùng một lô hàng.
         *
         * Guard đặt trong job (không phải ở chỗ dispatch) để bịt MỌI đường vào:
         * listener SyncCheckedOrder khi đơn con đạt `checked`, nút "Đồng bộ Kế Toán"
         * bấm tay, và lệnh rescue chạy lại job cũ.
         */
        if ($order->isAccountantCovered()) {
            Log::info('[AccountantSync] Đơn con của một lần tách — chứng từ nằm ở đơn gốc, bỏ qua.', [
                'order_id' => $this->orderId,
                'order_code' => $order->code,
                'covered_by' => $order->accountantCoveredByOrderId(),
            ]);

            return;
        }

        if (! AccountantSyncMilestone::reached($order)) {
            Log::info('[AccountantSync] Order has not reached PRINTED (Đang in) yet, skipping.', [
                'order_id' => $this->orderId,
                'status' => $order->status,
            ]);

            return;
        }

        $endpoint = (string) config('services.accountant_sync.endpoint');
        $token = (string) config('services.accountant_sync.token');
        $tokenHeader = (string) config('services.accountant_sync.token_header', 'X-WORKSHOP-TOKEN');

        if ($endpoint === '') {
            Log::error('[AccountantSync] Endpoint not configured.', ['order_id' => $this->orderId]);

            return;
        }

        $payload = $this->buildPayload($order);

        try {
            $response = Http::timeout(15)
                ->withHeaders([
                    $tokenHeader => $token,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->post($endpoint, $payload);

            $body = $response->json();

            if ($response->successful() && ($body['status'] ?? false)) {
                $order->update(['accountant_synced_at' => now()]);

                // Dấu vết đối soát TIỀN: đơn nào đã đẩy sang kế toán, lúc nào. Đẩy
                // sang kênh `important` (giữ 60 ngày) vì log chính nay chỉ nhận từ
                // `warning` trở lên.
                Log::channel('important')->info('[AccountantSync] Synced successfully.', [
                    'order_id' => $this->orderId,
                    'order_code' => $order->code,
                    'result' => $body['result'] ?? [],
                ]);

                // SO vừa có bên kế toán. Nếu đơn đã đóng gói xong thì bắn luôn
                // tín hiệu dựng Hoá đơn bán hàng — HD bắt buộc phải có SO trước,
                // nên đơn nhảy thẳng vào delivering dễ kẹt nếu chờ lần đổi
                // trạng thái kế tiếp.
                if (AccountantSyncMilestone::readyForInvoice($order)) {
                    CreateAccountantInvoiceJob::dispatch($order->id);
                }
            } else {
                Log::error('[AccountantSync] Sync failed.', [
                    'order_id' => $this->orderId,
                    'order_code' => $order->code,
                    'http_status' => $response->status(),
                    'response' => $body,
                ]);

                // Let the job retry
                $this->release($this->retryDelay());
            }
        } catch (\Throwable $exception) {
            Log::error('[AccountantSync] HTTP error.', [
                'order_id' => $this->orderId,
                'order_code' => $order->code,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    /**
     * Hết lượt thử lại — đơn KHÔNG có SO bên kế toán và sẽ không tự vào sổ nữa.
     *
     * Đây là dấu vết DUY NHẤT lần ra được tiền thiếu: `failed_jobs` chỉ chở payload
     * serialize + stack trace, không tra được theo mã đơn. Ghi ra kênh `important`
     * (giữ 60 ngày) vì kế toán phát hiện thiếu vào kỳ đối chiếu cuối tháng — quá 14
     * ngày của log chính là log đã xoay mất đúng lúc cần nhất.
     */
    public function failed(\Throwable $exception): void
    {
        try {
            Log::channel('important')->error('[AccountantSync] HẾT LƯỢT THỬ LẠI — đơn CHƯA lên sổ kế toán (không có SO). Chạy `orders:accountant-backlog` để dựng lại.', [
                'order_id' => $this->orderId,
                'order_code' => $this->orderCodeForLog(),
                'tries' => $this->tries,
                'error' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        } catch (\Throwable) {
            // `Job::fail()` KHÔNG bắt exception của `failed()`, nên ghi log mà ném là
            // kéo theo cả lượt xử lý của worker. Mà lý do ném thường LẠI LÀ sự cố log
            // hỏng quyền ghi — đúng thủ phạm ngày 05/09.
        }
    }

    /**
     * Độ trễ cho lượt thử kế tiếp, lấy đúng bậc thang `$backoff` mà queue worker dùng
     * cho nhánh ném exception (`Worker::calculateBackoff()`).
     *
     * Nhánh "kế toán trả không-ok" gọi `release()` với số giây TƯỜNG MINH nên không tự
     * hưởng `$backoff`. Hằng số 30 giây cũ khiến chính nhánh này — đúng nhánh của sự cố
     * HTTP 500 ngày 05/09 — có ngân sách ngắn hơn hẳn nhánh kia dù cùng `$tries`.
     */
    private function retryDelay(): int
    {
        $ladder = $this->backoff;

        return (int) ($ladder[max(1, $this->attempts()) - 1] ?? last($ladder));
    }

    /**
     * Mã đơn cho dòng log — `failed()` chỉ có `orderId`, mà người đọc log tra theo mã.
     */
    private function orderCodeForLog(): string
    {
        try {
            return (string) (Order::query()->whereKey($this->orderId)->value('code') ?? '?');
        } catch (\Throwable) {
            return '?';
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(Order $order): array
    {
        $orderUser = $order->user;
        $customer = $orderUser?->parentAccount ?? $orderUser;
        $placedBy = ($orderUser && $customer && $orderUser->id !== $customer->id) ? $orderUser : null;

        $items = [];
        foreach ($order->items as $item) {
            $breakdown = $item->display_size_breakdown;
            $hasBreakdown = is_array($breakdown) && ! empty($breakdown);

            $extraQty = (int) ($item->extra_quantity ?? 0);
            $extraPrice = (int) ($item->extra_image_price ?? 0);
            $extraTotal = 0;
            $extraDiscountTotal = 0;

            if ($hasBreakdown) {
                foreach ($breakdown as $sizeInfo) {
                    $sizeExtraQty = (int) ($sizeInfo['extra_quantity'] ?? 0);
                    $sizeExtraPrice = (int) ($sizeInfo['extra_image_price'] ?? 0);
                    $sizeExtraGross = (int) ($sizeInfo['extra_price_total'] ?? ($sizeExtraQty * $sizeExtraPrice));
                    $sizeExtraDiscount = (int) ($sizeInfo['extra_discount_total'] ?? 0);
                    // Khoản TĂNG trên ảnh vượt (kiểu `add_*`, khách chốt 2026-09-05) — phải
                    // CỘNG vì nó đã nằm trong `line_total`. Bỏ qua thì phần tăng bị dồn hết
                    // sang dòng sản phẩm: tổng chứng từ vẫn đúng nên không phép kiểm nào bắt
                    // được, chỉ có tỉ lệ "tiền hàng / phụ thu" sai. Đơn cũ không có khoá này
                    // → 0 → giữ nguyên hành vi cũ.
                    $sizeExtraIncrease = (int) ($sizeInfo['extra_increase_total'] ?? 0);

                    // Từ 2026-08-17 chiết khấu của khách ăn CẢ phụ thu ảnh vượt, nên số
                    // nằm trong `line_total` là phụ thu RÒNG. Trừ ra ngay tại đây, nếu
                    // không phép `line_total - phụ thu GỘP` sẽ đẩy dòng sản phẩm về 0 và
                    // dồn toàn bộ doanh thu sang dòng `PHU_THU_ANH` — tổng chứng từ vẫn
                    // đúng nên không phép kiểm nào bắt được, chỉ có tỉ lệ doanh thu sai.
                    // Đơn cũ không có khoá này → 0 → giữ nguyên hành vi cũ.
                    $extraTotal += max(0, $sizeExtraGross - $sizeExtraDiscount + $sizeExtraIncrease);
                    $extraDiscountTotal += $sizeExtraDiscount;
                }
            } else {
                $extraTotal = $extraQty > 0 && $extraPrice > 0 ? $extraQty * $extraPrice : 0;
            }

            // `line_total` là số tiền khách thực trả cho dòng này — nguồn sự thật duy nhất,
            // vì `order.total_amount` chính là tổng của nó (cộng phụ phí đơn gấp).
            $lineTotal = max(0, (int) ($item->line_total ?? 0));

            // Phụ thu ảnh vượt được TÁCH RA khỏi `line_total` thành dòng riêng, nên tự nó
            // không bao giờ được phép lớn hơn `line_total`. Hai số này đến từ hai nguồn độc
            // lập — cột `order_items.line_total` và JSON `display_size_breakdown` được tính
            // lại ngay tại đây — nên chỉ cần chúng lệch nhau (sửa tay dưới DB, một luồng ghi
            // breakdown mà quên ghi `line_total`, đơn cũ từ thời công thức khác) là phép trừ
            // cho ra số ÂM, kế toán trả 422 và đơn biến mất khỏi sổ trong im lặng.
            //
            // Kẹp phần phụ thu về đúng "phần chia được"; phần dư là dòng sản phẩm. Cả hai
            // đều >= 0 theo cấu trúc, và tổng của chúng vẫn đúng bằng `line_total`, nên BẤT
            // BIẾN VÀNG sum(items[].line_total) === order.total_amount còn nguyên. Đây là
            // đánh đổi có chủ ý: thà ghi đúng TỔNG tiền khách trả với tỉ lệ chia giữa
            // "tiền hàng / phụ thu" hơi lệch, còn hơn không ghi được doanh thu nào cả.
            $attributableExtra = min($extraTotal, $lineTotal);

            if ($attributableExtra !== $extraTotal) {
                Log::error('[AccountantSync] Phụ thu ảnh vượt lớn hơn tiền của dòng — dữ liệu dòng hàng không nhất quán, đã kẹp lại để đơn vẫn lên sổ.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'order_item_id' => $item->id,
                    'line_total' => $lineTotal,
                    'extra_total' => $extraTotal,
                    'capped_to' => $attributableExtra,
                ]);
            }

            $productLineTotal = $lineTotal - $attributableExtra;

            // Ngân sách còn lại để rải cho các dòng phụ thu bên dưới.
            $extraBudget = $attributableExtra;

            // Chỉ đồng bộ ghi chú in thật (kèm phụ thu/phụ kiện đã nối sẵn vào print_note).
            // Không fallback sang folder name (item notes) để tránh lặp lại tên sản phẩm thừa trên sổ kế toán.
            $notes = $item->print_note ?? '';
            if ($item->orientation) {
                $notes = trim($notes.' - Khổ: '.$item->orientation, ' -');
            }

            // ⚠️ Với kiểu TĂNG (`add_percent` / `add_fixed`), cột `discount_amount` chở ĐỘ
            // LỚN KHOẢN CỘNG chứ không phải khoản trừ (cột `unsigned` nên không mang dấu
            // được). Khai nó như chiết khấu là báo cho kế toán một khoản giảm giá KHÔNG hề
            // tồn tại, ngược hẳn thực tế. Tiền thật vẫn nằm đúng ở `line_total`.
            $discountTotal = CustomerProductDiscount::typeIsIncrease($item->discount_type)
                ? 0
                : (int) ($item->discount_amount ?? 0);
            $discountRate = $item->discount_type === CustomerProductDiscount::TYPE_PERCENT
                ? (float) $item->discount_value
                : 0.0;

            // `order_items.discount_amount` là chiết khấu của CẢ dòng (tiền hàng + phụ thu).
            // Rải đúng phần của mình cho từng dòng gửi đi, nếu không dòng sản phẩm sẽ khai
            // một khoản chiết khấu lớn hơn cả doanh thu của chính nó trên báo cáo kế toán.
            // Kế toán chỉ LƯU trường này (không trừ lại vào `amount`), nên đây thuần tuý là
            // chuyện khai báo cho đúng.
            //
            // Chỉ trừ đi phần chiết khấu THẬT SỰ được khai trên các dòng phụ thu bên dưới.
            // Cỡ nào bị chiết khấu ăn hết phụ thu (`sizeExtraTotal = 0`) thì dòng đó không
            // được phát ra, nên phần chiết khấu của nó phải ở lại dòng sản phẩm — nếu trừ
            // luôn thì khoản đó biến mất khỏi mọi dòng và báo cáo chiết khấu bên kế toán bị
            // hụt (tổng tiền vẫn đúng nên không phép kiểm nào bắt được).
            $goodsDiscountIndex = count($items);

            $items[] = [
                'product_code' => $item->product_code ?? '',
                'product_name' => $item->customSizeInvoiceName() ?? ($item->product_name ?? ''),
                // Tên để IN, không phải tên để ghi sổ: phần mềm kế toán vẫn lưu
                // `product_name` vào `item_name` (kế toán hay sửa tay ô đó), còn đây là
                // chuỗi hoá đơn khách đang đọc — hai tờ giấy của cùng một đơn phải ghi
                // giống nhau. `null` với mọi mặt hàng không phải BKTC ⇒ bên kia giữ
                // nguyên cách hiển thị cũ. Xem `OrderItem::frameSetInvoiceName()`.
                'display_name' => $item->frameSetInvoiceName(),
                'quantity' => (int) ($item->quantity ?? 1),
                'unit_price' => (int) ($item->base_price ?? 0),
                'line_total' => $productLineTotal,
                'price_stand' => (int) ($item->stand_price ?? 0),
                'price_box' => (int) ($item->box_price ?? 0),
                'price_lining' => (int) ($item->lining_price ?? 0),
                'discount_amount' => 0, // chốt lại sau vòng lặp phụ thu bên dưới
                'discount_rate' => $discountRate,
                'notes' => $notes ?: null,
            ];

            /** Tổng chiết khấu đã khai trên các dòng `PHU_THU_ANH` thực sự phát ra. */
            $declaredExtraDiscount = 0;

            if ($hasBreakdown) {
                foreach ($breakdown as $sizeInfo) {
                    $sizeExtraQty = (int) ($sizeInfo['extra_quantity'] ?? 0);
                    $sizeExtraPrice = (int) ($sizeInfo['extra_image_price'] ?? 0);
                    $sizeExtraDiscount = (int) ($sizeInfo['extra_discount_total'] ?? 0);

                    // Số RÒNG: `unit_price` vẫn là đơn giá gốc để kế toán đối chiếu bảng giá,
                    // còn `line_total` là tiền thật sau chiết khấu — chênh lệch khai ở
                    // `discount_amount` của chính dòng này. Khoản TĂNG cộng ngược lại, đối
                    // xứng với vòng tính `$extraTotal` ở trên (hai chỗ phải khớp nhau, nếu
                    // không `$extraBudget` kẹp mất đúng phần chênh).
                    $sizeExtraIncrease = (int) ($sizeInfo['extra_increase_total'] ?? 0);
                    $sizeExtraTotal = max(
                        0,
                        (int) ($sizeInfo['extra_price_total'] ?? ($sizeExtraQty * $sizeExtraPrice))
                            - $sizeExtraDiscount
                            + $sizeExtraIncrease
                    );

                    // Rải theo ngân sách còn lại: tổng các dòng phụ thu không được vượt phần
                    // đã tách khỏi `line_total` (xem $attributableExtra ở trên), nếu không
                    // tổng chứng từ sẽ lớn hơn tiền khách trả.
                    $sizeExtraTotal = max(0, min($sizeExtraTotal, $extraBudget));
                    $extraBudget -= $sizeExtraTotal;

                    if ($sizeExtraTotal > 0) {
                        $sizeLabel = "{$sizeInfo['width_cm']}x{$sizeInfo['height_cm']}";
                        $items[] = [
                            'product_code' => 'PHU_THU_ANH',
                            'product_name' => 'Phụ thu ảnh vượt cỡ '.$sizeLabel.' — '.($item->product_code ?? $item->product_name ?? ''),
                            'quantity' => $sizeExtraQty,
                            'unit_price' => $sizeExtraPrice,
                            'line_total' => $sizeExtraTotal,
                            'price_stand' => 0,
                            'price_box' => 0,
                            'price_lining' => 0,
                            'discount_amount' => $sizeExtraDiscount,
                            'discount_rate' => $discountRate,
                            'notes' => "Phụ thu {$sizeExtraQty} bản cỡ {$sizeLabel} × ".number_format($sizeExtraPrice, 0, ',', '.').'đ cho SP '.($item->product_code ?? ''),
                        ];

                        $declaredExtraDiscount += $sizeExtraDiscount;
                    }
                }
            } else {
                if ($extraBudget > 0) {
                    $items[] = [
                        'product_code' => 'PHU_THU_ANH',
                        'product_name' => 'Phụ thu ảnh vượt — '.($item->product_code ?? $item->product_name ?? ''),
                        'quantity' => $extraQty,
                        'unit_price' => $extraPrice,
                        'line_total' => $extraBudget,
                        'price_stand' => 0,
                        'price_box' => 0,
                        'price_lining' => 0,
                        'notes' => "Phụ thu {$extraQty} bản × ".number_format($extraPrice, 0, ',', '.').'đ cho SP '.($item->product_code ?? ''),
                    ];
                }
            }

            // Phần chiết khấu nào KHÔNG được dòng phụ thu nào khai thì ở lại dòng sản phẩm,
            // để tổng chiết khấu khai báo luôn đúng bằng `order_items.discount_amount`.
            $items[$goodsDiscountIndex]['discount_amount'] = max(0, $discountTotal - $declaredExtraDiscount);
        }

        // Phụ phí đơn gấp là khoản cấp ĐƠN HÀNG, không thuộc dòng hàng nào, nên
        // đi thành một dòng tổng hợp riêng đặt sau cùng. Kế toán tính tổng chứng
        // từ bằng SUM(các dòng) và bỏ qua order.total_amount, nên nếu không có
        // dòng này thì sổ kế toán sẽ hụt đúng bằng phụ phí mà không hề báo lỗi.
        $rushSurcharge = (int) ($order->rush_surcharge ?? 0);
        if ($rushSurcharge > 0) {
            $items[] = [
                'product_code' => 'PHU_THU_GAP',
                'product_name' => 'Phụ phí đơn gấp (10%)',
                'quantity' => 1,
                'unit_price' => $rushSurcharge,
                'line_total' => $rushSurcharge,
                'price_stand' => 0,
                'price_box' => 0,
                'price_lining' => 0,
                'notes' => 'Phụ phí đơn gấp 10% tổng tiền hàng: '.number_format($rushSurcharge, 0, ',', '.').'đ',
            ];
        }

        // BẤT BIẾN VÀNG: sum(items[].line_total) === order.total_amount.
        // Kế toán ghi sales_documents.total_amount = SUM(các dòng), nên bất biến
        // này chính là điều kiện "sổ kế toán khớp sổ bán hàng". Lệch = có khoản
        // tiền mới lọt lưới payload — cảnh báo ngay thay vì âm thầm sai số.
        // Vẫn gửi payload bình thường, không chặn sync.
        $linesTotal = array_sum(array_map(
            static fn (array $line): int => (int) $line['line_total'],
            $items
        ));
        $orderTotal = (int) $order->total_amount;

        if ($linesTotal !== $orderTotal) {
            Log::warning('[AccountantSync] Tổng các dòng lệch tổng đơn — kế toán sẽ ghi thiếu/thừa tiền.', [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'lines_total' => $linesTotal,
                'order_total_amount' => $orderTotal,
                'difference' => $linesTotal - $orderTotal,
                'rush_surcharge' => $rushSurcharge,
                'line_count' => count($items),
            ]);
        }

        $orderNotes = $order->notes;
        if ($placedBy) {
            $placedByLine = "NV đặt đơn: {$placedBy->name} (#{$placedBy->id})";
            $orderNotes = trim(($orderNotes ? $orderNotes."\n" : '').$placedByLine);
        }

        // "Tên lô hàng" khách nhập lúc tạo đơn (cùng nguồn với hoá đơn PDF của chính app này,
        // xem OrderController::show()) — kế toán muốn hiện lại trên "Diễn giải/ Ghi chú" của
        // HD in ra cho khách, vì tờ giấy đó không mang theo thông tin này.
        $coupleName = $order->couple_name
            ?: (trim(implode(' & ', array_filter([$order->groom_name, $order->bride_name]))) ?: null);

        return [
            'order' => [
                'code' => $order->code,
                'total_amount' => $orderTotal,
                'rush' => (bool) $order->rush,
                'rush_surcharge' => $rushSurcharge,
                'created_at' => $order->created_at?->toDateString() ?? now()->toDateString(),
                'delivery_address' => $order->delivery_address,
                'notes' => $orderNotes,
                'couple_name' => $coupleName,
                'payment_status' => $order->payment_status,
            ],
            'customer' => [
                'external_id' => $customer?->id ?? 0,
                // Mã đối tượng bên kế toán, admin điền tay vào hồ sơ khách. Có mã thì chứng
                // từ bám đúng partner sẵn có trong danh mục cũ; bỏ trống thì kế toán tự sinh
                // `KH-{external_id}` như trước — nhưng khách nào đã có trong danh mục sẽ bị
                // đẻ thêm partner thứ hai, xẻ đôi sổ công nợ.
                'code' => $customer?->customer_code,
                'name' => $customer?->name ?? 'Khách hàng',
                'phone' => $customer?->phone ?? null,
                'address' => $order->addressText(null)
                    ?: ($customer ? app(\App\Services\Accountant\CustomerPushService::class)->resolveAddress($customer) : null),
                'shop_name' => $customer?->shop_name ?: ($order->shop_name ?: ($customer?->name ?? null)),
                // Bên bán hàng là NGUỒN CHUẨN của MST (admin nhập vào hồ sơ khách, bắt buộc
                // để xác thực tài khoản), nên `OrderSyncService::resolveOrCreatePartner()`
                // ghi vào partner lúc tạo mới VÀ cập nhật khi số thay đổi.
                'tax_code' => $customer?->tax_code,
            ],
            'items' => $items,
        ];
    }
}
