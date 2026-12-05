<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\Order\OrderCollection;
use App\Http\Resources\Order\OrderResource;
use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\Order\AutoAssignFamiliarCarrierJob;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Jobs\Order\NotifyWorkshopOrderCancelJob;
use App\Jobs\PrintOrderReceiptJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\CustomerProductDiscount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\OrderScanItem;
use App\Models\OrderStatusLog;
use App\Models\Product;
use App\Models\User;
use App\Services\Material\MaterialConsumptionService;
use App\Services\Notifications\UserNotificationService;
use App\Services\Order\CounterPrintNoteService;
use App\Services\Order\Exceptions\OrderItemImagesMissingException;
use App\Services\Order\OrderConfirmationService;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderItemsUpdateService;
use App\Services\Order\PriorityCustomerService;
use App\Services\Order\ProductionStatusSync;
use App\Services\OrderRecognitionService;
use App\Support\AmountInWords;
use App\Support\CustomerPolicy;
use App\Support\ResolvesOriginalImage;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;
use Mike42\Escpos\Printer;
use Modules\User\Http\Requests\Order\OrderCancelRequest;
use Modules\User\Http\Requests\Order\OrderIdentifyRequest;
use Modules\User\Http\Requests\Order\OrderItemScanRequest;
use Modules\User\Http\Requests\Order\OrderPhotoScanRequest;
use Modules\User\Http\Requests\Order\OrderStoreRequest;
use Modules\User\Http\Requests\Order\OrderUpdateDeliveryRequest;
use Modules\User\Http\Requests\Order\OrderUpdateItemsRequest;
use Throwable;

class OrderController extends Controller
{
    use ResolvesOriginalImage;

    public function __construct(
        protected UserNotificationService $notifications,
        protected OrderRecognitionService $recognition,
        protected OrderCreationService $orderCreation,
        protected OrderItemsUpdateService $itemsUpdate,
    ) {}

    public function index(Request $request)
    {
        // ĐÃ GỠ nhánh `if ($request->ids) return $this->action(...)`.
        //
        // Nhánh đó biến `GET /v1/user/orders?ids=1,2,3&action=delete` thành lệnh
        // XOÁ CỨNG đơn hàng (bảng `orders` không có soft-delete), và `action()`
        // chỉ `whereIn('id', $ids)` — KHÔNG kiểm tra chủ sở hữu. Nghĩa là bất kỳ
        // khách nào đăng nhập cũng xoá được đơn của MỌI cửa hàng khác, chỉ bằng
        // một request GET. Khách không có nghiệp vụ nào cần xoá đơn — muốn bỏ đơn
        // thì dùng `POST orders/{id}/cancel` (có kiểm tra quyền + trạng thái đơn).

        $per_page = min((int) ($request->per_page ?? 20), 100);
        $page = $request->page ?? 1;
        $auth = $request->user();

        // `status=x` or `status[]=x&status[]=y`; every key must be a real status.
        $statuses = array_values(array_filter((array) $request->input('status')));
        Validator::make(['status' => $statuses], ['status.*' => ['string', Rule::in(Order::statusList())]])->validate();

        // `user` carries the priority-flag columns + `parentAccount` for `OrderCollection` (no query per row);
        // `items.*` relations are what `OrderItemResource` / `ProductResource` read.
        $query = Order::with([
            'items.product.category',
            'items.product.faceType',
            'items.product.frameGroup',
            'items.product.frameType',
            'items.printConfirmedByUser',
            'items.cncConfirmedByUser',
            'user:id,name,phone,shop_name,parent_user_id,is_priority_customer,is_priority_after_cutoff',
            'user.parentAccount',
            'deliveryProofs',
        ])
            ->withCount('items')
            ->keywords(urldecode($request->keywords))
            ->status($statuses)
            ->date($request->start_date, $request->end_date)
            // Default floats paused/cancelled orders first; `sort=newest` is plain newest-first.
            ->when($request->input('sort') !== 'newest', fn ($q) => $q->orderByRaw("CASE WHEN cancel_reason LIKE '%[TẠM DỪNG SỬA ĐƠN%' OR status = 'cancelled' THEN 0 ELSE 1 END ASC"))
            ->orderBy('id', 'DESC');

        if ($auth instanceof User) {
            $visibleIds = $auth->visibleOrderUserIds();
            if ($visibleIds !== null) {
                $query->whereIn('user_id', $visibleIds);
            }
        }

        $data = $query->paginate(
            $per_page,
            ['*'],
            'page',
            $page
        );

        return OrderCollection::collection($data);
    }

    public function store(OrderStoreRequest $request): JsonResponse
    {
        $auth = Auth::user();

        if ($auth->status !== User::ACTIVE) {
            return $this->apiResponse(false, 'Tài khoản của bạn chưa được kích hoạt. Vui lòng liên hệ quản trị viên để được phê duyệt.');
        }

        try {
            // Khách tự đặt: người đứng tên đơn cũng là người bấm tạo, và vẫn phải
            // nhận đủ thông báo như cũ nên KHÔNG bật silent.
            $order = $this->orderCreation->create($request->validated(), $auth, $auth);

            return $this->apiResponse(true, 'Tạo thành công', new OrderResource($order));
        } catch (OrderItemImagesMissingException $exception) {
            // Shape cũ, giữ nguyên từng khoá: form tạo đơn parse `errors.items[]`
            // để tô đỏ đúng ô sản phẩm còn thiếu ảnh.
            return response()->json([
                'status' => false,
                'message' => $exception->getMessage(),
                'errors' => [
                    'items' => $exception->itemErrors(),
                ],
                'result' => [],
            ], 422);
        } catch (Throwable $exception) {
            Log::error('[OrderStore] Resource creation failed', [
                'user_id' => Auth::id(),
                'exception' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $auth = Auth::user();

            $query = Order::with([
                'items.product',
                'items.photos',
                'items.printConfirmedByUser',
                'items.cncConfirmedByUser',
                'deliveryUser',
                'deliveryProofs.user',
                'statusLogs' => function ($query) {
                    $query->with('user:id,name')->orderBy('created_at');
                },
            ]);

            if ($auth instanceof User) {
                $visibleIds = $auth->visibleOrderUserIds();
                if ($visibleIds !== null) {
                    $query->whereIn('user_id', $visibleIds);
                }
            }

            $resource = $query->findOrFail($id);
            $this->ensureOrderPreviewsRestored($resource);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new OrderResource($resource));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    public function downloadInvoice(Request $request, $id)
    {
        $auth = Auth::user();

        $query = Order::with(['items.product.category', 'user']);

        if ($auth instanceof User) {
            $visibleIds = $auth->visibleOrderUserIds();
            if ($visibleIds !== null) {
                $query->whereIn('user_id', $visibleIds);
            }
        }

        try {
            $order = $query->findOrFail($id);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
        }

        // Hoá đơn cho KHÁCH xem được ngay từ lúc tạo đơn — không chờ QC.
        // Hoá đơn bán hàng bên phần mềm kế toán theo mốc riêng (`AccountantSyncMilestone`).
        //
        // Trừ đơn huỷ/hoàn trả thì không phát hành.
        if ($order->status === Order::STATUS_CANCELLED) {
            return $this->apiResponse(false, 'Đơn đã huỷ nên không phát hành hoá đơn.');
        }

        // Hoá đơn là thông tin tài chính của cửa hàng → CHỈ tài khoản chủ xem được.
        // Nhân viên (sub-account) tuy thấy đơn của shop nhưng không được xem giá trị
        // hoá đơn. Chặn ở server, không chỉ ẩn nút — nhân viên gõ thẳng URL vẫn bị chặn.
        if ($auth instanceof User && ! $auth->isOwnerAccount()) {
            return $this->apiResponse(false, 'Chỉ tài khoản chủ cửa hàng mới xem được hoá đơn.');
        }

        // Settings rows exist with value '' until an admin fills them, so `?:` (not a `??`
        // default) falls through to env: legal name, then the brand name as a last resort.
        $company = [
            'name' => get_setting_from_cache('company_name') ?: config('company.legal_name') ?: config('brand.name'),
            'address' => get_setting_from_cache('company_address') ?: config('company.address'),
            'phone' => get_setting_from_cache('company_phone') ?: '',
        ];

        $lines = $this->buildInvoiceLines($order);

        // "Cộng tiền hàng" là tổng cột "Thành tiền", và mọi con số trên bảng hàng hoá đều
        // là số RÒNG — đơn giá đã cộng khoản tăng / trừ chiết khấu riêng của khách
        // (khách chốt 2026-09-09). Vì vậy KHÔNG trừ chiết khấu lần nữa ở đây: bản cũ in đơn
        // giá GỘP nên phải trừ, nay trừ tiếp là trừ hai lần và "Tổng cộng" không ra.
        //
        // `$discountTotal` chỉ còn để IN RA cho khách biết đã được giảm bao nhiêu; nó không
        // tham gia phép cộng nào nữa.
        $subtotal = array_sum(array_column($lines, 'amount'));
        $discountTotal = array_sum(array_column($lines, 'discount'));
        $goodsTotal = $subtotal;
        $total = (int) ($order->total_amount ?? $goodsTotal);

        // Phụ phí đơn gấp nằm trong `total_amount` nhưng KHÔNG nằm ở dòng nào của
        // bảng hàng hoá → không in ra thì khách thấy "Cộng tiền hàng" và "Tổng cộng"
        // lệch nhau mà không có gì giải thích khoản chênh.
        //
        // Chỉ in khi con số khớp đúng phần chênh. Đơn cũ bị sửa items TRƯỚC bản vá
        // `updateItems()` hôm nay còn giữ `rush_surcharge` số cũ trong khi
        // `total_amount` đã rơi mất phụ phí; in thẳng ra sẽ thành hoá đơn cộng sai
        // (tiền hàng + phụ phí ≠ tổng cộng) — tệ hơn hẳn việc không in.
        $rushSurcharge = (int) ($order->rush_surcharge ?? 0);
        if ($rushSurcharge > 0 && $goodsTotal + $rushSurcharge !== $total) {
            $rushSurcharge = 0;
        }

        $customerName = $order->customer_name
            ?: $order->shop_name
            ?: $order->delivery_name
            ?: optional($order->user)->name
            ?: 'Khách hàng';
        $customerPhone = $order->customer_phone ?: $order->delivery_phone;
        // MST đọc từ hồ sơ khách tại thời điểm IN, không snapshot vào đơn: khách thường
        // đặt hàng trước rồi mới cung cấp MST để xuất hoá đơn, nên bản mới nhất mới đúng.
        // Đơn của nhân viên sub-account lấy MST của CHỦ SHOP — pháp nhân nằm ở đó.
        $orderUser = $order->user;
        $customerTaxCode = ($orderUser?->parentAccount ?? $orderUser)?->tax_code;
        $customerAddress = $this->buildInvoiceCustomerAddress($order);

        // "Tên lô hàng" trên hoá đơn = tên cô dâu & chú rể khách nhập lúc tạo đơn.
        // Đơn cũ chưa có `couple_name` thì ghép lại từ groom/bride (giống OrderResource).
        $coupleName = $order->couple_name
            ?: (trim(implode(' & ', array_filter([$order->groom_name, $order->bride_name]))) ?: null);

        $hidePrice = $request->boolean('no_price');
        // Mặc định đối với khách hàng là luôn đồng bộ công nợ cũ, trừ khi có chỉ định ẩn giá hoặc with_previous_debt=0
        $withPreviousDebt = $hidePrice ? false : ($request->has('with_previous_debt') ? $request->boolean('with_previous_debt') : true);

        $partnerCode = ($orderUser?->parentAccount ?? $orderUser)?->customer_code;
        $previousDebt = 0;

        if ($withPreviousDebt && ! empty($partnerCode)) {
            try {
                $token = config('services.accountant_sync.token', env('ACCOUNTANT_SYNC_TOKEN'));
                $url = config('brand.accountant_url').'/api/partner-statement?partner_code='.urlencode($partnerCode).'&date_from=2026-01-01&date_to='.date('Y-m-d');
                $response = Http::withoutVerifying()
                    ->withHeaders(['X-WORKSHOP-TOKEN' => $token])
                    ->timeout(5)
                    ->get($url);

                if ($response->successful()) {
                    $json = $response->json();
                    $rows = $json['result']['rows'] ?? [];
                    $closingBalance = (int) ($json['result']['totals']['closing_balance'] ?? 0);

                    // Kiểm tra xem đơn hàng này đã vào sổ kế toán chưa (kiểm tra cả description và doc_no)
                    $orderInRows = null;
                    foreach ($rows as $row) {
                        if (str_contains($row['description'] ?? '', $order->code) || str_contains($row['doc_no'] ?? '', $order->code)) {
                            $orderInRows = $row;
                            break;
                        }
                    }

                    if ($orderInRows) {
                        // Công nợ cũ tính đến trước đơn này
                        $previousDebt = (int) $orderInRows['balance'] - (int) $orderInRows['debit'] + (int) $orderInRows['credit'];
                    } else {
                        $previousDebt = $closingBalance;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('Lỗi lấy công nợ từ accountant: '.$e->getMessage());
                $previousDebt = 0;
            }
        }

        $currentOrderTotal = $total;
        $finalTotal = $withPreviousDebt ? ($previousDebt + $currentOrderTotal) : $currentOrderTotal;

        // dompdf `enable_remote` = false nên phải trỏ đường dẫn file thật (nằm trong
        // chroot = base_path()), không dùng URL. Thiếu file thì bỏ logo, không vỡ PDF.
        $logoPath = public_path('brand/logo-512.png');

        $pdf = Pdf::loadView('invoices.sales-invoice', [
            'order' => $order,
            'company' => $company,
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discountTotal' => $discountTotal,
            'showDiscount' => $request->boolean('show_discount'),
            'hidePrice' => $hidePrice,
            'withPreviousDebt' => $withPreviousDebt,
            'previousDebt' => $previousDebt,
            'rushSurcharge' => $rushSurcharge,
            'currentOrderTotal' => $currentOrderTotal,
            'total' => $finalTotal,
            'amountInWords' => AmountInWords::vnd($finalTotal),
            'customerName' => $customerName,
            'customerPhone' => $customerPhone,
            'customerAddress' => $customerAddress,
            'customerTaxCode' => $customerTaxCode,
            'coupleName' => $coupleName,
            'logoPath' => is_file($logoPath) ? $logoPath : null,
        ])->setPaper('a5', 'portrait');

        $filename = "hoa-don-{$order->code}.pdf";

        return $request->boolean('download')
            ? $pdf->download($filename)
            : $pdf->stream($filename);
    }

    /**
     * Dựng các dòng hàng của hoá đơn PDF.
     *
     * BỐ CỤC (khách chốt 2026-09-09): **mỗi sản phẩm đúng MỘT dòng đánh số**, và mọi khoản
     * phát sinh của nó nằm ở các **dòng phụ KHÔNG đánh số** ngay bên dưới (`is_detail`).
     * Trước bản này phần phát sinh đi thành dòng đánh số riêng mang tên lặp lại nguyên tên
     * sản phẩm ("Ảnh in thêm 25x35 — AB2535-10T-Da15 - 25x35 10TỜ"), đọc như hai mặt hàng
     * khác nhau trong khi thực chất là một.
     *
     * Ba bất biến, giữ NGUYÊN từ bản cũ vì chúng là thứ khiến khách cộng dọc cột nào cũng
     * khớp — dòng phụ cũng phải thoả:
     *   1. `quantity × unit_price === amount` cho TỪNG dòng (kể cả dòng phụ).
     *   2. `Σ(amount) − Σ(discount) === Σ(order_items.line_total)`.
     *   3. Không dòng nào âm.
     *
     * Cách chọn số lượng của dòng chính: thử lần lượt vài cách quy đổi rồi lấy cách ĐẦU
     * TIÊN thoả cả ba bất biến trên (`resolveItemLines()`). Không tin công thức mà chốt
     * bằng `line_total` thật, vì đơn cũ được tính theo các công thức đã đổi nhiều lần.
     *
     * @return array<int, array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}>
     */
    /**
     * Buyer address: the order's `address_line` + `province`, or the shop owner's default address
     * when both are empty. `delivery_address` is the carrier field, never part of this.
     * The line often already ends with the province, so it is printed only once.
     */
    private function buildInvoiceCustomerAddress(Order $order): string
    {
        $source = $order->addressSource($order->ownerHomeAddress());

        $line = rtrim(trim((string) $source?->address_line), ', ');
        $province = trim((string) $source?->province);

        return $province !== '' && mb_stripos($line, $province) !== false
            ? $line
            : implode(', ', array_filter([$line, $province]));
    }

    private function buildInvoiceLines(Order $order): array
    {
        $groups = [];
        $indexByKey = [];

        foreach ($order->items as $item) {
            [$main, $details] = $this->resolveItemLines($item);

            $key = implode('|', [$main['name'], $main['unit'], $main['unit_price']]);

            if (! isset($indexByKey[$key])) {
                $groups[] = ['main' => $main, 'details' => $details];
                $indexByKey[$key] = array_key_last($groups);

                continue;
            }

            $group = &$groups[$indexByKey[$key]];
            $group['main']['quantity'] += $main['quantity'];
            $group['main']['amount'] += $main['amount'];
            $group['main']['discount'] += $main['discount'];
            $group['details'] = $this->mergeInvoiceDetailLines([...$group['details'], ...$details]);
            unset($group);
        }

        $lines = [];

        foreach ($groups as $group) {
            $lines[] = $group['main'];

            foreach ($group['details'] as $detail) {
                $lines[] = $detail;
            }
        }

        return $lines;
    }

    /**
     * Một dòng đơn → dòng chính + các dòng phụ diễn giải của RIÊNG nó.
     *
     * Trả về hai phần tách bạch chứ không phải một mảng phẳng: `buildInvoiceLines()` phải
     * biết dòng phụ nào thuộc dòng chính nào để gộp cho đúng. Gộp phẳng thì chân đế của
     * sản phẩm B bị cộng vào chân đế của sản phẩm A rồi in ngay dưới A — đơn 2601GT có hai
     * bộ khung tự chọn khác cỡ, mỗi bộ một chân đế, in ra thành "chân đế ×2" nằm dưới bộ
     * thứ nhất còn bộ thứ hai thì không có chân đế nào.
     *
     * BA BỐ CỤC, thử theo thứ tự:
     *
     *  (C) **Bộ khung tự chọn: gộp TẤT CẢ vào một dòng** — S.L là số bộ, đơn giá là giá cả
     *      bộ. Dòng phụ duy nhất được phép là chân đế.
     *  (B) **Tách ảnh/tờ phát sinh ra dòng phụ** — S.L của dòng chính là số bộ (hàng bán
     *      theo bộ) hoặc số ảnh trong định mức (hàng bán lẻ).
     *  (A) **Gộp phát sinh vào S.L dòng chính** — chỉ dùng cho hàng bán lẻ và CHỈ KHI đơn
     *      giá phát sinh trùng đơn giá dòng chính. Trùng thì gộp là vô hại và đọc gọn hơn
     *      (đa số đơn rơi vào đây). Lệch mà vẫn gộp là bịa ra một đơn giá BÌNH QUÂN chưa
     *      từng có trong bảng giá: khách mua 1 ảnh 200.000 + 2 ảnh 140.000 sẽ đọc thành
     *      "3 ảnh × 160.000".
     *
     * Bố cục nào cũng phải chia hết (`S.L × Đơn giá = Thành tiền`) và tổng phải khớp
     * `line_total` từng đồng; không thoả thì rơi xuống bố cục sau, cuối cùng là S.L = 1
     * (mọi số tiền đều chia hết cho 1). Không tin công thức mà chốt bằng `line_total` thật,
     * vì đơn cũ được tính theo các công thức đã đổi nhiều lần.
     *
     * @return array{0: array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}, 1: array<int, array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}>}
     */
    private function resolveItemLines(OrderItem $item): array
    {
        $name = $this->invoiceItemName($item);
        $packageQuantity = max((int) ($item->quantity ?? 1), 1);
        $lineTotal = max((int) ($item->line_total ?? 0), 0);
        $isSetPriced = $this->isSetPricedInvoiceItem($item);
        $unit = $isSetPriced ? 'bộ' : 'chiếc';

        // ⚠️ Kiểu TĂNG (`add_percent` / `add_fixed`) dùng CHUNG cột `discount_amount` để chở
        // độ lớn khoản CỘNG — cột đó `unsigned` nên không mang dấu được. Đọc thẳng vào cột
        // "Chiết khấu" là in cho khách một khoản giảm giá không hề có. Khoản tăng đã nằm
        // sẵn trong `line_total` nên chỉ cần KHÔNG khai nó ở cột chiết khấu là tự đúng.
        $discount = CustomerProductDiscount::typeIsIncrease($item->discount_type)
            ? 0
            : max((int) ($item->discount_amount ?? 0), 0);

        $accessories = $this->resolveAccessoryDetailLines($item);
        $extras = $this->resolveExtraDetailLines($item);

        $accessoryNet = array_sum(array_column($accessories, 'amount'));
        $extraNet = array_sum(array_column($extras, 'amount'));
        $printedPhotos = $item->printedPhotoCount();
        $extraPrints = array_sum(array_column($extras, 'quantity'));
        $includedPrints = max($printedPhotos - $extraPrints, 1);

        // ── Bố cục (C): BỘ KHUNG TỰ CHỌN — đúng MỘT dòng, không dòng phụ ảnh ────────────
        // Khách chốt 2026-09-09: "BKTC luôn là 1 bộ cho nhiều khung bên trong", nên S.L là
        // SỐ BỘ và đơn giá là giá CẢ BỘ (đã tự cộng số ảnh × giá của từng cỡ bên trong).
        // Tách ảnh từng cỡ ra dòng phụ như hàng lẻ là hiểu sai mặt hàng: bộ 9 khung sẽ đọc
        // thành 4 dòng rời, trong khi khách đặt và trả tiền theo BỘ.
        if ($this->isCustomFrameSetItem($item)) {
            $stand = $this->resolveStandDetailLine($item);
            $standNet = $stand === null ? 0 : $stand['amount'];
            $setNet = $lineTotal - $standNet;

            if ($setNet >= 0 && $setNet % $packageQuantity === 0) {
                return [
                    $this->buildInvoiceMainLine($name, $unit, $packageQuantity, intdiv($setNet, $packageQuantity), $discount),
                    $stand === null ? [] : [$stand],
                ];
            }
        }

        // ── Bố cục (B): phát sinh đi thành dòng phụ ──────────────────────────────────────
        $mainNet = $lineTotal - $accessoryNet - $extraNet;
        $quantity = $isSetPriced ? $packageQuantity : $includedPrints;

        if ($mainNet >= 0 && $quantity >= 1 && $mainNet % $quantity === 0) {
            $unitPrice = intdiv($mainNet, $quantity);

            // ── Bố cục (A): gộp lại khi đơn giá phát sinh trùng đơn giá dòng chính ───────
            if (! $isSetPriced && $extras !== [] && $this->extrasSharePrice($extras, $unitPrice)) {
                return [
                    $this->buildInvoiceMainLine($name, $unit, $printedPhotos, $unitPrice, $discount),
                    $accessories,
                ];
            }

            return [
                $this->buildInvoiceMainLine($name, $unit, $quantity, $unitPrice, $discount),
                [...$accessories, ...$extras],
            ];
        }

        // Chiết khấu ăn sang phụ thu nhiều tới mức dòng chính không còn tiền (hoặc âm) —
        // lúc đó tách phát sinh ra dòng phụ là in cho khách nhiều tiền hơn thực thu. Bỏ hết
        // dòng phụ phát sinh, gộp mọi ảnh vào S.L dòng chính.
        $mainNet = $lineTotal - $accessoryNet;

        foreach ([$printedPhotos, $packageQuantity, 1] as $candidate) {
            if ($candidate >= 1 && $mainNet >= 0 && $mainNet % $candidate === 0) {
                return [
                    $this->buildInvoiceMainLine($name, $unit, $candidate, intdiv($mainNet, $candidate), $discount),
                    $accessories,
                ];
            }
        }

        // Lưới cuối: bỏ cả phụ kiện, dồn toàn bộ tiền thật về một dòng. Thà mất phần diễn
        // giải còn hơn in ra hoá đơn cộng sai.
        return [
            $this->buildInvoiceMainLine($name, $unit, 1, $lineTotal, $discount),
            [],
        ];
    }

    /**
     * @return array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}
     */
    private function buildInvoiceMainLine(
        string $name,
        string $unit,
        int $quantity,
        int $unitPrice,
        int $discount,
    ): array {
        return [
            'name' => $name,
            'unit' => $unit,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'amount' => $quantity * $unitPrice,
            'discount' => $discount,
            'is_detail' => false,
        ];
    }

    /**
     * Mọi dòng phát sinh có cùng đơn giá với dòng chính không — điều kiện để gộp được.
     *
     * @param  array<int, array{unit_price: int}>  $extras
     */
    private function extrasSharePrice(array $extras, int $unitPrice): bool
    {
        foreach ($extras as $extra) {
            if ($extra['unit_price'] !== $unitPrice) {
                return false;
            }
        }

        return true;
    }

    /**
     * Dòng phụ cho PHỤ KIỆN của một dòng đơn: hộp đựng, chân đế, lót album.
     *
     * Trước 09/09/2026 tiền phụ kiện bị cộng thẳng vào "Đơn giá" của dòng chính nên khách
     * không có cách nào biết vì đâu ảnh 175.000 lại thành 205.000. Tách ra dòng phụ thì
     * đơn giá dòng chính về đúng giá bảng giá, và mỗi khoản tự nhân ra tiền của nó.
     *
     * @return array<int, array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}>
     */
    private function resolveAccessoryDetailLines(OrderItem $item): array
    {
        $details = [];
        $packageQuantity = max((int) ($item->quantity ?? 1), 1);

        // Hộp đựng — số hộp KHÔNG suy từ `quantity`: hộp ảnh phóng đếm theo mỗi ảnh in ra
        // (khách chốt 2026-09-09), snapshot ở `order_items.box_quantity`.
        $boxPrice = (int) ($item->box_price ?? 0);
        if ($boxPrice > 0) {
            $details[] = $this->buildInvoiceDetailLine(
                $item->album_box_type === 'photo' ? 'Thêm hộp đựng' : 'Thêm hộp đựng album',
                'hộp',
                $item->boxQuantity(),
                $boxPrice
            );
        }

        $details[] = $this->resolveStandDetailLine($item);

        $liningPrice = (int) ($item->lining_price ?? 0);
        if ($liningPrice > 0) {
            $details[] = $this->buildInvoiceDetailLine('Thêm lót album', 'bộ', $packageQuantity, $liningPrice);
        }

        return array_values(array_filter($details));
    }

    /**
     * Dòng phụ "Thêm chân đế" — khoản phụ kiện DUY NHẤT được in dưới một bộ khung tự chọn
     * (khách chốt 2026-09-09: "ghi chú thì chỉ ghi chân đế thôi").
     *
     * Tiền chân đế tính theo SỐ BỘ, không theo số khung trong bộ — đúng như
     * `OrderCreationService`: `packageQuantity × (basePrice + standPrice + liningPrice)`.
     *
     * @return array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}|null
     */
    private function resolveStandDetailLine(OrderItem $item): ?array
    {
        $standPrice = (int) ($item->stand_price ?? 0);

        if ($standPrice < 1) {
            return null;
        }

        return $this->buildInvoiceDetailLine(
            'Thêm chân đế',
            'bộ',
            max((int) ($item->quantity ?? 1), 1),
            $standPrice
        );
    }

    /**
     * Dòng phụ cho ẢNH / TỜ VƯỢT ĐỊNH MỨC, tách theo từng cỡ.
     *
     * Nhãn theo loại hàng: album đếm bằng "tờ", còn lại bằng "ảnh" — đúng chữ khách dùng
     * khi đối chiếu ("thêm 3 tờ album", "thêm 2 ảnh").
     *
     * @return array<int, array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}>
     */
    private function resolveExtraDetailLines(OrderItem $item): array
    {
        $isAlbum = $item->isAlbum();
        $label = $isAlbum ? 'Thêm tờ album' : 'Thêm ảnh';
        $unit = $isAlbum ? 'tờ' : 'ảnh';
        $details = [];

        foreach ($this->resolveExtraImageGroups($item) as $group) {
            $details[] = $this->buildInvoiceDetailLine(
                $group['label'] !== '' ? $label.' '.$group['label'] : $label,
                $unit,
                $group['quantity'],
                $group['unit_price'],
                $group['discount'],
                $group['increase'],
            );
        }

        return array_values(array_filter($details));
    }

    /**
     * Một dòng phụ, đã chốt sẵn bất biến `quantity × unit_price === amount`.
     *
     * MỌI số ở đây là số RÒNG — đơn giá đã cộng khoản tăng / trừ chiết khấu của khách
     * (khách chốt 2026-09-09: "hiển thị đơn giá là đơn giá sau khi được áp giá, không được
     * hiện giá gốc"). Cột "Chiết khấu" của dòng để 0: khoản chiết khấu của cả dòng đơn được
     * khai MỘT LẦN ở dòng chính, thuần tuý để in ra dòng tổng — khai ở cả hai nơi là cộng
     * đôi trên bảng tổng.
     *
     * Phần lẻ không chia hết cho số lượng được cố ý BỎ LẠI cho dòng chính hấp thụ
     * (`$mainNet = $lineTotal − Σ amount dòng phụ`), nhờ vậy phép nhân của dòng phụ luôn
     * đúng mà tổng vẫn khớp `line_total` từng đồng.
     *
     * Trả `null` khi dòng phụ không còn tiền để in (chiết khấu ăn hết, hoặc đơn giá làm
     * tròn về 0) — tiền của nó ở lại dòng chính thay vì đẻ ra một dòng 0đ vô nghĩa.
     *
     * @return array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}|null
     */
    private function buildInvoiceDetailLine(
        string $name,
        string $unit,
        int $quantity,
        int $unitPrice,
        int $discount = 0,
        int $increase = 0,
    ): ?array {
        if ($quantity < 1) {
            return null;
        }

        $net = $quantity * $unitPrice - $discount + $increase;
        if ($net < $quantity) {
            return null;
        }

        $netUnitPrice = intdiv($net, $quantity);

        return [
            'name' => $name,
            'unit' => $unit,
            'quantity' => $quantity,
            'unit_price' => $netUnitPrice,
            'amount' => $netUnitPrice * $quantity,
            'discount' => 0,
            'is_detail' => true,
        ];
    }

    /**
     * Gộp các dòng phụ giống hệt nhau của CÙNG một nhóm sản phẩm.
     *
     * "Giống hệt" = cùng tên + cùng ĐVT + cùng đơn giá. Đơn giá phải khớp, nếu không dòng
     * gộp sẽ có `S.L × Đơn giá ≠ Thành tiền`.
     *
     * ⚠️ CHỈ gộp trong một nhóm. Gộp xuyên nhóm là đổi chủ sở hữu của khoản tiền: xem
     * docblock `resolveItemLines()`.
     *
     * @param  array<int, array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}>  $details
     * @return array<int, array{name: string, unit: string, quantity: int, unit_price: int, amount: int, discount: int, is_detail: bool}>
     */
    private function mergeInvoiceDetailLines(array $details): array
    {
        $merged = [];
        $indexByKey = [];

        foreach ($details as $detail) {
            $key = implode('|', [$detail['name'], $detail['unit'], $detail['unit_price']]);

            if (isset($indexByKey[$key])) {
                $target = &$merged[$indexByKey[$key]];
                $target['quantity'] += $detail['quantity'];
                $target['amount'] += $detail['amount'];
                $target['discount'] += $detail['discount'];
                unset($target);

                continue;
            }

            $merged[] = $detail;
            $indexByKey[$key] = array_key_last($merged);
        }

        return $merged;
    }

    /**
     * Tên hàng in cho khách — CHỈ tên sản phẩm, bỏ mọi mã kỹ thuật phía sau (khách chốt
     * 2026-09-09).
     *
     * `persistOrderItem()` ghép `products.name.' - '.buildSizeSummary()` vào
     * `order_items.product_name`, nên đuôi sau dấu " - " ĐẦU TIÊN luôn là phần cỡ do hệ
     * thống nối thêm, không phải tên khách cần đọc:
     *   "60X90 4K Viền Bạc - 60x90"            => "60X90 4K Viền Bạc"
     *   "AB2535-10T-Da15 - 25x35 10TỜ"         => "AB2535-10T-Da15"
     *   "T1 4K NK4B - T1 - 7 ảnh 15x21"        => "T1 4K NK4B"
     *
     * Cắt ở dấu " - " CÓ HAI DẤU CÁCH là an toàn: quét toàn danh mục 09/09/2026 thì
     * **0/2404** `products.name` chứa chuỗi đó (dấu gạch trong "AB2535-10T-Da15" không có
     * dấu cách nên không bị cắt nhầm). Đổi sang cắt dấu gạch trần là băng mất tên sản phẩm.
     */
    private function invoiceItemName(OrderItem $item): string
    {
        $bktcName = $this->resolveFrameSetInvoiceName($item);
        if ($bktcName !== null) {
            return $bktcName;
        }

        $customSizeName = $item->customSizeInvoiceName();
        if ($customSizeName !== null && $customSizeName !== '') {
            return $customSizeName;
        }

        $name = trim((string) ($item->product_name ?: optional($item->product)->name ?: ''));
        $separator = mb_strpos($name, ' - ');

        if ($separator === false) {
            return $name;
        }

        $shortened = trim(mb_substr($name, 0, $separator));

        return $shortened !== '' ? $shortened : $name;
    }

    /**
     * Bộ khung tự chọn → "BKTC 2a 20x30 - 3a 15x21 - 5a 13x18" (khách chốt 2026-09-09).
     *
     * Tên do `persistOrderItem()` ghép ra dài và đầy mã kỹ thuật:
     * "Bộ khung tự chọn: BKTC 13X18 4K NK3C (13x18), BKTC 15X21 4K NK3C (15x21), …".
     * Khách chỉ cần biết mỗi cỡ mấy ảnh.
     *
     * Luật đặt tên nằm ở `OrderItem::frameSetInvoiceName()` — dùng chung với payload đẩy
     * sang phần mềm kế toán để hai tờ giấy in cùng một đơn không ghi tên khác nhau.
     */
    private function resolveFrameSetInvoiceName(OrderItem $item): ?string
    {
        return $item->frameSetInvoiceName();
    }

    /**
     * Bộ khung TỰ CHỌN (BKTC) — khách tự ghép nhiều cỡ khung vào một bộ.
     *
     * Khác "Bộ khung T" (bộ dựng sẵn, một cỡ ảnh): BKTC không có sản phẩm nào trong danh
     * mục, `persistOrderItem()` dựng tên "Bộ khung tự chọn: …" tại chỗ nên KHÔNG tra được
     * qua `products` / `product_categories`.
     */
    private function isCustomFrameSetItem(OrderItem $item): bool
    {
        return str_starts_with((string) $item->product_name, 'Bộ khung tự chọn');
    }

    /**
     * Hàng bán theo BỘ: album, "Bộ khung T" (bộ dựng sẵn) và BKTC (bộ khung tự chọn).
     *
     * Với các loại này cột S.L là SỐ BỘ, còn ảnh/tờ vượt định mức đi thành dòng phụ riêng —
     * gộp vào S.L sẽ ra "13 bộ album" cho một quyển album 13 tờ.
     */
    private function isSetPricedInvoiceItem(OrderItem $item): bool
    {
        if ($item->isAlbum()) {
            return true;
        }

        $categoryName = mb_strtolower(trim((string) optional(optional($item->product)->category)->name));

        return str_contains($categoryName, 'bộ khung')
            || str_starts_with((string) $item->product_name, 'Bộ khung tự chọn');
    }

    /**
     * Gom số ảnh vượt của một dòng hàng theo từng đơn giá.
     *
     * Đơn nhiều cỡ (BKTC / bộ khung) tính ảnh vượt riêng cho từng cỡ với đơn giá khác
     * nhau, và hai cột phẳng `extra_quantity` / `extra_image_price` chỉ là số gộp nên
     * nhân lại sẽ ra sai tiền. Có `display_size_breakdown` thì luôn ưu tiên đọc nó.
     *
     * `discount` / `increase` là phần chiết khấu / khoản tăng ĐÃ ăn vào phụ thu của chính
     * cỡ đó (`extra_discount_total` / `extra_increase_total`, chốt 2026-08-17 và
     * 2026-09-05) — thiếu chúng thì dòng phụ khai số GỘP trong khi `line_total` giữ số
     * RÒNG, và phần chênh bị dồn hết sang dòng chính.
     *
     * @return array<int, array{quantity: int, unit_price: int, label: string, discount: int, increase: int}>
     */
    private function resolveExtraImageGroups(OrderItem $item): array
    {
        $groups = [];
        $breakdown = $item->display_size_breakdown;

        if (is_array($breakdown) && $breakdown !== []) {
            foreach ($breakdown as $sizeInfo) {
                $quantity = max((int) ($sizeInfo['extra_quantity'] ?? 0), 0);
                $unitPrice = (int) ($sizeInfo['extra_image_price'] ?? 0);

                if ($quantity > 0 && $unitPrice > 0) {
                    $width = (int) ($sizeInfo['width_cm'] ?? 0);
                    $height = (int) ($sizeInfo['height_cm'] ?? 0);

                    $groups[] = [
                        'quantity' => $quantity,
                        'unit_price' => $unitPrice,
                        'label' => ($width > 0 && $height > 0) ? sprintf('%dx%d', $width, $height) : '',
                        'discount' => max((int) ($sizeInfo['extra_discount_total'] ?? 0), 0),
                        'increase' => max((int) ($sizeInfo['extra_increase_total'] ?? 0), 0),
                    ];
                }
            }

            return $groups;
        }

        $quantity = max((int) ($item->extra_quantity ?? 0), 0);
        $unitPrice = (int) ($item->extra_image_price ?? 0);

        if ($quantity > 0 && $unitPrice > 0) {
            $groups[] = [
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'label' => '',
                'discount' => 0,
                'increase' => 0,
            ];
        }

        return $groups;
    }

    public function identify(OrderIdentifyRequest $request): JsonResponse
    {
        $auth = Auth::user();
        $visibleUserIds = $auth instanceof User ? $auth->visibleOrderUserIds() : null;
        $context = $this->recognitionLogContext($request, $visibleUserIds ?? []);

        Log::info('[OrderRecognition] identify.request', [
            ...$context,
            'input_type' => $request->filled('qr_payload') ? 'qr_payload' : 'image_file',
        ]);

        if ($request->filled('qr_payload')) {
            $qrPayload = (string) $request->input('qr_payload');
            $match = $this->resolveQrRecognition($qrPayload, $visibleUserIds);

            if (! $match) {
                Log::warning('[OrderRecognition] identify.qr.not_found', [
                    ...$context,
                    'qr_payload' => $qrPayload,
                ]);

                return $this->apiResponse(false, 'Không tìm thấy mã QR phù hợp.');
            }

            Log::info('[OrderRecognition] identify.qr.matched', [
                ...$context,
                'qr_payload' => $qrPayload,
                'match_method' => $match['match_method'] ?? null,
                'order_id' => $match['order_id'] ?? null,
                'item_id' => $match['item_id'] ?? null,
                'photo_id' => $match['photo_id'] ?? null,
            ]);

            return $this->apiResponse(true, 'Nhận diện thành công.', $match);
        }

        try {
            $file = $request->file('image_file');
            $rotateDeg = $request->integer('rotate', 0);
            $artifact = $this->recognition->extractFromUploadedFile($file, $rotateDeg);
            Log::info('[OrderRecognition] identify.extract.success', [
                ...$context,
                'original_filename' => $file?->getClientOriginalName(),
                'size_bytes' => $file?->getSize(),
                'mime_type' => $file?->getMimeType(),
                'qr_payload_count' => count($artifact['qr_payloads']),
                'image_fingerprint' => $this->maskFingerprint($artifact['image_fingerprint'] ?? null),
                'image_embedding_dimensions' => count($artifact['image_embedding'] ?? []),
                'width' => $artifact['width'] ?? null,
                'height' => $artifact['height'] ?? null,
                'normalized_width' => $artifact['normalized_width'] ?? null,
                'normalized_height' => $artifact['normalized_height'] ?? null,
                'photo_detected' => $artifact['photo_detected'] ?? false,
                'normalization_mode' => $artifact['normalization_mode'] ?? null,
            ]);
        } catch (Throwable $exception) {
            Log::error('[OrderRecognition] identify.extract.failed', [
                ...$context,
                'message' => $exception->getMessage(),
            ]);

            return $this->apiResponse(false, 'Không thể phân tích ảnh nhận diện: '.$exception->getMessage());
        }

        foreach ($artifact['qr_payloads'] as $qrPayload) {
            $match = $this->resolveQrRecognition($qrPayload, $visibleUserIds);
            if (! $match) {
                Log::info('[OrderRecognition] identify.image_qr.unmatched', [
                    ...$context,
                    'qr_payload' => $qrPayload,
                ]);

                continue;
            }

            $match['match_method'] = $match['photo_id'] ? 'image_qr_photo' : 'image_qr_group';
            $match['confidence'] = 1.0;
            $match['needs_manual_review'] = false;

            Log::info('[OrderRecognition] identify.image_qr.matched', [
                ...$context,
                'qr_payload' => $qrPayload,
                'match_method' => $match['match_method'],
                'order_id' => $match['order_id'] ?? null,
                'item_id' => $match['item_id'] ?? null,
                'photo_id' => $match['photo_id'] ?? null,
            ]);

            return $this->apiResponse(true, 'Nhận diện thành công.', $match);
        }

        if (empty($artifact['image_fingerprint']) && empty($artifact['image_embedding'])) {
            Log::warning('[OrderRecognition] identify.artifact.empty', $context);

            return $this->apiResponse(false, 'Không đọc được QR hoặc đặc trưng ảnh để nhận diện.');
        }

        $scopedEvaluation = $this->evaluateRecognitionByScope($request, $artifact, $visibleUserIds);
        $candidatePhotos = $scopedEvaluation['shortlist'];
        $evaluated = $scopedEvaluation['evaluated'];
        $searchScope = $scopedEvaluation['search_scope'];

        if (($evaluated['diagnostics']['candidate_count'] ?? 0) === 0 || $candidatePhotos->isEmpty()) {
            Log::warning('[OrderRecognition] identify.candidates.empty', [
                ...$context,
                'scoped_order_id' => $request->integer('order_id'),
                'search_scope' => $searchScope,
            ]);

            return $this->apiResponse(false, 'Chưa có dữ liệu nhận diện cho các đơn hàng khả dụng.');
        }

        Log::info('[OrderRecognition] identify.match.evaluated', [
            ...$context,
            'scoped_order_id' => $request->integer('order_id'),
            'search_scope' => $searchScope,
            ...$evaluated['diagnostics'],
        ]);

        $candidateResults = $this->buildCandidateRecognitionResults(
            $evaluated['diagnostics']['top_candidates'] ?? [],
            $candidatePhotos
        );

        $match = $evaluated['match'];
        if (! $match) {
            Log::warning('[OrderRecognition] identify.match.failed', [
                ...$context,
                'scoped_order_id' => $request->integer('order_id'),
                'search_scope' => $searchScope,
                ...$evaluated['diagnostics'],
                'candidate_result_count' => count($candidateResults),
            ]);

            $message = $candidateResults === []
                ? 'Không tìm thấy ảnh phù hợp trong đơn hàng.'
                : 'Không đủ tự tin để nhận diện tự động. Hãy chọn ảnh gần đúng nhất.';

            return $this->apiResponse(false, $message, [
                'candidates' => $candidateResults,
                'search_scope' => $searchScope,
                'diagnostics' => [
                    'search_scope' => $searchScope,
                    'failure_reason' => $evaluated['diagnostics']['failure_reason'] ?? null,
                    'best_confidence' => $evaluated['diagnostics']['best_confidence'] ?? null,
                    'best_siglip_score' => $evaluated['diagnostics']['best_siglip_score'] ?? null,
                    'candidate_count' => $evaluated['diagnostics']['candidate_count'] ?? 0,
                    'embedding_model' => $evaluated['diagnostics']['embedding_model'] ?? null,
                    'embedding_dimension' => $evaluated['diagnostics']['embedding_dimension'] ?? null,
                    'photo_detected' => $artifact['photo_detected'] ?? false,
                    'normalization_mode' => $artifact['normalization_mode'] ?? null,
                    'normalized_width' => $artifact['normalized_width'] ?? null,
                    'normalized_height' => $artifact['normalized_height'] ?? null,
                    'query_orientation' => $evaluated['query_orientation'] ?? ($artifact['query_orientation'] ?? null),
                    'normalized_preview_data_url' => $evaluated['normalized_preview_data_url']
                        ?? ($artifact['normalized_preview_data_url'] ?? null),
                ],
            ]);
        }

        $result = $this->buildPhotoRecognitionResult(
            $match['photo'],
            $match['match_method'],
            $match['confidence'],
            $match['needs_manual_review'],
        );

        Log::info('[OrderRecognition] identify.match.succeeded', [
            ...$context,
            'scoped_order_id' => $request->integer('order_id'),
            'search_scope' => $searchScope,
            'order_id' => $result['order_id'] ?? null,
            'item_id' => $result['item_id'] ?? null,
            'photo_id' => $result['photo_id'] ?? null,
            'match_method' => $result['match_method'] ?? null,
            'confidence' => $result['confidence'] ?? null,
            'needs_manual_review' => $result['needs_manual_review'] ?? null,
            ...$evaluated['diagnostics'],
        ]);

        $result['candidates'] = $candidateResults;
        $result['search_scope'] = $searchScope;
        $result['diagnostics'] = [
            'search_scope' => $searchScope,
            'candidate_count' => $evaluated['diagnostics']['candidate_count'] ?? 0,
            'best_siglip_score' => $evaluated['diagnostics']['best_siglip_score'] ?? null,
            'embedding_model' => $evaluated['diagnostics']['embedding_model'] ?? null,
            'embedding_dimension' => $evaluated['diagnostics']['embedding_dimension'] ?? null,
            'photo_detected' => $artifact['photo_detected'] ?? false,
            'normalization_mode' => $artifact['normalization_mode'] ?? null,
            'normalized_width' => $artifact['normalized_width'] ?? null,
            'normalized_height' => $artifact['normalized_height'] ?? null,
            'query_orientation' => $evaluated['query_orientation'] ?? ($artifact['query_orientation'] ?? null),
            'normalized_preview_data_url' => $evaluated['normalized_preview_data_url']
                ?? ($artifact['normalized_preview_data_url'] ?? null),
        ];

        return $this->apiResponse(true, 'Nhận diện thành công.', $result);
    }

    public function qr(string $code): JsonResponse
    {
        $auth = Auth::user();

        $query = Order::query()
            ->select(['id', 'code'])
            ->where('code', $code);

        if ($auth instanceof User) {
            $visibleIds = $auth->visibleOrderUserIds();
            if ($visibleIds !== null) {
                $query->whereIn('user_id', $visibleIds);
            }
        }

        $order = $query->first();

        if (! $order) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
        }

        $payload = $order->code;

        return $this->apiResponse(true, 'Lấy dữ liệu thành công', [
            'order_id' => $order->id,
            'order_code' => $order->code,
            'qr_payload' => $payload,
            'qr_url' => $this->buildQrUrl($payload),
        ]);
    }

    public function scanPhoto(OrderPhotoScanRequest $request): JsonResponse
    {
        $currentUser = Auth::user();
        if (! $currentUser instanceof User || $currentUser->is_staff !== User::IS_STAFF) {
            return response()->json(['status' => false, 'message' => 'Tài khoản của bạn không có quyền thực hiện thao tác xưởng.', 'result' => null], 403);
        }

        $code = (string) $request->input('code');

        $photo = OrderItemPhoto::query()
            ->with(['item.order'])
            ->where('code', $code)
            ->first();

        if (! $photo || ! $photo->item || ! $photo->item->order) {
            return $this->apiResponse(false, 'Không tìm thấy ảnh theo mã QR. Vui lòng kiểm tra lại mã đã in.');
        }

        $order = $photo->item->order;

        $scanItem = OrderScanItem::query()
            ->where('user_id', Auth::id())
            ->where('order_item_photo_id', $photo->id)
            ->first();

        $alreadyScanned = $scanItem !== null;

        if ($scanItem) {
            $scanItem->update([
                'scanned_at' => now(),
            ]);
        } else {
            $scanItem = OrderScanItem::create([
                'order_id' => $order->id,
                'order_item_photo_id' => $photo->id,
                'user_id' => Auth::id(),
                'scanned_at' => now(),
            ]);
        }

        if (! $alreadyScanned) {
            PrintOrderReceiptJob::dispatch($order->id, 'photo');
        }

        // Quét QR đơn con = tự xác nhận đủ In ấn + CNC cho đơn con đó.
        $this->autoConfirmOrderItem($photo->item);

        $progress = $this->getOrderScanProgress((int) $order->id, Auth::id());

        // Tự lên 'Đã kiểm tra' khi mọi đơn con đã xác nhận đủ (markOrderChecked tự kiểm tra điều kiện).
        $order->load('items');
        $this->syncProductionStatus($order);

        return $this->apiResponse(true, 'Quét thành công', [
            'order_id' => $order->id,
            'order_code' => $order->code,
            'item_id' => $photo->order_item_id,
            'photo' => [
                'id' => $photo->id,
                'code' => $photo->code,
                'sequence' => $photo->sequence,
                'filename' => $photo->filename,
                'scanned_at' => $scanItem?->scanned_at?->format('Y-m-d H:i:s'),
                'already_scanned' => $alreadyScanned,
            ],
            'progress' => $progress,
        ]);
    }

    public function scanItem(OrderItemScanRequest $request): JsonResponse
    {
        $code = (string) $request->input('code');
        $payload = $this->parseOrderItemPayload($code);

        $currentUser = Auth::user();
        if (! $currentUser instanceof User || $currentUser->is_staff !== User::IS_STAFF) {
            return response()->json(['status' => false, 'message' => 'Tài khoản của bạn không có quyền thực hiện thao tác xưởng.', 'result' => null], 403);
        }

        $userDepts = $currentUser->getProductionDepartments();
        $explicitAction = $currentUser->isAdminOrSuperAdmin() ? $request->input('action') : null; // 'complete', 'deliver', hoặc 'print' (chỉ Admin/Super-Admin)

        // Quầy (counter) role hands orders over; an 'In' (printing) role never delivers. Roles only: no username or role-name guessing.
        // Shippers never get here (`forbid.shipper`), so a delivery scan is always the Quầy/admin hand-over to `delivering`.
        $isDeliveryStaff = $explicitAction === 'deliver' || (! $currentUser->isIn() && $currentUser->isDeliveryStaff());

        $isProductionWorker = ! $isDeliveryStaff && $explicitAction !== 'print' && (! empty($userDepts) || $explicitAction === 'complete');

        Log::info('[SCAN_DEBUG] scanItem called', [
            'code' => $code,
            'user_id' => $currentUser?->id,
            'username' => $currentUser?->username,
            'userDepts' => $userDepts,
            'action' => $explicitAction,
        ]);

        // TRƯỜNG HỢP 1: QUÉT MÃ ĐƠN HÀNG TRỰC TIẾP (ví dụ: 2602IZ hoặc #2602IZ)
        if (! $payload) {
            $cleanCode = ltrim(trim($code), '#');
            $cleanCode = $this->normalizeCorruptedOrderCode($cleanCode);
            $order = Order::with([
                'items.product',
                'items.cncConfirmedByUser',
                'items.printConfirmedByUser',
            ])
                ->where('code', $cleanCode)
                ->first();

            if (! $order) {
                return $this->apiResponse(false, 'Mã QR không đúng định dạng. Vui lòng quét mã tem <mã đơn>-ITEM<id> hoặc mã đơn hàng.');
            }

            // Đơn chờ thanh toán: không in / sản xuất / giao — chặn trước mọi lượt ghi (cùng chốt với walkTo).
            if ($order->requiresPaymentConfirmation()) {
                return $this->apiResponse(false, Order::PAYMENT_HOLD_MESSAGE);
            }

            // GIAO HÀNG / QUẦY XÁC NHẬN GIAO THÀNH CÔNG (QUÉT MÃ ĐƠN TỔNG)
            if ($isDeliveryStaff) {
                if ($order->status === Order::STATUS_DELIVERED) {
                    $this->checkAndAutoConfirmBeforeDeliveryScan($order);
                    $deliveredAtStr = $order->delivered_at ? $order->delivered_at->format('H:i d/m/Y') : '';
                    $this->ensureAccountantSyncedAndInvoiced($order);

                    return $this->apiResponse(false, "Đơn hàng #{$order->code} đã được xác nhận giao thành công trước đó".($deliveredAtStr ? " lúc {$deliveredAtStr}" : '').'.', [
                        'order_id' => $order->id,
                        'order_code' => $order->code,
                        'is_already_delivered' => true,
                    ]);
                }
                if ($order->status === Order::STATUS_CANCELLED) {
                    return $this->apiResponse(false, "Đơn hàng #{$order->code} đã bị huỷ trước đó. Không thể xác nhận giao.");
                }

                // Quầy/admin quét = BÀN GIAO cho shipper (`delivering`); the shipper's own
                // "Xác nhận giao" (admin delivery-proof route) is what sets `delivered`.
                if ($order->status === Order::STATUS_DELIVERING) {
                    $this->checkAndAutoConfirmBeforeDeliveryScan($order);
                    $this->ensureAccountantSyncedAndInvoiced($order);

                    return $this->apiResponse(
                        false,
                        "Đơn hàng #{$order->code} đã được quét chuyển sang Đang giao trước đó. Không thể quét lại lần 2.",
                        $this->deliveryScanResult($order, $order->items->first()?->id ?? 0, $order->items->first()?->status, [], true),
                    );
                }

                $this->checkAndAutoConfirmBeforeDeliveryScan($order);

                $this->applyDeliveryScan($order, $currentUser, 'quét QR');

                // Đồng bộ tức thời sang Kế toán (SO + HD) để hoá đơn hiện ngay bên trang kế toán
                $this->ensureAccountantSyncedAndInvoiced($order);

                return $this->apiResponse(
                    true,
                    "Đơn hàng #{$order->code} đã chuyển sang Đang giao.",
                    $this->deliveryScanResult($order, $order->items->first()?->id ?? 0, $order->items->first()?->status, [], false),
                );
            }

            if ($isProductionWorker || $explicitAction === 'complete') {
                $deptItems = $order->items->filter(function ($it) use ($userDepts, $currentUser) {
                    if (empty($userDepts) || ($currentUser && $currentUser->isAdminOrSuperAdmin())) {
                        return true;
                    }

                    return in_array($it->getDepartment(), $userDepts, true);
                });

                $deptNamesMap = [
                    'go' => 'Khâu 1: Gỗ / 4K',
                    'khung_t' => 'Khâu 3: Khung T',
                    'album' => 'Khâu 2: Album',
                ];
                $deptNames = array_map(fn ($d) => $deptNamesMap[$d] ?? $d, $userDepts);
                $deptNamesStr = ! empty($deptNames) ? implode(' & ', $deptNames) : 'khâu của bạn';

                if ($deptItems->isEmpty()) {
                    return $this->apiResponse(false, "Đơn hàng #{$order->code} không có sản phẩm nào thuộc {$deptNamesStr}!");
                }

                $unconfirmed = $deptItems->filter(fn ($it) => $it->cnc_confirmed_by === null && $it->status !== OrderItem::STATUS_PRODUCED);

                if ($unconfirmed->isEmpty()) {
                    return $this->apiResponse(false, "Tất cả sản phẩm thuộc {$deptNamesStr} trong đơn #{$order->code} đã được xác nhận hoàn thành trước đó.");
                }

                foreach ($unconfirmed as $it) {
                    $it->cnc_confirmed_by = Auth::id();
                    $it->cnc_confirmed_at = now();
                    $it->status = OrderItem::STATUS_PRODUCED;
                    $it->save();
                }

                $order->load('items');
                $totalItems = $order->items->count();
                $producedItems = $order->items->filter(fn ($it) => (bool) $it->cnc_confirmed_by || $it->status === OrderItem::STATUS_PRODUCED)->count();

                if ($producedItems >= $totalItems) {
                    (new ProductionStatusSync)->walkTo($order, Order::STATUS_PRODUCED, "Đã hoàn thành toàn bộ {$totalItems}/{$totalItems} sản phẩm (quét mã đơn)");

                    // Đủ 100% sản phẩm theo đơn đặt hàng -> đồng bộ SO và phát hành ngay HĐ sang kế toán
                    $this->ensureAccountantSyncedAndInvoiced($order);
                } else {
                    (new ProductionStatusSync)->walkTo($order, Order::STATUS_IN_PRODUCTION, "Đã in/chuẩn bị sản xuất (Tiến độ: {$producedItems}/{$totalItems} sản phẩm)");
                }

                return $this->apiResponse(true, 'Xác nhận hoàn thành '.$unconfirmed->count()." sản phẩm thuộc {$deptNamesStr} thành công! Tiến độ: {$producedItems}/{$totalItems} sản phẩm.", [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'order_status' => $order->status,
                    'item_id' => $unconfirmed->first()?->id ?? 0,
                    'item_status' => OrderItem::STATUS_PRODUCED,
                    'progress' => "{$producedItems}/{$totalItems}",
                    'is_order_completed' => ($producedItems >= $totalItems),
                    'is_production_worker' => true,
                    'should_print' => false,
                    'images' => [],
                    'total_images' => 0,
                ]);
            }

            // Nhân viên in quét mã đơn: xác nhận in cho toàn bộ sản phẩm và in phiếu POS
            foreach ($order->items as $it) {
                if (! $it->print_confirmed_by) {
                    $it->print_confirmed_by = Auth::id();
                    $it->print_confirmed_at = now();
                    if ($it->status !== OrderItem::STATUS_PRODUCED) {
                        $it->status = OrderItem::STATUS_IN_PRODUCTION;
                    }
                    $it->save();
                }
            }

            (new ProductionStatusSync)->walkTo($order, Order::STATUS_IN_PRODUCTION, 'Đã in phiếu sản xuất và chuyển sang khâu sản xuất');

            PrintOrderReceiptJob::dispatch($order->id, 'item');

            return $this->apiResponse(true, 'Đã in phiếu sản xuất và chuyển đơn sang khâu sản xuất.', [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'order_status' => $order->status,
                'item_id' => $order->items->first()?->id ?? 0,
                'item_status' => OrderItem::STATUS_IN_PRODUCTION,
                'images' => [],
                'total_images' => 0,
                'is_production_worker' => false,
                'should_print' => true,
            ]);
        }

        // TRƯỜNG HỢP 2: QUÉT MÃ ĐƠN CON DẠNG <mã đơn>-ITEM<id>
        $fullItem = OrderItem::with([
            'order',
            'product',
            'cncConfirmedByUser',
            'printConfirmedByUser',
        ])
            ->where('id', $payload['item_id'])
            ->whereHas('order', function ($query) use ($payload) {
                $query->where('code', $payload['order_code']);
            })
            ->first();

        if (! $fullItem || ! $fullItem->order) {
            return $this->apiResponse(false, 'Không tìm thấy sản phẩm phù hợp với mã QR này. Vui lòng kiểm tra lại mã đã in.');
        }

        $order = $fullItem->order;
        if ($order->requiresPaymentConfirmation()) {
            return $this->apiResponse(false, Order::PAYMENT_HOLD_MESSAGE);
        }
        $itemDept = $fullItem->getDepartment();

        $images = collect($fullItem->images ?? [])
            ->filter(static fn ($image) => is_string($image) && trim($image) !== '')
            ->values()
            ->all();

        // GIAO HÀNG / QUẦY XÁC NHẬN GIAO THÀNH CÔNG (QUÉT MÃ TEM SẢN PHẨM)
        if ($isDeliveryStaff) {
            if ($order->status === Order::STATUS_DELIVERED) {
                $this->checkAndAutoConfirmBeforeDeliveryScan($order);
                $deliveredAtStr = $order->delivered_at ? $order->delivered_at->format('H:i d/m/Y') : '';
                $this->ensureAccountantSyncedAndInvoiced($order);

                return $this->apiResponse(false, "Đơn hàng #{$order->code} đã được xác nhận giao thành công trước đó".($deliveredAtStr ? " lúc {$deliveredAtStr}" : '').'.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'is_already_delivered' => true,
                ]);
            }
            if ($order->status === Order::STATUS_CANCELLED) {
                return $this->apiResponse(false, "Đơn hàng #{$order->code} đã bị huỷ trước đó. Không thể xác nhận giao.");
            }

            if ($order->status === Order::STATUS_DELIVERING) {
                $this->checkAndAutoConfirmBeforeDeliveryScan($order);
                $this->ensureAccountantSyncedAndInvoiced($order);

                return $this->apiResponse(
                    false,
                    "Đơn hàng #{$order->code} đã được quét chuyển sang Đang giao trước đó. Không thể quét lại lần 2.",
                    $this->deliveryScanResult($order, $fullItem->id, $fullItem->status, $images, true),
                );
            }

            $this->checkAndAutoConfirmBeforeDeliveryScan($order);

            $this->applyDeliveryScan($order, $currentUser, 'quét mã tem sản phẩm');

            // Đồng bộ tức thời sang Kế toán (SO + HD) để hoá đơn hiện ngay bên trang kế toán
            $this->ensureAccountantSyncedAndInvoiced($order);

            return $this->apiResponse(
                true,
                "Đơn hàng #{$order->code} đã chuyển sang Đang giao.",
                $this->deliveryScanResult($order, $fullItem->id, $fullItem->fresh()?->status ?? $fullItem->status, $images, false),
            );
        }

        // PHÂN BIỆT CÁC LUỒNG QUÉT CÒN LẠI:
        // 1. Thợ sản xuất (tài khoản thuộc khâu Gỗ, Khung T, Album): quét QR trên phiếu để xác nhận hoàn thành sản phẩm (KHÔNG IN PHIẾU).
        // 2. Nhân viên In (hoặc Admin): quét QR để in phiếu sản xuất và chuyển sản phẩm sang 'Đã in / Chuẩn bị SX'.
        if ($isProductionWorker || $explicitAction === 'complete') {
            // === KHÂU SẢN XUẤT XÁC NHẬN HOÀN THÀNH ===

            // 1. Kiểm tra quyền khâu (nếu là thợ sản xuất có phòng ban)
            if ($currentUser && ! $currentUser->canConfirmDepartment($itemDept)) {
                return $this->apiResponse(
                    false,
                    "Sản phẩm này thuộc {$fullItem->getDepartmentName()}, tài khoản {$currentUser->username} ({$currentUser->name}) không được quyền xác nhận!"
                );
            }

            // 2. Chống quét trùng / Đảo ngược trạng thái
            if ($fullItem->cnc_confirmed_by !== null || $fullItem->status === OrderItem::STATUS_PRODUCED) {
                $who = $fullItem->cncConfirmedByUser?->name ?? 'nhân viên xưởng';
                $when = $fullItem->cnc_confirmed_at ? $fullItem->cnc_confirmed_at->format('H:i d/m/Y') : '';

                return $this->apiResponse(
                    false,
                    "Sản phẩm này đã được {$who} xác nhận hoàn thành".($when ? " lúc {$when}" : '').'. Không thể thao tác lại.'
                );
            }

            // 3. Cập nhật hoàn thành sản phẩm
            $fullItem->cnc_confirmed_by = Auth::id();
            $fullItem->cnc_confirmed_at = now();
            $fullItem->status = OrderItem::STATUS_PRODUCED;
            $fullItem->save();

            // 4. Kiểm tra trạng thái đơn tổng
            $order->load('items');
            $totalItems = $order->items->count();
            $producedItems = $order->items->filter(fn ($it) => (bool) $it->cnc_confirmed_by || $it->status === OrderItem::STATUS_PRODUCED)->count();

            if ($producedItems >= $totalItems) {
                // Đủ 100% sản phẩm đã xong -> đi từng bước tới 'Đã sản xuất'
                (new ProductionStatusSync)->walkTo($order, Order::STATUS_PRODUCED, "Đã hoàn thành toàn bộ {$totalItems}/{$totalItems} sản phẩm");

                // Đủ 100% sản phẩm theo đơn đặt hàng -> đồng bộ SO và phát hành ngay HĐ sang kế toán
                $this->ensureAccountantSyncedAndInvoiced($order);
            } else {
                // Chưa hoàn thành hết (ví dụ 1/3, 2/3) -> Đơn hàng VẪN Ở 'Đã in / Chuẩn bị SX'
                (new ProductionStatusSync)->walkTo($order, Order::STATUS_IN_PRODUCTION, "Đã in/chuẩn bị sản xuất (Tiến độ: {$producedItems}/{$totalItems} sản phẩm)");
            }

            return $this->apiResponse(true, "Xác nhận hoàn thành sản phẩm thành công! Tiến độ: {$producedItems}/{$totalItems} sản phẩm.", [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'order_status' => $order->status,
                'item_id' => $fullItem->id,
                'item_status' => $fullItem->status,
                'progress' => "{$producedItems}/{$totalItems}",
                'is_order_completed' => ($producedItems >= $totalItems),
                'is_production_worker' => true,
                'should_print' => false,
                'images' => $images,
                'total_images' => count($images),
            ]);
        }

        // === KHÂU IN XÁC NHẬN VÀ IN PHIẾU SẢN XUẤT ===
        $isAlreadyPrinted = $fullItem->print_confirmed_by !== null;

        if (! $isAlreadyPrinted) {
            $fullItem->print_confirmed_by = Auth::id();
            $fullItem->print_confirmed_at = now();
            if ($fullItem->status !== OrderItem::STATUS_PRODUCED) {
                $fullItem->status = OrderItem::STATUS_IN_PRODUCTION;
            }
            $fullItem->save();

            // Chuyển đơn sang 'Đã in / Chuẩn bị SX'
            $order->load('items');
            (new ProductionStatusSync)->walkTo($order, Order::STATUS_IN_PRODUCTION, 'Đã in phiếu sản xuất và chuyển sang khâu sản xuất');
        }

        // In phiếu sản xuất POS-80
        PrintOrderReceiptJob::dispatch($order->id, 'item');

        $msg = $isAlreadyPrinted
            ? 'Phiếu sản xuất đã được in trước đó.'
            : 'Đã in phiếu sản xuất và chuyển sang khâu sản xuất.';

        return $this->apiResponse(true, $msg, [
            'order_id' => $order->id,
            'order_code' => $order->code,
            'order_status' => $order->status,
            'item_id' => $fullItem->id,
            'item_status' => $fullItem->status,
            'already_printed' => $isAlreadyPrinted,
            'images' => $images,
            'total_images' => count($images),
            'is_production_worker' => false,
            'should_print' => true,
        ]);
    }

    /**
     * Quét QR đơn con = xác nhận đủ In ấn + CNC (idempotent: giữ người/giờ đã tích trước).
     */
    private function autoConfirmOrderItem(OrderItem $item): void
    {
        $item->print_confirmed_by ??= Auth::id();
        $item->print_confirmed_at ??= now();
        $item->cnc_confirmed_by ??= Auth::id();
        $item->cnc_confirmed_at ??= now();
        $item->status = OrderItem::STATUS_PRODUCED;

        if ($item->isDirty()) {
            $item->save();
        }
    }

    /**
     * Đồng bộ trạng thái theo tích xác nhận của hai bộ phận. Đi qua TỪNG mốc
     * một (Đã in → Đang sản xuất → Đã sản xuất), không nhảy cóc.
     */
    private function syncProductionStatus(Order $order): void
    {
        (new ProductionStatusSync)->sync($order);
    }

    /**
     * Mark every unfinished item of this order as produced (CNC-confirmed by the scanner) and walk
     * the order status forward before a delivery scan. It never blocks the scan.
     */
    private function checkAndAutoConfirmBeforeDeliveryScan(Order $order): void
    {
        $order->loadMissing('items.product');
        $autoConfirmedAny = false;

        foreach ($order->items as $it) {
            if (! $it->cnc_confirmed_by || $it->status !== OrderItem::STATUS_PRODUCED) {
                $it->cnc_confirmed_by = $it->cnc_confirmed_by ?? Auth::id();
                $it->cnc_confirmed_at = $it->cnc_confirmed_at ?? now();
                $it->status = OrderItem::STATUS_PRODUCED;
                $it->save();
                $autoConfirmedAny = true;
            }
        }

        if ($autoConfirmedAny) {
            $order->load('items.product');
            $this->syncProductionStatus($order);
        }

        if (! in_array($order->status, [Order::STATUS_PRODUCED, Order::STATUS_DELIVERING, Order::STATUS_DELIVERED], true)) {
            $this->syncProductionStatus($order);
        }
    }

    /**
     * Quầy/admin delivery scan: hand the order over (`delivering`), keep the shipper already
     * assigned, else assign the scanner. Unfinished items are marked produced.
     */
    private function applyDeliveryScan(Order $order, ?User $currentUser, string $via): void
    {
        $order->loadMissing('items.product');
        foreach ($order->items as $it) {
            if (! $it->cnc_confirmed_by || $it->status !== OrderItem::STATUS_PRODUCED) {
                $it->cnc_confirmed_by = $it->cnc_confirmed_by ?? Auth::id();
                $it->cnc_confirmed_at = $it->cnc_confirmed_at ?? now();
                $it->status = OrderItem::STATUS_PRODUCED;
                $it->save();
            }
        }

        $order->status = Order::STATUS_DELIVERING;
        $order->delivery_user_id ??= Auth::id();
        $order->save();

        OrderStatusLog::create([
            'order_id' => $order->id,
            'status' => $order->status,
            'user_id' => Auth::id(),
            'note' => "Nhân viên Quầy ({$currentUser?->name}) {$via}, bàn giao đơn cho shipper (Đang giao).",
        ]);

        // Khi nhân viên quầy quét mã QR sang Đang giao (`delivering`), đặt lịch sau 1 tiếng (60 phút)
        // nếu khách nằm trong danh sách "Khách hàng xe quen" thì tự động gán số xe có sẵn và chuyển sang Đã giao.
        AutoAssignFamiliarCarrierJob::dispatch($order->id)
            ->delay(now()->addHour());
    }

    /**
     * Payload trả về cho trang quét sau một lượt quét giao hàng.
     *
     * @param  list<string>  $images
     * @return array<string, mixed>
     */
    private function deliveryScanResult(Order $order, int $itemId, ?string $itemStatus, array $images, bool $alreadyDelivering): array
    {
        return [
            'order_id' => $order->id,
            'order_code' => $order->code,
            'order_status' => $order->status,
            'item_id' => $itemId,
            'item_status' => $itemStatus,
            'progress' => 'Đang giao — chờ shipper xác nhận',
            'is_delivering' => true,
            'is_already_delivering' => $alreadyDelivering,
            'is_order_completed' => true,
            'is_production_worker' => false,
            'should_print' => false,
            'images' => $images,
            'total_images' => count($images),
        ];
    }

    private function ensureAccountantSyncedAndInvoiced(Order $order): void
    {
        if (! config('services.accountant_sync.enabled', false)) {
            return;
        }

        $order->refresh()->load('items');
        if (! $order->hasReachedProduced()) {
            return;
        }

        try {
            // Bước 1: Đẩy SO sang kế toán nếu chưa có
            if ($order->accountant_synced_at === null) {
                SyncOrderToAccountantJob::dispatchSync($order->id);
                $order->refresh()->load('items');
            }

            // Bước 2: Chỉ dựng Hoá đơn bán hàng (HD) khi đã kết thúc ĐỦ 100% sản phẩm theo đúng đơn đặt hàng
            if ($order->accountant_synced_at !== null && $order->isReadyForAccountantInvoice()) {
                if ($order->accountant_invoiced_at === null) {
                    CreateAccountantInvoiceJob::resetInvoicedFlag($order);
                    CreateAccountantInvoiceJob::dispatchSync($order->id);
                }
            }
        } catch (Throwable $e) {
            Log::error('[scanItem] Lỗi đồng bộ tức thời kế toán: '.$e->getMessage(), [
                'order_id' => $order->id,
                'order_code' => $order->code,
            ]);

            // Fallback sang queue nếu lệnh đồng bộ trực tiếp gặp sự cố kết nối
            SyncOrderToAccountantJob::dispatch($order->id);
            if ($order->isReadyForAccountantInvoice()) {
                CreateAccountantInvoiceJob::dispatch($order->id);
            }
        }
    }

    public function scanHistory(): JsonResponse
    {
        $userId = Auth::id();

        $scanSubQuery = OrderScanItem::query()
            ->select('order_id')
            ->selectRaw('MAX(scanned_at) as last_scanned_at')
            ->selectRaw('COUNT(*) as scanned_count')
            ->where('user_id', $userId)
            ->groupBy('order_id');

        $totalImagesSubQuery = OrderItemPhoto::query()
            ->selectRaw('COUNT(*)')
            ->join(
                'order_items',
                'order_items.id',
                '=',
                'order_item_photos.order_item_id'
            )
            ->whereColumn('order_items.order_id', 'orders.id');

        $rows = Order::query()
            ->joinSub($scanSubQuery, 'scan_items', function ($join) {
                $join->on('scan_items.order_id', '=', 'orders.id');
            })
            ->select([
                'orders.id',
                'orders.code',
                'scan_items.last_scanned_at',
                'scan_items.scanned_count',
            ])
            ->selectSub($totalImagesSubQuery, 'total_images')
            ->orderByDesc('scan_items.last_scanned_at')
            ->get();

        $payload = $rows->map(function ($row) {
            $lastScannedAt = $row->last_scanned_at
                ? Carbon::parse($row->last_scanned_at)->format('Y-m-d H:i:s')
                : null;

            return [
                'order_id' => $row->id,
                'order_code' => $row->code,
                'last_scanned_at' => $lastScannedAt,
                'scanned_count' => (int) $row->scanned_count,
                'total_images' => (int) $row->total_images,
            ];
        })->values();

        return $this->apiResponse(true, 'Lấy dữ liệu thành công', $payload);
    }

    public function scanItems($id): JsonResponse
    {
        $order = $this->resolveCustomerOwnedOrder(request(), (int) $id);
        if (! $order) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
        }

        $scanItems = OrderScanItem::query()
            ->with(['photo:id,code,sequence,filename,order_item_id'])
            ->where('order_id', $order->id)
            ->where('user_id', Auth::id())
            ->orderByDesc('scanned_at')
            ->get();

        $payload = $scanItems->map(static function (OrderScanItem $scanItem) {
            $photo = $scanItem->photo;

            return [
                'photo_id' => $scanItem->order_item_photo_id,
                'item_id' => $photo?->order_item_id,
                'code' => $photo?->code,
                'sequence' => $photo?->sequence,
                'filename' => $photo?->filename,
                'scanned_at' => $scanItem->scanned_at?->format('Y-m-d H:i:s'),
            ];
        })->values();

        return $this->apiResponse(true, 'Lấy dữ liệu thành công', $payload);
    }

    public function cancel(OrderCancelRequest $request, $id): JsonResponse
    {
        try {
            $order = Order::query()
                ->where('user_id', Auth::id())
                ->findOrFail($id);

            if (! $request->user()->can('cancel', $order)) {
                return $this->apiResponse(false, 'Không thể hủy đơn: đơn đã chuyển sang xử lý.');
            }

            $order->fill([
                'status' => Order::STATUS_CANCELLED,
                'cancel_reason' => $request->validated('cancel_reason'),
            ]);
            $order->save();

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => Order::STATUS_CANCELLED,
                'user_id' => Auth::id(),
                'note' => 'Khách hủy đơn: '.$request->validated('cancel_reason'),
            ]);

            $cancelReason = $request->validated('cancel_reason');
            CounterPrintNoteService::createOrderCancellationNote(
                order: $order,
                actorType: 'customer',
                reason: $cancelReason
            );

            // D2: files already went to the workshop/AI machine: tell it (queued) and alert staff.
            if ($order->ai_dispatched_at !== null) {
                $customerName = $this->resolveWorkshopCustomerName($order);
                NotifyWorkshopOrderCancelJob::dispatch($order->id, $customerName);
                $this->triggerAdminOrderAlert(
                    $order,
                    'ORDER_CANCEL',
                    'critical',
                    "KHÁCH HỦY ĐƠN #{$order->code} ({$customerName})",
                    "Khách hàng {$customerName} vừa HỦY ĐƠN #{$order->code} (đơn đã gửi sang máy xưởng/AI). Hệ thống đang gửi lệnh hủy sang máy xưởng; Bộ phận In và Sản xuất kiểm tra và dừng tay đơn này!"
                );
            }

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Đã hủy đơn hàng.', new OrderResource($order));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Khách bấm "Xác nhận xử lý ngay": đưa đơn chưa đẩy AI vào xử lý ngay. Đơn thường đã
     * được đẩy ngay lúc tạo nên đây gần như luôn no-op (StartOrderProcessingJob idempotent).
     * Chốt chặn nằm ở `OrderConfirmationService` (`created` + chưa đẩy AI).
     */
    public function confirmNow(OrderConfirmationService $confirmation, $id): JsonResponse
    {
        try {
            $order = Order::query()
                ->where('user_id', Auth::id())
                ->findOrFail($id);

            // Luật "đơn nào được xác nhận" và việc xoá mốc giữ chỗ nằm trong service.
            // `runNow`: chạy điểm vào xử lý
            // ngay trong request (job con compose/recognition/receipt vẫn async).
            if (! $confirmation->confirm($order, runNow: true)) {
                return $this->apiResponse(false, 'Đơn đã được đưa vào xử lý hoặc không còn ở trạng thái chờ.');
            }

            $order->refresh()->load(['items.product']);

            // Không báo thông tin chờ thanh toán/công nợ lên phía khách hàng (nhân viên tự liên lạc).
            $message = 'Đã xác nhận, đơn được đưa vào xử lý ngay.';

            return $this->apiResponse(true, $message, new OrderResource($order));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xác nhận thất bại: '.$exception->getMessage());
        }
    }

    public function updateItems(OrderUpdateItemsRequest $request, $id): JsonResponse
    {
        DB::beginTransaction();

        try {
            $order = Order::with(['items.product'])
                ->where('user_id', Auth::id())
                ->findOrFail($id);

            if (! $request->user()->can('update', $order)) {
                DB::rollBack();

                return $this->apiResponse(false, 'Không thể sửa đơn: đơn đã chuyển sang xử lý.');
            }

            // Chiết khấu tính theo KHÁCH (tài khoản chủ shop) chứ không theo người
            // đang đăng nhập: nhân viên sửa đơn hộ cửa hàng vẫn phải ra đúng giá cũ.
            $owner = $order->user ?? Auth::user();
            $customer = $owner->parentAccount ?? $owner;

            // Thân xử lý đã chuyển sang `OrderItemsUpdateService` để luồng sửa đơn
            // của ADMIN (`Modules\Admin\...\OrderController::updateItems()`) dùng
            // CHUNG đúng một bản, không thể lệch nhau về cách tính tiền.
            // Guard quyền/sở hữu ở trên GIỮ NGUYÊN — service không tự kiểm quyền.
            $consumedSources = [];
            $result = $this->itemsUpdate->apply($order, $request->input('items', []), $customer, $owner, $consumedSources);

            if (! $result['ok']) {
                DB::rollBack();

                return $this->apiResponse(false, $result['message']);
            }

            if (
                $order->status === Order::STATUS_CREATED
                && $order->ai_dispatched_at === null
                && ! $order->payment_required_before_production
                && (
                    Order::isSampleOrderPayload([], $request->input('items', []))
                    || CustomerPolicy::for($customer)->exceedsDebtLimit((int) $order->fresh()->total_amount, (int) $order->id)
                )
            ) {
                $order->forceFill(['payment_required_before_production' => true])->save();
            }

            DB::commit();

            $this->itemsUpdate->purgeConsumedDraftSources($consumedSources);

            try {
                if ($order->status === Order::STATUS_PRINTING) {
                    app(MaterialConsumptionService::class)->recalculateConsumptionOnOrderUpdated($order, $request->user());
                }
            } catch (Throwable $matEx) {
                Log::warning('[UserOrderUpdateItems] Lỗi tính lại tiêu hao vật tư đơn #'.$order->code.': '.$matEx->getMessage());
            }

            GenerateOrderRecognitionArtifactsJob::dispatch($order->id);

            // Đồng bộ file khách đã sửa đi đủ qua các bước tiếp theo của hệ thống:
            if (! $order->is_paused_editing && ! $order->requiresPaymentConfirmation()) {
                if ($order->ai_dispatched_at === null && $order->status === Order::STATUS_CREATED) {
                    // Đơn mới chưa dispatch AI -> dispatch để đưa đơn qua AI composer & upscaler
                    ComposeOrderImagesJob::dispatch($order);
                } elseif ($order->ai_dispatched_at !== null) {
                    // Đơn đã từng dispatch AI -> kích hoạt đồng bộ delta để cập nhật file mới sang máy AI & xưởng in
                    try {
                        $this->syncDeltaToAiAfterDirectUpdate($order);
                    } catch (Throwable $syncErr) {
                        Log::warning('[UserOrderUpdateItems] Lỗi đồng bộ delta sang AI: '.$syncErr->getMessage());
                    }
                }
            }

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Cập nhật thành công', new OrderResource($order));
        } catch (ModelNotFoundException $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function updateDelivery(OrderUpdateDeliveryRequest $request, $id): JsonResponse
    {
        try {
            $order = Order::query()
                ->where('user_id', Auth::id())
                ->findOrFail($id);

            if (! $request->user()->can('update', $order)) {
                return $this->apiResponse(false, 'Không thể sửa đơn: đơn đã chuyển sang xử lý.');
            }

            $payload = [
                'delivery_name' => $request->input('delivery_name'),
                'couple_name' => $request->input('couple_name'),
                'bride_name' => $request->input('bride_name'),
                'groom_name' => $request->input('groom_name'),
                'delivery_phone' => $request->input('delivery_phone'),
                'delivery_address' => $request->input('delivery_address'),
                'delivery_notes' => $request->input('delivery_notes'),
                'expected_delivery_at' => $request->input('expected_delivery_at'),
                'notes' => $request->input('notes'),
            ];

            if ($request->has('rush')) {
                $newRush = $request->boolean('rush');

                // Chỉ tính lại phụ phí khi trạng thái gấp THỰC SỰ thay đổi. Tránh
                // trường hợp sửa thông tin giao hàng của một đơn cũ lại vô tình bị
                // áp phụ phí mới dựa trên số đơn gấp đã dùng ở thời điểm hiện tại.
                if ($newRush !== (bool) $order->rush) {
                    // Idempotent: trừ phụ phí cũ ra khỏi tổng để lấy subtotal gốc,
                    // rồi áp lại theo trạng thái rush mới.
                    $subtotal = (int) $order->total_amount - (int) $order->rush_surcharge;
                    $surcharge = 0;
                    if ($newRush) {
                        $used = $order->user->rushUsedThisMonth($order->id);
                        if ($used >= $order->user->rush_limit) {
                            $surcharge = (int) round($subtotal * Order::RUSH_SURCHARGE_RATE);
                        }
                    }
                    $payload['rush'] = $newRush;
                    $payload['rush_surcharge'] = $surcharge;
                    $payload['total_amount'] = $subtotal + $surcharge;
                }
            }

            if ($request->has('color_test')) {
                $payload['color_test'] = $request->boolean('color_test');
            }

            if ($request->has('split_delivery')) {
                $payload['split_delivery'] = $request->boolean('split_delivery');
            }

            $order->fill($payload);
            $customerForPolicy = $order->user?->parentAccount ?? $order->user;
            if (
                $order->status === Order::STATUS_CREATED
                && $order->ai_dispatched_at === null
                && ! $order->payment_required_before_production
                && (
                    Order::isSampleOrderPayload($payload)
                    || ($customerForPolicy && CustomerPolicy::for($customerForPolicy)->exceedsDebtLimit((int) $order->total_amount, (int) $order->id))
                )
            ) {
                $order->payment_required_before_production = true;
            }
            $order->save();

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Cập nhật thành công', new OrderResource($order));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $artifact
     * @param  array<int, int>|null  $visibleUserIds
     * @return array{
     *     evaluated: array{match: array<string, mixed>|null, diagnostics: array<string, mixed>},
     *     shortlist: Collection<int, OrderItemPhoto>,
     *     candidate_count: int,
     *     search_scope: string
     * }
     */
    private function evaluateRecognitionByScope(
        OrderIdentifyRequest $request,
        array $artifact,
        ?array $visibleUserIds
    ): array {
        $orderId = $request->integer('order_id') ?: null;
        if ($orderId !== null) {
            $res = $this->evaluateRecognitionInWindow($artifact, $visibleUserIds, $orderId, null, null, $request);

            return [...$res, 'search_scope' => 'order:'.$orderId];
        }

        $filterMode = (string) $request->input('filter_mode', '');
        $filterDate = $request->input('filter_date');
        $filterMonth = $request->input('filter_month');

        if (($filterMode === 'date' || is_string($filterDate)) && is_string($filterDate) && trim($filterDate) !== '') {
            $from = Carbon::parse($filterDate)->startOfDay();
            $to = Carbon::parse($filterDate)->endOfDay();
            $res = $this->evaluateRecognitionInWindow($artifact, $visibleUserIds, null, $from, $to, $request);

            return [...$res, 'search_scope' => 'date:'.$from->toDateString()];
        }

        if (($filterMode === 'month' || is_string($filterMonth)) && is_string($filterMonth) && trim($filterMonth) !== '') {
            $from = Carbon::createFromFormat('Y-m', trim($filterMonth))->startOfMonth();
            $to = Carbon::createFromFormat('Y-m', trim($filterMonth))->endOfMonth();
            $res = $this->evaluateRecognitionInWindow($artifact, $visibleUserIds, null, $from, $to, $request);

            return [...$res, 'search_scope' => 'month:'.trim($filterMonth)];
        }

        if ($filterMode === '7days') {
            $from = now()->subDays(7)->startOfDay();
            $res = $this->evaluateRecognitionInWindow($artifact, $visibleUserIds, null, $from, null, $request);

            return [...$res, 'search_scope' => 'recent_7_days'];
        }

        if ($filterMode === '14days') {
            $from = now()->subDays(14)->startOfDay();
            $res = $this->evaluateRecognitionInWindow($artifact, $visibleUserIds, null, $from, null, $request);

            return [...$res, 'search_scope' => 'recent_14_days'];
        }

        // App mobile / default recent mode:
        // Tier 1: Search in recent 3 days
        $tier1From = now()->subDays(3)->startOfDay();
        $tier1 = $this->evaluateRecognitionInWindow($artifact, $visibleUserIds, null, $tier1From, null, $request);

        $tier1Match = $tier1['evaluated']['match'] ?? null;
        $tier1Confidence = (float) ($tier1Match['confidence'] ?? 0.0);
        $tier1NeedsReview = (bool) ($tier1Match['needs_manual_review'] ?? true);

        if ($tier1Match !== null && $tier1Confidence >= 0.82 && ! $tier1NeedsReview) {
            return [...$tier1, 'search_scope' => 'recent_3_days'];
        }

        // Tier 2: Expand by +2 preceding days
        $tier2From = now()->subDays(5)->startOfDay();
        $tier2To = $tier1From->copy()->subSecond();
        $tier2 = $this->evaluateRecognitionInWindow($artifact, $visibleUserIds, null, $tier2From, $tier2To, $request);

        $combinedCandidateCount = $tier1['candidate_count'] + $tier2['candidate_count'];
        $combinedScoredCount = (int) ($tier1['evaluated']['diagnostics']['scored_count'] ?? 0)
            + (int) ($tier2['evaluated']['diagnostics']['scored_count'] ?? 0);

        if ($tier1Match === null && $tier2['evaluated']['match'] !== null && $tier1['shortlist']->isEmpty()) {
            $tier2['evaluated']['diagnostics']['candidate_count'] = $combinedCandidateCount;
            $tier2['evaluated']['diagnostics']['scored_count'] = $combinedScoredCount;
            $tier2['candidate_count'] = $combinedCandidateCount;

            return [...$tier2, 'search_scope' => 'expanded_plus_2_days'];
        }

        $mergedShortlist = $tier1['shortlist']
            ->merge($tier2['shortlist'])
            ->unique('id')
            ->values();

        if ($combinedCandidateCount === 0 && $visibleUserIds !== null) {
            $fallback = $this->evaluateRecognitionInWindow(
                $artifact,
                $visibleUserIds,
                null,
                null,
                $tier2From->copy()->subSecond(),
                $request
            );

            return [...$fallback, 'search_scope' => 'fallback_user_history'];
        }

        $mergedEval = $this->recognition->rerankShortlistWithVisualFeatures(
            $artifact,
            $mergedShortlist,
            fn (OrderItemPhoto $photo) => $this->resolveRecognitionAbsoluteFilePath($photo),
            12
        );
        $mergedEval['diagnostics']['candidate_count'] = $combinedCandidateCount;
        $mergedEval['diagnostics']['scored_count'] = $combinedScoredCount;

        $this->ensureTopCandidatePreviewsRestored(
            $mergedEval['diagnostics']['top_candidates'] ?? [],
            $mergedShortlist
        );

        $tier1Ids = $tier1['shortlist']->pluck('id')->all();
        $matchedPhotoId = $mergedEval['match']['photo']->id ?? null;
        $scopeLabel = 'expanded_5_days';
        if ($mergedEval['match'] !== null) {
            $scopeLabel = ($matchedPhotoId !== null && in_array($matchedPhotoId, $tier1Ids, true))
                ? 'recent_3_days'
                : 'expanded_plus_2_days';
        }

        return [
            'evaluated' => $mergedEval,
            'shortlist' => $mergedShortlist,
            'candidate_count' => $combinedCandidateCount,
            'search_scope' => $scopeLabel,
        ];
    }

    /**
     * @param  array<string, mixed>  $artifact
     * @param  array<int, int>|null  $visibleUserIds
     * @return array{
     *     evaluated: array{match: array<string, mixed>|null, diagnostics: array<string, mixed>},
     *     shortlist: Collection<int, OrderItemPhoto>,
     *     candidate_count: int
     * }
     */
    private function evaluateRecognitionInWindow(
        array $artifact,
        ?array $visibleUserIds,
        ?int $orderId = null,
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?OrderIdentifyRequest $request = null
    ): array {
        $orderQuery = Order::query()->select('id');
        if ($visibleUserIds !== null) {
            $orderQuery->whereIn('user_id', $visibleUserIds);
        }
        if ($orderId) {
            $orderQuery->where('id', $orderId);
        }
        if ($from !== null) {
            $orderQuery->where('created_at', '>=', $from);
        }
        if ($to !== null) {
            $orderQuery->where('created_at', '<=', $to);
        }

        $customerFilter = trim((string) ($request?->input('customer_filter', '') ?? ''));
        if ($customerFilter !== '') {
            $like = '%'.$customerFilter.'%';
            $orderQuery->where(function ($q) use ($like) {
                $q->where('code', 'like', $like)
                    ->orWhere('customer_name', 'like', $like)
                    ->orWhere('shop_name', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like);
            });
        }

        $itemQuery = OrderItem::query()->whereIn('order_id', $orderQuery);

        $sizeFilter = trim((string) ($request?->input('size_filter', '') ?? ''));
        if ($sizeFilter !== '' && strtolower($sizeFilter) !== 'all') {
            $normalizedSize = strtolower(str_replace(' ', '', $sizeFilter));
            if (preg_match('/^(\d+)x(\d+)$/', $normalizedSize, $mSize)) {
                $w = (int) $mSize[1];
                $h = (int) $mSize[2];
                $itemQuery->where(function ($q) use ($w, $h, $sizeFilter) {
                    $q->where(function ($sub) use ($w, $h) {
                        $sub->where('width_cm', $w)->where('height_cm', $h);
                    })->orWhere(function ($sub) use ($w, $h) {
                        $sub->where('width_cm', $h)->where('height_cm', $w);
                    })->orWhereLike('pricing_size_label', '%'.$sizeFilter.'%')
                        ->orWhere('product_name', 'like', '%'.$sizeFilter.'%');
                });
            } else {
                $itemQuery->where(function ($q) use ($sizeFilter) {
                    $q->whereLike('pricing_size_label', '%'.$sizeFilter.'%')
                        ->orWhere('product_name', 'like', '%'.$sizeFilter.'%');
                });
            }
        }

        $itemIds = $itemQuery->pluck('id')->all();

        if ($itemIds === []) {
            $evaluated = $this->recognition->matchImageWithDiagnostics($artifact, collect());
            $evaluated['diagnostics']['candidate_count'] = 0;
            $evaluated['diagnostics']['scored_count'] = 0;

            return [
                'evaluated' => $evaluated,
                'shortlist' => collect(),
                'candidate_count' => 0,
            ];
        }

        $query = OrderItemPhoto::query()
            ->select([
                'id',
                'order_item_id',
                'code',
                'group_qr_payload',
                'sequence',
                'filename',
                'image_fingerprint',
                'image_embedding',
            ])
            ->whereIn('order_item_id', $itemIds)
            ->where(function ($q) {
                $q->whereNotNull('image_fingerprint')
                    ->orWhereNotNull('image_embedding');
            });

        $totalCandidateCount = 0;
        $totalScoredCount = 0;
        /** @var array<int, OrderItemPhoto> $shortlistById */
        $shortlistById = [];

        $query->chunkById(2500, function (Collection $chunk) use (
            $artifact,
            &$totalCandidateCount,
            &$totalScoredCount,
            &$shortlistById
        ) {
            $totalCandidateCount += $chunk->count();
            $chunkEval = $this->recognition->matchImageWithDiagnostics($artifact, $chunk, 24);
            $totalScoredCount += (int) ($chunkEval['diagnostics']['scored_count'] ?? 0);

            $chunkMap = $chunk->keyBy('id');
            foreach ($chunkEval['diagnostics']['top_candidates'] ?? [] as $topCand) {
                $pid = (int) ($topCand['photo_id'] ?? 0);
                if ($pid > 0 && $chunkMap->has($pid)) {
                    $shortlistById[$pid] = $chunkMap->get($pid);
                }
            }

            if (isset($chunkEval['match']['photo']) && $chunkEval['match']['photo'] instanceof OrderItemPhoto) {
                $matchedPhoto = $chunkEval['match']['photo'];
                $shortlistById[$matchedPhoto->id] = $matchedPhoto;
            }
        });

        $shortlist = collect(array_values($shortlistById));

        if ($shortlist->isEmpty()) {
            $evaluated = $this->recognition->matchImageWithDiagnostics($artifact, collect());
            $evaluated['diagnostics']['candidate_count'] = $totalCandidateCount;
            $evaluated['diagnostics']['scored_count'] = $totalScoredCount;

            return [
                'evaluated' => $evaluated,
                'shortlist' => $shortlist,
                'candidate_count' => $totalCandidateCount,
            ];
        }

        $shortlistIds = $shortlist->pluck('id')->all();
        $hydratedShortlist = OrderItemPhoto::query()
            ->with(['item.order'])
            ->whereIn('id', $shortlistIds)
            ->get();

        $orientationFilter = strtolower(trim((string) ($request?->input('orientation_filter', '') ?? '')));
        if (in_array($orientationFilter, ['portrait', 'landscape', 'square'], true)) {
            $filteredByOrientation = $hydratedShortlist->filter(function (OrderItemPhoto $photo) use ($orientationFilter) {
                $absPath = $this->resolveRecognitionAbsoluteFilePath($photo);
                if (! is_string($absPath) || ! is_file($absPath)) {
                    return true;
                }
                $dims = @getimagesize($absPath);
                if (! is_array($dims) || empty($dims[0]) || empty($dims[1])) {
                    return true;
                }
                $ratio = (float) $dims[0] / (float) $dims[1];
                if ($orientationFilter === 'portrait') {
                    return $ratio <= 1.05;
                }
                if ($orientationFilter === 'landscape') {
                    return $ratio >= 0.95;
                }

                return $ratio >= 0.85 && $ratio <= 1.18;
            })->values();

            if ($filteredByOrientation->isNotEmpty()) {
                $hydratedShortlist = $filteredByOrientation;
            }
        }

        $evaluated = $this->recognition->rerankShortlistWithVisualFeatures(
            $artifact,
            $hydratedShortlist,
            fn (OrderItemPhoto $photo) => $this->resolveRecognitionAbsoluteFilePath($photo),
            12
        );
        $evaluated['diagnostics']['candidate_count'] = $totalCandidateCount;
        $evaluated['diagnostics']['scored_count'] = $totalScoredCount;

        $this->ensureTopCandidatePreviewsRestored(
            $evaluated['diagnostics']['top_candidates'] ?? [],
            $hydratedShortlist
        );

        return [
            'evaluated' => $evaluated,
            'shortlist' => $hydratedShortlist,
            'candidate_count' => $totalCandidateCount,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $topCandidates
     * @param  Collection<int, OrderItemPhoto>  $shortlist
     */
    private function ensureTopCandidatePreviewsRestored(array $topCandidates, Collection $shortlist): void
    {
        if (app()->runningUnitTests() || $topCandidates === []) {
            return;
        }

        $photosById = $shortlist->keyBy('id');
        $checkedOrderIds = [];

        foreach (array_slice($topCandidates, 0, 6) as $cand) {
            $pid = (int) ($cand['photo_id'] ?? 0);
            /** @var OrderItemPhoto|null $photo */
            $photo = $photosById->get($pid);
            if (! $photo) {
                continue;
            }
            $absPath = $this->resolveRecognitionAbsoluteFilePath($photo);
            if (is_string($absPath) && is_file($absPath)) {
                continue;
            }
            $order = $photo->item?->order;
            if ($order instanceof Order && ! isset($checkedOrderIds[$order->id])) {
                $checkedOrderIds[$order->id] = true;
                $this->ensureOrderPreviewsRestored($order);
            }
        }
    }

    private function resolveRecognitionAbsoluteFilePath(OrderItemPhoto $photo): ?string
    {
        $previewUrl = $this->resolveRecognitionPreviewPath($photo);
        if (! is_string($previewUrl) || trim($previewUrl) === '') {
            return null;
        }

        $path = parse_url(trim($previewUrl), PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }

        $relative = ltrim($path, '/');
        if (str_starts_with($relative, 'storage/')) {
            $relative = substr($relative, strlen('storage/'));
        }

        $disk = Storage::disk('public');
        if ($disk->exists($relative)) {
            return $disk->path($relative);
        }

        $previewWebp = preg_replace('/\.[^.\/]+$/', '_preview.webp', $relative);
        if (is_string($previewWebp) && $disk->exists($previewWebp)) {
            return $disk->path($previewWebp);
        }

        return null;
    }

    /**
     * @param  array<int, int>|null  $visibleUserIds
     * @return array<string, mixed>|null
     */
    private function resolveQrRecognition(string $payload, ?array $visibleUserIds): ?array
    {
        $payload = Str::upper(trim($payload));
        if ($payload === '') {
            return null;
        }

        $photo = OrderItemPhoto::query()
            ->with(['item.order'])
            ->where('code', $payload)
            ->whereHas('item.order', function ($query) use ($visibleUserIds) {
                if ($visibleUserIds !== null) {
                    $query->whereIn('user_id', $visibleUserIds);
                }
            })
            ->first();

        if ($photo && $photo->item && $photo->item->order) {
            return $this->buildPhotoRecognitionResult($photo, 'qr_photo', 1.0, false);
        }

        $parsed = $this->parseOrderItemPayload($payload);
        if (! $parsed) {
            return null;
        }

        $item = OrderItem::query()
            ->with(['order', 'photos' => function ($query) {
                $query->orderBy('sequence');
            }])
            ->where('id', $parsed['item_id'])
            ->whereHas('order', function ($query) use ($visibleUserIds, $parsed) {
                $query->where('code', $parsed['order_code']);
                if ($visibleUserIds !== null) {
                    $query->whereIn('user_id', $visibleUserIds);
                }
            })
            ->first();

        if (! $item || ! $item->order) {
            return null;
        }

        return $this->buildItemRecognitionResult($item, 'qr_group', 1.0, false);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPhotoRecognitionResult(
        OrderItemPhoto $photo,
        string $matchMethod,
        float $confidence,
        bool $needsManualReview
    ): array {
        $item = $photo->item;
        $order = $item?->order;
        $clientFilenames = is_array($item?->client_filenames) ? $item->client_filenames : [];
        $seqIndex = max(((int) $photo->sequence) - 1, 0);
        $clientFilename = isset($clientFilenames[$seqIndex]) && is_string($clientFilenames[$seqIndex])
            ? trim($clientFilenames[$seqIndex])
            : null;

        return [
            'order_id' => $order?->id,
            'order_code' => $order?->code,
            'item_id' => $item?->id,
            'photo_id' => $photo->id,
            'filename' => $photo->filename,
            'client_filename' => $clientFilename,
            'image_path' => $this->resolveRecognitionPreviewPath($photo),
            'group_qr_payload' => $photo->group_qr_payload ?: ($order && $item
                ? $this->recognition->buildGroupQrPayload($order->code, $item)
                : null),
            'photo_qr_payload' => $photo->code,
            'match_method' => $matchMethod,
            'confidence' => round($confidence, 4),
            'needs_manual_review' => $needsManualReview,
            'customer_name' => $order?->customer_name,
            'shop_name' => $order?->shop_name,
            'customer_phone' => $order?->customer_phone,
            'order_status' => $order?->status,
            'order_created_at' => $order?->created_at?->toIso8601String(),
            'rush' => (bool) ($order?->rush || $order?->is_staff_rush),
            'product_name' => $item?->product_name,
            'width_cm' => $item?->width_cm,
            'height_cm' => $item?->height_cm,
            'pricing_size_label' => $item?->pricing_size_label,
            'face_type_name' => $item?->face_type_name,
            'frame_type_name' => $item?->frame_type_name,
            'color_name' => $item?->color_name,
            'quantity' => $item?->quantity,
            'uploaded_quantity' => $item?->uploaded_quantity,
            'has_stand' => (bool) $item?->has_stand,
            'has_hook' => (bool) $item?->has_hook,
            'notes' => $item?->notes,
            'print_note' => $item?->print_note,
            'cnc_note' => $item?->cnc_note,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildItemRecognitionResult(
        OrderItem $item,
        string $matchMethod,
        float $confidence,
        bool $needsManualReview
    ): array {
        $order = $item->order;
        $images = is_array($item->images) ? $item->images : [];
        $firstImage = isset($images[0]) && is_string($images[0]) ? trim($images[0]) : null;

        return [
            'order_id' => $order?->id,
            'order_code' => $order?->code,
            'item_id' => $item->id,
            'photo_id' => null,
            'filename' => null,
            'client_filename' => null,
            'image_path' => $firstImage,
            'group_qr_payload' => $order ? $this->recognition->buildGroupQrPayload($order->code, $item) : null,
            'photo_qr_payload' => null,
            'match_method' => $matchMethod,
            'confidence' => round($confidence, 4),
            'needs_manual_review' => $needsManualReview,
            'customer_name' => $order?->customer_name,
            'shop_name' => $order?->shop_name,
            'customer_phone' => $order?->customer_phone,
            'order_status' => $order?->status,
            'order_created_at' => $order?->created_at?->toIso8601String(),
            'rush' => (bool) ($order?->rush || $order?->is_staff_rush),
            'product_name' => $item->product_name,
            'width_cm' => $item->width_cm,
            'height_cm' => $item->height_cm,
            'pricing_size_label' => $item->pricing_size_label,
            'face_type_name' => $item->face_type_name,
            'frame_type_name' => $item->frame_type_name,
            'color_name' => $item->color_name,
            'quantity' => $item->quantity,
            'uploaded_quantity' => $item->uploaded_quantity,
            'has_stand' => (bool) $item->has_stand,
            'has_hook' => (bool) $item->has_hook,
            'notes' => $item->notes,
            'print_note' => $item->print_note,
            'cnc_note' => $item->cnc_note,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $topCandidates
     * @param  Collection<int, OrderItemPhoto>  $candidatePhotos
     * @return array<int, array<string, mixed>>
     */
    private function buildCandidateRecognitionResults(array $topCandidates, Collection $candidatePhotos): array
    {
        if ($topCandidates === []) {
            return [];
        }

        $photosById = $candidatePhotos->keyBy('id');

        return collect($topCandidates)
            ->values()
            ->map(function (array $candidate, int $index) use ($photosById) {
                $photoId = (int) ($candidate['photo_id'] ?? 0);
                $photo = $photosById->get($photoId);

                if (! $photo instanceof OrderItemPhoto) {
                    return null;
                }

                return [
                    ...$this->buildPhotoRecognitionResult(
                        $photo,
                        (string) ($candidate['match_method'] ?? 'image_hybrid'),
                        (float) ($candidate['confidence'] ?? 0.0),
                        true,
                    ),
                    'rank' => $index + 1,
                    'hash_score' => isset($candidate['hash_score']) ? round((float) $candidate['hash_score'], 4) : null,
                    'embedding_score' => isset($candidate['embedding_score']) ? round((float) $candidate['embedding_score'], 4) : null,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    private function resolveRecognitionPreviewPath(OrderItemPhoto $photo): ?string
    {
        $item = $photo->item;
        if (! $item instanceof OrderItem) {
            return null;
        }

        $images = is_array($item->images) ? $item->images : [];
        if ($images === []) {
            return null;
        }

        $sequence = (int) ($photo->sequence ?? 0);
        if ($sequence > 0 && isset($images[$sequence - 1]) && is_string($images[$sequence - 1])) {
            return trim((string) $images[$sequence - 1]);
        }

        $filename = strtolower((string) ($photo->filename ?? ''));
        if ($filename === '') {
            return null;
        }

        foreach ($images as $image) {
            if (! is_string($image)) {
                continue;
            }

            $normalized = strtolower((string) Str::of($image)->before('?'));
            if (Str::endsWith($normalized, $filename)) {
                return trim($image);
            }
        }

        return null;
    }

    /**
     * Chuẩn hóa tiền tố mã đơn và ký tự bị biến dạng do bộ gõ tiếng Việt (VIE / UniKey).
     */
    private function normalizeCorruptedOrderCode(string $code): string
    {
        $code = trim($code);

        $itemSuffix = '';
        $orderPart = $code;
        if (preg_match('/^(?<orderPart>.+?)(?<itemSuffix>-ITEM.*)$/i', $code, $mItem)) {
            $orderPart = $mItem['orderPart'];
            $itemSuffix = $mItem['itemSuffix'];
        }

        $vieDigitMap = [
            'ă' => '1', 'ắ' => '1', 'ằ' => '1', 'ẳ' => '1', 'ẵ' => '1', 'ặ' => '1', 'Ă' => '1',
            'â' => '2', 'ấ' => '2', 'ầ' => '2', 'ẩ' => '2', 'ẫ' => '2', 'ậ' => '2', 'Â' => '2',
            'à' => '2', 'á' => '2', 'ả' => '2', 'ạ' => '2',
            'ê' => '3', 'ế' => '3', 'ề' => '3', 'ể' => '3', 'ễ' => '3', 'ệ' => '3', 'Ê' => '3',
            'è' => '3', 'é' => '3', 'ẻ' => '3', 'ẽ' => '3', 'ẹ' => '3',
            'ò' => '4', 'ó' => '4', 'ỏ' => '0', 'õ' => '0', 'ọ' => '0',
            'ù' => '5', 'ú' => '5', 'ủ' => '5', 'ũ' => '5', 'ụ' => '5', 'ï' => '5',
            'ô' => '6', 'ố' => '6', 'ồ' => '6', 'ổ' => '6', 'ỗ' => '6', 'ộ' => '6', 'Ô' => '6',
            'ư' => '7', 'ứ' => '7', 'ừ' => '7', 'ử' => '7', 'ữ' => '7', 'ự' => '7', 'Ư' => '7',
            'ì' => '8', 'í' => '8', 'ỉ' => '8', 'ĩ' => '8', 'ị' => '8', 'Ì' => '8',
            'đ' => '0', 'Đ' => '0', 'ã' => '0',
        ];
        $base36Replacements = [
            'KÌ' => 'KJ', 'kì' => 'KJ',
            'Ì' => 'J',  'ì' => 'J',
            'Đ' => 'DD', 'đ' => 'DD',
            'Â' => 'AA', 'â' => 'AA',
            'Ê' => 'EE', 'ê' => 'EE',
            'Ô' => 'OO', 'ô' => 'OO',
            'õ' => '0',  'ọ' => '0', 'ỏ' => '0', 'ã' => '0',
            'ă' => '1',  'Ă' => '1',
            'ï' => '5',
            'ư' => '7',  'Ư' => '7',
        ];

        // Nếu phần mã đơn có dấu '-' (định dạng YYMM-Base36 vd: 2611-066H, hoặc YYMMDD-STT vd: 261109-01):
        if (str_contains($orderPart, '-')) {
            [$leftPart, $rightPart] = explode('-', $orderPart, 2);
            $decodedLeft = strtr($leftPart, $vieDigitMap);

            // Trường hợp 1: Tiền tố 6 số (YYMMDD-STT toàn số, vd: 261109-01, 261109-42)
            if (preg_match('/^\d{6}$/', $decodedLeft)) {
                $decodedRight = strtr($rightPart, $vieDigitMap);
                if (preg_match('/^0*(\d{1,5})$/', $decodedRight, $mDaily)) {
                    $seq = (int) $mDaily[1];
                    $decodedRight = ($seq === 1) ? '01' : (string) $seq;
                }

                return $decodedLeft.'-'.$decodedRight.$itemSuffix;
            }

            // Trường hợp 2: Tiền tố 4 số (YYMM-Base36 4 ký tự, vd: 2611-066H, 2612-070A)
            if (preg_match('/^\d{4}$/', $decodedLeft)) {
                $decodedRight = strtoupper(strtr($rightPart, $base36Replacements));

                return $decodedLeft.'-'.$decodedRight.$itemSuffix;
            }

            $orderPart = strtr($orderPart, $vieDigitMap);

            return $orderPart.$itemSuffix;
        }

        // Trường hợp mã viết liền 8 ký tự {YY}{MM}{Base36:4} (vd: 2611066H, âôăăõôôH)
        if (mb_strlen($orderPart) >= 4) {
            $first4 = strtr(mb_substr($orderPart, 0, 4), $vieDigitMap);
            $rest = mb_substr($orderPart, 4);
            if (preg_match('/^2[6-9](?:0[1-9]|1[0-2])$/', $first4) && $rest !== '') {
                $decodedRest = strtoupper(strtr($rest, $base36Replacements));
                if (preg_match('/^[0-9A-Z]{4}$/', $decodedRest)) {
                    return $first4.$decodedRest.$itemSuffix;
                }
            }
        }

        $replacements = [
            'âôăă' => '2611',
            'âôăâ' => '2612',
            'âưõă' => '2701',
            'âưõâ' => '2702',
            'âưõê' => '2703',
            'âôõâ' => '2602',
            'âôõê' => '2603',
            'âôõă' => '2601',
            'âôõ' => '260',
            'âô' => '26',
            'KÌ' => 'KJ',
            'kì' => 'KJ',
            'Ì' => 'J',
            'ì' => 'J',
            'Đ' => 'DD',
            'đ' => 'DD',
            'Â' => 'AA',
            'â' => 'AA',
            'Ê' => 'EE',
            'ê' => 'EE',
            'Ô' => 'OO',
            'ô' => 'OO',
        ];

        return str_replace(array_keys($replacements), array_values($replacements), $code);
    }

    /**
     * Tự động giải mã số ID con từ chuỗi ký tự bị biến dạng do bộ gõ tiếng Việt.
     * So khớp với danh sách item_id thực tế của đơn hàng trong database để đạt độ chính xác 100%.
     */
    private function resolveCandidateItemId(string $rawItem, array $candidateIds): ?int
    {
        if (ctype_digit($rawItem)) {
            $val = (int) $rawItem;
            if (in_array($val, $candidateIds, true)) {
                return $val;
            }
        }

        $charCandidates = [
            '0' => ['0'],
            '1' => ['1'],
            '2' => ['2'],
            '3' => ['3'],
            '4' => ['4'],
            '5' => ['5'],
            '6' => ['6'],
            '7' => ['7'],
            '8' => ['8'],
            '9' => ['9'],
            'ì' => ['8', '3'],
            'í' => ['8'],
            'ỉ' => ['8'],
            'ĩ' => ['8'],
            'ị' => ['8'],
            'ê' => ['3'],
            'ế' => ['3'],
            'ề' => ['3'],
            'ể' => ['3'],
            'ễ' => ['3'],
            'ệ' => ['3'],
            'ï' => ['5'],
            'đ' => ['0'],
            'Đ' => ['0'],
            'õ' => ['0', '7', '6', '4'],
            'ọ' => ['0', '4'],
            'ỏ' => ['0', '4'],
            'â' => ['2'],
            'ấ' => ['2'],
            'ầ' => ['2'],
            'ẩ' => ['2'],
            'ẫ' => ['2'],
            'ậ' => ['2'],
            'ô' => ['6', '4'],
            'ố' => ['6'],
            'ồ' => ['6'],
            'ổ' => ['6'],
            'ỗ' => ['6'],
            'ộ' => ['6'],
            'ã' => ['6', '7', '0', '4'],
            'ò' => ['4', '9', '2'],
            'ó' => ['4', '9', '2'],
            'ă' => ['1'],
            'ắ' => ['1'],
            'ằ' => ['1'],
            'ẳ' => ['1'],
            'ẵ' => ['1'],
            'ặ' => ['1'],
            'ù' => ['5'],
            'ú' => ['5'],
            'ủ' => ['5'],
            'ũ' => ['5'],
            'ụ' => ['5'],
            'ư' => ['7'],
            'ứ' => ['7'],
            'ừ' => ['7'],
            'ử' => ['7'],
            'ữ' => ['7'],
            'ự' => ['7'],
            'è' => ['3'],
            'é' => ['3'],
            'ẻ' => ['3'],
            'ẽ' => ['3'],
            'ẹ' => ['3'],
            'à' => ['2'],
            'á' => ['2'],
            'ả' => ['2'],
            'ạ' => ['2'],
        ];

        $bestId = null;
        $bestScore = -1;
        $rawChars = mb_str_split($rawItem);
        $rawLen = count($rawChars);

        foreach ($candidateIds as $candId) {
            $sCand = (string) $candId;
            $candChars = str_split($sCand);
            $candLen = count($candChars);

            if ($rawLen === $candLen) {
                $score = 0;
                for ($i = 0; $i < $rawLen; $i++) {
                    $rc = $rawChars[$i];
                    $cc = $candChars[$i];
                    $valid = $charCandidates[$rc] ?? [$rc];
                    if (in_array($cc, $valid, true)) {
                        $score += (count($valid) === 1 ? 10 : 5);
                    } else {
                        $score = -100;
                        break;
                    }
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestId = $candId;
                }
            } elseif ($rawLen < $candLen) {
                $offset = $candLen - $rawLen;
                $score = 0;
                for ($i = 0; $i < $rawLen; $i++) {
                    $rc = $rawChars[$i];
                    $cc = $candChars[$offset + $i];
                    $valid = $charCandidates[$rc] ?? [$rc];
                    if (in_array($cc, $valid, true)) {
                        $score += (count($valid) === 1 ? 10 : 5);
                    } else {
                        $score = -100;
                        break;
                    }
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestId = $candId;
                }
            }
        }

        return $bestId;
    }

    /**
     * @return array{order_code: string, item_id: int}|null
     */
    private function parseOrderItemPayload(string $payload): ?array
    {
        $payload = trim($payload);
        if ($payload === '') {
            return null;
        }

        // Tự động chuẩn hóa tiền tố nếu bị ảnh hưởng bởi bộ gõ tiếng Việt
        $payload = $this->normalizeCorruptedOrderCode($payload);

        // Trường hợp chuẩn: <orderCode>-ITEM<itemId>
        if (preg_match('/^(?<orderCode>.+?)-ITEM(?<itemId>\d+)$/i', $payload, $matches)) {
            $orderCode = (string) $matches['orderCode'];
            $itemId = (int) $matches['itemId'];

            if ($orderCode !== '' && $itemId > 0) {
                return [
                    'order_code' => $orderCode,
                    'item_id' => $itemId,
                ];
            }
        }

        // Trường hợp bị lỗi bộ gõ tiếng Việt ở đuôi ID con: <orderCode>-ITEM<rawItem>
        if (preg_match('/^(?<orderCode>.+?)-ITEM(?<rawItem>.+)$/i', $payload, $matches)) {
            $orderCode = trim((string) $matches['orderCode']);
            $rawItem = trim((string) $matches['rawItem']);

            $order = Order::with('items')->where('code', $orderCode)->first();
            if ($order && ! $order->items->isEmpty()) {
                $candidateIds = $order->items->pluck('id')->all();
                $resolvedId = $this->resolveCandidateItemId($rawItem, $candidateIds);
                if ($resolvedId !== null) {
                    return [
                        'order_code' => $orderCode,
                        'item_id' => $resolvedId,
                    ];
                }
            }
        }

        return null;
    }

    private function recognitionLogContext(OrderIdentifyRequest $request, array $visibleUserIds): array
    {
        return [
            'auth_user_id' => Auth::id(),
            'scoped_order_id' => $request->integer('order_id'),
            'visible_user_ids' => $visibleUserIds,
        ];
    }

    private function maskFingerprint(?string $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return substr($value, 0, 8).'...';
    }

    /**
     * @return array{done: int, total: int, remaining: int, is_complete: bool}
     */
    private function getOrderScanProgress(int $orderId, ?int $userId = null): array
    {
        $total = OrderItemPhoto::query()
            ->whereHas('item', function ($query) use ($orderId) {
                $query->where('order_id', $orderId);
            })
            ->count();

        $doneQuery = OrderScanItem::query()->where('order_id', $orderId);
        if ($userId) {
            $doneQuery->where('user_id', $userId);
        }

        $done = $doneQuery->count();
        $remaining = max($total - $done, 0);

        return [
            'done' => $done,
            'total' => $total,
            'remaining' => $remaining,
            'is_complete' => $total > 0 && $remaining === 0,
        ];
    }

    private function buildQrUrl(string $payload): string
    {
        return 'https://api.qrserver.com/v1/create-qr-code/?size=240x240&data='.rawurlencode($payload);
    }

    private function formatLine($left, $center, $right)
    {
        $left = $this->removeVietnameseAccents($left);
        $center = $this->removeVietnameseAccents($center);
        $right = $this->removeVietnameseAccents($right);

        $leftColWidth = 28;
        $centerColWidth = 6;
        $rightColWidth = 14;

        $lStr = mb_strimwidth($left, 0, $leftColWidth, '');
        $cStr = mb_strimwidth($center, 0, $centerColWidth, '');
        $rStr = mb_strimwidth($right, 0, $rightColWidth, '');

        $lPad = str_repeat(' ', max(0, $leftColWidth - mb_strlen($lStr)));
        $cPad = str_repeat(' ', max(0, $centerColWidth - mb_strlen($cStr)));
        $rPad = str_repeat(' ', max(0, $rightColWidth - mb_strlen($rStr)));

        return $lStr.$lPad.$cStr.$cPad.$rPad.$rStr."\n";
    }

    private function removeVietnameseAccents($str)
    {
        if (empty($str)) {
            return $str;
        }
        $unicode = [
            'a' => 'á|à|ả|ã|ạ|ă|ắ|ặ|ằ|ẳ|ẵ|â|ấ|ầ|ẩ|ẫ|ậ',
            'd' => 'đ',
            'e' => 'é|è|ẻ|ẽ|ẹ|ê|ế|ề|ể|ễ|ệ',
            'i' => 'í|ì|ỉ|ĩ|ị',
            'o' => 'ó|ò|ỏ|õ|ọ|ô|ố|ồ|ổ|ỗ|ộ|ơ|ớ|ờ|ở|ỡ|ợ',
            'u' => 'ú|ù|ủ|ũ|ụ|ư|ứ|ừ|ử|ữ|ự',
            'y' => 'ý|ỳ|ỷ|ỹ|ỵ',
            'A' => 'Á|À|Ả|Ã|Ạ|Ă|Ắ|Ặ|Ằ|Ẳ|Ẵ|Â|Ấ|Ầ|Ẩ|Ẫ|Ậ',
            'D' => 'Đ',
            'E' => 'É|È|Ẻ|Ẽ|Ẹ|Ê|Ế|Ề|Ể|Ễ|Ệ',
            'I' => 'Í|Ì|Ỉ|Ĩ|Ị',
            'O' => 'Ó|Ò|Ỏ|Õ|Ọ|Ô|Ố|Ồ|Ổ|Ỗ|Ộ|Ơ|Ớ|Ờ|Ở|Ỡ|Ợ',
            'U' => 'Ú|Ù|Ủ|Ũ|Ụ|Ư|Ứ|Ừ|Ử|Ữ|Ự',
            'Y' => 'Ý|Ỳ|Ỷ|Ỹ|Ỵ',
        ];
        foreach ($unicode as $nonUnicode => $uni) {
            $str = preg_replace("/($uni)/i", $nonUnicode, $str);
        }

        return $str;
    }

    public function printReceipt($id): JsonResponse
    {
        try {
            $order = $this->resolveCustomerOwnedOrder(request(), (int) $id);
            if (! $order) {
                return $this->apiResponse(false, 'Không tìm thấy dữ liệu', [], 404);
            }

            $tmpFile = tempnam(sys_get_temp_dir(), 'escpos');
            $connector = new FilePrintConnector($tmpFile);
            $printer = new Printer($connector);

            $customerName = $order->delivery_name ?: (optional($order->user)->name ?: 'KHACH HANG');
            $headerName = mb_strtoupper($this->removeVietnameseAccents($customerName));

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setTextSize(2, 2);
            $printer->setEmphasis(true);
            $printer->text($headerName."\n");
            $printer->setEmphasis(false);

            $printer->setTextSize(1, 1);
            $printer->feed(1);

            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->text('Date '.now()->format('d/m/Y').' LSX: '.$order->code."\n");

            $printer->setEmphasis(true);
            $printer->text($this->formatLine('Mat hang', 'SL', 'Ghi chu'));
            $printer->setEmphasis(false);

            foreach ($order->items as $item) {
                $productName = optional($item->product)->name ?? 'San pham';
                $quantity = (string) ($item->quantity ?? 1);

                $w = (int) $item->width_cm;
                $h = (int) $item->height_cm;
                $size = ($w > 0 && $h > 0) ? "{$w}x{$h}" : '';

                $note = $item->print_note ?: ($item->frame_type_name ?: $item->notes);
                $note = mb_strimwidth((string) $note, 0, 15, '');

                $printer->text($this->formatLine($productName, $quantity, ''));

                if ($size !== '' || $note !== '') {
                    $printer->text($this->formatLine($size, '', $note));
                }
            }

            $printer->feed(4);
            $printer->feed(4);
            $printer->cut();
            $printer->close();

            // QUAN TRỌNG: Phá hủy object để bắt buộc PHP gọi __destruct() => gạt flush bộ đệm xuống ổ cứng!
            unset($printer);
            unset($connector);

            $payloadRaw = file_get_contents($tmpFile);
            @unlink($tmpFile);

            $base64Payload = base64_encode($payloadRaw);

            return $this->apiResponse(true, 'Thành công', ['payload' => $base64Payload]);
        } catch (\Exception $e) {
            return $this->apiResponse(false, 'Lỗi: '.$e->getMessage());
        }
    }

    public function syncLocalPath(Request $request, $orderCode)
    {
        $expected = (string) config('services.workshop.callback_token');
        $token = (string) $request->header('X-WORKSHOP-TOKEN', $request->input('token', ''));
        if ($expected === '' || ! hash_equals($expected, $token)) {
            return response()->json(['status' => false, 'message' => 'Không có quyền truy cập'], 401);
        }
        // Tìm đơn hàng theo Code
        $order = Order::where('code', $orderCode)->firstOrFail();

        // Lặp qua từng file ảnh máy xưởng gửi lên
        foreach ($request->input('images', []) as $imgData) {
            $photo = OrderItemPhoto::with('item')->find($imgData['original_id']);
            if ($photo) {
                // Xóa cứng ảnh trên VPS đi cho nhẹ ổ cứng (có thể là file preview webp hoặc original nếu chưa xóa)
                $relativePath = null;
                if ($photo->item && is_array($photo->item->images)) {
                    $seqIndex = $photo->sequence - 1;
                    if (isset($photo->item->images[$seqIndex])) {
                        $relativePath = $photo->item->images[$seqIndex];
                    }
                }

                if ($relativePath) {
                    if (str_starts_with($relativePath, '/storage/')) {
                        $relativePath = substr($relativePath, strlen('/storage/'));
                    }
                    if (Storage::disk('public')->exists($relativePath)) {
                        Storage::disk('public')->delete($relativePath);
                    }
                }

                // Xong Cập nhật đường dẫn mới là ảnh nằm ở Xưởng (Nginx Reverse Proxy sẽ lo phần còn lại)
                $photo->filename = '/storage-images/'.ltrim($imgData['local_path'], '/');
                $photo->save();
            }
        }

        return response()->json(['status' => true, 'message' => 'Đã đồng bộ ảnh xưởng']);
    }

    public function togglePrintConfirm(int $orderItemId): JsonResponse
    {
        $currentUser = Auth::user();
        if (! $currentUser instanceof User || $currentUser->is_staff !== User::IS_STAFF) {
            return response()->json(['status' => false, 'message' => 'Tài khoản của bạn không có quyền thực hiện thao tác xưởng.', 'result' => null], 403);
        }

        try {
            $item = OrderItem::findOrFail($orderItemId);

            if ($item->print_confirmed_by) {
                $item->print_confirmed_by = null;
                $item->print_confirmed_at = null;
            } else {
                $item->print_confirmed_by = Auth::id();
                $item->print_confirmed_at = now();
            }
            $item->save();
            $item->load(['printConfirmedByUser']);

            // Bật xác nhận khiến đủ cả đơn con → tự lên 'Đã kiểm tra'.
            $order = Order::with('items')->find($item->order_id);
            if ($order) {
                $this->syncProductionStatus($order);
            }

            return $this->apiResponse(true, 'Cập nhật xác nhận in ấn thành công.', [
                'id' => $item->id,
                'print_confirmed_by' => $item->print_confirmed_by,
                'print_confirmed_by_name' => $item->printConfirmedByUser?->name,
                'print_confirmed_at' => $item->print_confirmed_at?->format('Y-m-d H:i:s'),
                'order_status' => $order?->status,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->apiResponse(false, 'Không tìm thấy mục đơn hàng.');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$e->getMessage());
        }
    }

    public function toggleCncConfirm(int $orderItemId): JsonResponse
    {
        $currentUser = Auth::user();
        if (! $currentUser instanceof User || $currentUser->is_staff !== User::IS_STAFF) {
            return response()->json(['status' => false, 'message' => 'Tài khoản của bạn không có quyền thực hiện thao tác xưởng.', 'result' => null], 403);
        }

        try {
            $item = OrderItem::findOrFail($orderItemId);

            if ($item->cnc_confirmed_by) {
                $item->cnc_confirmed_by = null;
                $item->cnc_confirmed_at = null;
            } else {
                $item->cnc_confirmed_by = Auth::id();
                $item->cnc_confirmed_at = now();
            }
            $item->save();
            $item->load(['cncConfirmedByUser']);

            // Bật xác nhận khiến đủ cả đơn con → tự lên 'Đã kiểm tra'.
            $order = Order::with('items')->find($item->order_id);
            if ($order) {
                $this->syncProductionStatus($order);
            }

            return $this->apiResponse(true, 'Cập nhật xác nhận CNC/Gia công thành công.', [
                'id' => $item->id,
                'cnc_confirmed_by' => $item->cnc_confirmed_by,
                'cnc_confirmed_by_name' => $item->cncConfirmedByUser?->name,
                'cnc_confirmed_at' => $item->cnc_confirmed_at?->format('Y-m-d H:i:s'),
                'order_status' => $order?->status,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->apiResponse(false, 'Không tìm thấy mục đơn hàng.');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$e->getMessage());
        }
    }

    /**
     * Xác nhận GỘP In ấn + CNC cho đơn con trong 1 lần bấm.
     * Đủ cả 2 → bỏ cả 2 (toggle off). Chưa đủ → set cả 2 về người bấm hiện tại.
     * Dùng cho nút "Xác nhận" gộp ở app RN (màn Chi tiết giao hàng).
     */
    public function toggleItemConfirm(int $orderItemId): JsonResponse
    {
        $currentUser = Auth::user();
        if (! $currentUser instanceof User || $currentUser->is_staff !== User::IS_STAFF) {
            return response()->json(['status' => false, 'message' => 'Tài khoản của bạn không có quyền thực hiện thao tác xưởng.', 'result' => null], 403);
        }

        try {
            $item = OrderItem::findOrFail($orderItemId);

            $bothConfirmed = $item->print_confirmed_by && $item->cnc_confirmed_by;

            if ($bothConfirmed) {
                $item->print_confirmed_by = null;
                $item->print_confirmed_at = null;
                $item->cnc_confirmed_by = null;
                $item->cnc_confirmed_at = null;
            } else {
                $now = now();
                if (! $item->print_confirmed_by) {
                    $item->print_confirmed_by = Auth::id();
                    $item->print_confirmed_at = $now;
                }
                if (! $item->cnc_confirmed_by) {
                    $item->cnc_confirmed_by = Auth::id();
                    $item->cnc_confirmed_at = $now;
                }
            }
            $item->save();
            $item->load(['printConfirmedByUser', 'cncConfirmedByUser']);

            // Bật xác nhận khiến đủ cả đơn → tự lên 'Đã kiểm tra'.
            $order = Order::with('items')->find($item->order_id);
            if ($order) {
                $this->syncProductionStatus($order);
            }

            return $this->apiResponse(true, $bothConfirmed ? 'Đã bỏ xác nhận đơn con.' : 'Đã xác nhận đủ In ấn + CNC.', [
                'id' => $item->id,
                'print_confirmed_by' => $item->print_confirmed_by,
                'print_confirmed_by_name' => $item->printConfirmedByUser?->name,
                'print_confirmed_at' => $item->print_confirmed_at?->format('Y-m-d H:i:s'),
                'cnc_confirmed_by' => $item->cnc_confirmed_by,
                'cnc_confirmed_by_name' => $item->cncConfirmedByUser?->name,
                'cnc_confirmed_at' => $item->cnc_confirmed_at?->format('Y-m-d H:i:s'),
                'order_status' => $order?->status,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->apiResponse(false, 'Không tìm thấy mục đơn hàng.');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$e->getMessage());
        }
    }

    /**
     * Quét QR mã nhóm = xác nhận đủ In ấn + CNC cho đơn con (idempotent, không in lại),
     * rồi tự lên 'Đã kiểm tra' khi mọi đơn con đã xác nhận.
     */
    public function confirmScan(int $orderItemId): JsonResponse
    {
        $currentUser = Auth::user();
        if (! $currentUser instanceof User || $currentUser->is_staff !== User::IS_STAFF) {
            return response()->json(['status' => false, 'message' => 'Tài khoản của bạn không có quyền thực hiện thao tác xưởng.', 'result' => null], 403);
        }

        try {
            $item = OrderItem::findOrFail($orderItemId);
            $this->autoConfirmOrderItem($item);

            $order = Order::with('items')->find($item->order_id);
            if ($order) {
                $this->syncProductionStatus($order);
            }

            return $this->apiResponse(true, 'Đã xác nhận đơn con.', [
                'id' => $item->id,
                'print_confirmed_by' => $item->print_confirmed_by,
                'cnc_confirmed_by' => $item->cnc_confirmed_by,
                'order_status' => $order?->status,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->apiResponse(false, 'Không tìm thấy đơn con.');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Xác nhận thất bại: '.$e->getMessage());
        }
    }

    /**
     * Chốt đơn "Đã sản xuất" — mốc bàn giao cho shipper.
     *
     * Route: `POST /user/orders/{id}/produced`. Alias cũ `ready-to-ship` đã gỡ 03/12/2026.
     */
    public function markProduced(int $id): JsonResponse
    {
        $currentUser = Auth::user();
        if (! $currentUser instanceof User || $currentUser->is_staff !== User::IS_STAFF) {
            return response()->json(['status' => false, 'message' => 'Tài khoản của bạn không có quyền thực hiện thao tác xưởng.', 'result' => null], 403);
        }

        try {
            $order = Order::findOrFail($id);

            if ($order->hasReachedProduced()) {
                $order->load(['items.product']);

                return $this->apiResponse(true, 'Đơn hàng đã ở trạng thái Đã sản xuất.', new OrderResource($order));
            }

            // Đơn chờ thanh toán: `walkTo()` từ chối đi bước nào — trả lời thật thay vì báo "Đã
            // chuyển" cho một lần chuyển không xảy ra (13/09/2026).
            if ($order->requiresPaymentConfirmation()) {
                return $this->apiResponse(false, Order::PAYMENT_HOLD_MESSAGE);
            }

            if (! $order->hasCompletedAllProductionItems()) {
                return $this->apiResponse(false, 'Tất cả đơn con phải được xác nhận CNC/Gia công (hoặc đã hoàn thành) trước khi chuyển sang Đã sản xuất.');
            }

            // Đi qua từng mốc một (Đã in → Đang sản xuất → Đã sản xuất) thay vì
            // gán thẳng: đơn bấm nút từ 'Đang in' mà nhảy cái là mất hai mốc giữa.
            (new ProductionStatusSync)->walkTo($order, Order::STATUS_PRODUCED);

            $this->ensureAccountantSyncedAndInvoiced($order);

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Đã chuyển trạng thái sang Đã sản xuất.', new OrderResource($order));
        } catch (ModelNotFoundException $e) {
            return $this->apiResponse(false, 'Không tìm thấy đơn hàng.', [], 404);
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Chuyển trạng thái thất bại: '.$e->getMessage());
        }
    }

    /**
     * Kiểm tra tiến độ in thực tế của đơn hàng khi khách bấm nút "Hủy Đơn" hoặc "Sửa Đơn" trên Sidebar.
     *
     * Trả về:
     * - `in_ghep_khung = true` (`state = 'IN_GHEP_KHUNG'`): Đơn đã nằm trong `@GHEP_KHUNG` (hoặc đã xác nhận Đang in) -> Hiện Modal 3: ĐƠN HÀNG ĐÃ ĐƯỢC IN.
     * - `in_ghep_khung = false` (`state = 'CAN_CANCEL_OR_PAUSE'`): Đơn đang ở thư mục nhận đơn trên máy xưởng hoặc vừa mới tạo chưa vào `@GHEP_KHUNG` -> Hiện Modal 2 (Hủy đơn) hoặc thực hiện Tạm dừng (Sửa đơn).
     */
    public function checkOrderProgress(Request $request, $id): JsonResponse
    {
        try {
            $order = $this->resolveCustomerOwnedOrder($request, (int) $id);
            if (! $order) {
                return $this->apiResponse(false, 'Không tìm thấy đơn hàng.', [], 404);
            }

            if ($order->status === Order::STATUS_CANCELLED) {
                return $this->apiResponse(false, "Đơn hàng #{$order->code} đã được hủy trước đó.", [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'state' => 'ALREADY_CANCELLED',
                ]);
            }

            if (in_array($order->status, [Order::STATUS_PRODUCED, Order::STATUS_DELIVERING, Order::STATUS_DELIVERED], true)) {
                return $this->apiResponse(false, "Đơn hàng #{$order->code} đã hoàn thiện sản xuất / giao hàng nên không thể hủy hoặc sửa đơn trực tiếp trên web. Vui lòng liên hệ Lab ".config('brand.name').'.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'state' => 'ALREADY_FINISHED',
                ]);
            }

            $inGhepKhungDb = $this->isOrderInGhepKhungDb($order);
            $aiCheck = $this->callAiOrderEndpoint('/api/order-cancel-notice', [
                'order_code' => $order->code,
                'customer_name' => $this->resolveWorkshopCustomerName($order),
                'created_at' => $order->created_at?->toIso8601String(),
                'mode' => 'check',
            ]);

            $inGhepKhungAi = (bool) ($aiCheck['in_ghep_khung'] ?? false);
            $inMaychu = (bool) ($aiCheck['in_maychu_anh_in2'] ?? false);
            $inGhepKhung = $inGhepKhungDb || $inGhepKhungAi;

            return $this->apiResponse(true, 'Đã kiểm tra tiến độ đơn hàng.', [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'status' => $order->status,
                'is_paused' => $order->isPausedOrder(),
                'is_paused_editing' => $order->isPausedForCustomerEdit(),
                'in_ghep_khung' => $inGhepKhung,
                'in_maychu_anh_in2' => $inMaychu,
                'state' => $inGhepKhung ? 'IN_GHEP_KHUNG' : 'CAN_CANCEL_OR_PAUSE',
                'matched_ghep_khung' => $aiCheck['matched_ghep_khung'] ?? [],
                'matched_maychu' => $aiCheck['matched_maychu'] ?? [],
            ]);
        } catch (Throwable $e) {
            Log::error('[SidebarOrderAction] checkOrderProgress error', [
                'order_id' => $id,
                'message' => $e->getMessage(),
            ]);

            return $this->apiResponse(false, 'Không thể kiểm tra tiến độ đơn hàng: '.$e->getMessage());
        }
    }

    /**
     * Khách bấm nút "Xác nhận Hủy" trên Modal 2 ("ĐƠN HÀNG ĐÃ ĐƯỢC HỦY!"):
     * - Tạo thư mục `@@@@@ HỦY ĐƠN {TÊN KHÁCH} {MÃ ĐƠN} - @@@@@` tại 3 nơi:
     *   1. Thư mục nhận đơn trên máy xưởng
     *   2. Thư mục ảnh của máy chỉnh màu AI
     *   3. Thư mục nhận file của ngày tháng hiện tại
     * - Phát cảnh báo loa trên trang Admin + ghi phiếu thông báo tại Quầy
     * - Chuyển đơn sang `cancelled` (Hủy/Hoàn trả) và đưa lên trên cùng danh sách đơn.
     */
    public function confirmSidebarCancel(Request $request, $id): JsonResponse
    {
        try {
            $order = $this->resolveCustomerOwnedOrder($request, (int) $id);
            if (! $order) {
                return $this->apiResponse(false, 'Không tìm thấy đơn hàng.', [], 404);
            }

            if ($order->status === Order::STATUS_CANCELLED) {
                $order->load(['items.product']);

                return $this->apiResponse(true, 'Đơn hàng đã được hủy.', new OrderResource($order));
            }

            // Before the status rule so `printed`/`in_production` keep the IN_GHEP_KHUNG answer (sidebar
            // "đã in" modal); its item-level part also catches items print-confirmed while the
            // order status lags behind.
            if ($this->isOrderInGhepKhungDb($order)) {
                return $this->apiResponse(false, 'Đơn hàng đã được in.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'in_ghep_khung' => true,
                    'state' => 'IN_GHEP_KHUNG',
                ]);
            }

            if (! $order->isCustomerCancellable()) {
                return $this->apiResponse(false, "Đơn hàng #{$order->code} đã hoàn thiện sản xuất / giao hàng nên không thể hủy.");
            }

            $customerName = $this->resolveWorkshopCustomerName($order);
            $aiRes = $this->callAiOrderEndpoint('/api/order-cancel-notice', [
                'order_code' => $order->code,
                'customer_name' => $customerName,
                'created_at' => $order->created_at?->toIso8601String(),
                'reason' => 'Khách hàng xác nhận Hủy Đơn trên Sidebar web',
                'mode' => 'confirm_cancel',
            ]);

            if (! empty($aiRes['in_ghep_khung']) && empty($aiRes['cancelled'])) {
                return $this->apiResponse(false, 'Đơn hàng đã được in.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'in_ghep_khung' => true,
                    'state' => 'IN_GHEP_KHUNG',
                ]);
            }

            DB::transaction(function () use ($order) {
                $order->fill([
                    'status' => Order::STATUS_CANCELLED,
                    'cancel_reason' => 'Khách xác nhận Hủy Đơn trên Sidebar web',
                ]);
                $order->save();

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => Order::STATUS_CANCELLED,
                    'user_id' => Auth::id(),
                    'note' => 'Khách hàng xác nhận Hủy Đơn trên Sidebar web (đã đổi tên thư mục - HỦY ĐƠN và tạo thư mục nhắc nhở trong thư mục nhận đơn trên máy xưởng).',
                ]);
            });

            $noticeFolder = $aiRes['notice_folder_name'] ?? "{$customerName} {$order->code} - @@@@@ HỦY ĐƠN @@@@@";
            $this->triggerAdminOrderAlert(
                $order,
                'ORDER_CANCEL',
                'critical',
                "KHÁCH HỦY ĐƠN #{$order->code} ({$customerName})",
                "Khách hàng {$customerName} vừa bấm HỦY ĐƠN #{$order->code}. Hệ thống đã đổi tên thư mục sang - HỦY ĐƠN và tạo thư mục {$noticeFolder} trong thư mục nhận đơn trên máy xưởng. Bộ phận In và Sản xuất dừng ngay đơn này!"
            );

            $cancelReason = trim((string) ($request->input('cancel_reason') ?? $request->input('reason') ?? ''));
            CounterPrintNoteService::createOrderCancellationNote(
                order: $order,
                actorType: 'customer',
                reason: $cancelReason !== '' ? $cancelReason : 'Khách xác nhận Hủy Đơn trên Sidebar web'
            );

            // Xoá snapshot tạm dừng nếu có
            @unlink(storage_path("app/order_pause_snapshots/{$order->code}.json"));

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Đơn hàng đã được hủy thành công.', new OrderResource($order));
        } catch (Throwable $e) {
            Log::error('[SidebarOrderAction] confirmSidebarCancel error', [
                'order_id' => $id,
                'message' => $e->getMessage(),
            ]);

            return $this->apiResponse(false, 'Hủy đơn hàng thất bại: '.$e->getMessage());
        }
    }

    /**
     * Khách bấm nút "Dừng Lại Tại Đây" trên Modal 3 ("ĐƠN HÀNG ĐÃ ĐƯỢC IN"):
     * - Đơn hàng vẫn tiếp tục in ảnh.
     * - Sản phẩm trong chuyên mục ẢNH IN GIẤY (`product_category_id = 7`): giữ nguyên sản phẩm và giá trên web.
     * - Sản phẩm khớp kích thước trong chuyên mục CHỈ ÉP MEKA (4K) (`product_category_id = 21`, bao gồm cả các cỡ nhân viên mới bổ sung):
     *   đổi sang `Chỉ ép meka {kích thước}`, áp giá tự động theo dữ liệu website đang có, bỏ khung/gỗ/chân đế,
     *   kèm ghi chú cho Admin + Kế toán kiểm tra và tính lại giá tiền cho khách.
     * - Sản phẩm cần hoàn thiện khác chưa có mã/giá trong chuyên mục CHỈ ÉP MEKA (4K):
     *   đổi tên hiển thị sang `Chỉ ép meka {kích thước}` và ghi rõ trên đơn + hóa đơn:
     *   "Kế toán sẽ kiểm tra và tính lại giá tiền cho Quý khách".
     */
    public function stopAtPrintedMekaOnly(Request $request, $id): JsonResponse
    {
        DB::beginTransaction();

        try {
            $order = $this->resolveCustomerOwnedOrder($request, (int) $id);
            if (! $order) {
                DB::rollBack();

                return $this->apiResponse(false, 'Không tìm thấy đơn hàng.', [], 404);
            }

            if (in_array($order->status, [Order::STATUS_CANCELLED, Order::STATUS_PRODUCED, Order::STATUS_DELIVERING, Order::STATUS_DELIVERED], true)) {
                DB::rollBack();

                return $this->apiResponse(false, "Trạng thái đơn hàng #{$order->code} hiện tại không áp dụng thao tác này.");
            }

            $order->load(['items.product.category', 'user.parentAccount']);
            $owner = $order->user ?? $request->user();
            $customer = $owner?->parentAccount ?? $owner;

            // Tra cứu động toàn bộ sản phẩm đang kích hoạt trong chuyên mục CHỈ ÉP MEKA (4K) (id = 21)
            $mekaProducts = Product::with(['category', 'faceType', 'frameGroup', 'frameType'])
                ->where('product_category_id', 21)
                ->where('is_active', 1)
                ->get();

            $mekaBySize = [];
            foreach ($mekaProducts as $mp) {
                $mw = (int) round((float) ($mp->width_cm ?? 0));
                $mh = (int) round((float) ($mp->height_cm ?? 0));
                if ($mw > 0 && $mh > 0) {
                    $sizeKey = min($mw, $mh).'x'.max($mw, $mh);
                    $mekaBySize[$sizeKey] = $mp;
                }
            }

            $conversionNotes = [];
            $hasUnpricedItems = false;
            $newGoodsSubtotal = 0;

            foreach ($order->items as $item) {
                $catId = (int) ($item->product?->product_category_id ?? 0);
                $catCode = strtoupper(trim((string) ($item->product?->category?->code ?? '')));
                $catName = mb_strtolower(trim((string) ($item->product?->category?->name ?? '')));
                $oldRawName = trim((string) ($item->product_name ?: $item->product?->name ?: $item->product_code ?: "SP #{$item->id}"));
                $sepPos = mb_strpos($oldRawName, ' - ');
                $oldShortName = $sepPos !== false ? trim(mb_substr($oldRawName, 0, $sepPos)) : $oldRawName;

                // 1. Chuyên mục ẢNH IN GIẤY (catId = 7) hoặc đã là CHỈ ÉP MEKA (catId = 21): giữ nguyên giá trên web
                $isPaperPrint = ($catId === 7)
                    || ($catCode === 'IG')
                    || str_contains($catName, 'ảnh in giấy')
                    || str_contains($catName, 'anh in giay');

                if ($isPaperPrint || $catId === 21) {
                    $newGoodsSubtotal += (int) ($item->line_total ?? 0);
                    $conversionNotes[] = "Giữ nguyên {$oldShortName} (ảnh in giấy/chỉ ép meka)";

                    continue;
                }

                $w = (int) round((float) ($item->custom_width_cm ?: $item->width_cm ?: $item->product?->width_cm ?: 0));
                $h = (int) round((float) ($item->custom_height_cm ?: $item->height_cm ?: $item->product?->height_cm ?: 0));
                $sizeKey = ($w > 0 && $h > 0) ? (min($w, $h).'x'.max($w, $h)) : '';
                $isMultiSizeOrAlbum = $item->isAlbum()
                    || str_starts_with((string) $item->product_name, 'Bộ khung tự chọn')
                    || (is_array($item->display_size_breakdown) && count($item->display_size_breakdown) > 1);

                $matchedMeka = (! $isMultiSizeOrAlbum && $sizeKey !== '' && isset($mekaBySize[$sizeKey]))
                    ? $mekaBySize[$sizeKey]
                    : null;

                if ($matchedMeka && $customer instanceof User) {
                    // 2. Có sẵn mã trong chuyên mục CHỈ ÉP MEKA (4K): lấy giá từ dữ liệu website đang có (kèm chiết khấu KH nếu có)
                    $pricingInput = [[
                        'product_id' => $matchedMeka->id,
                        'quantity' => max(1, (int) ($item->quantity ?? 1)),
                        'images' => is_array($item->images) ? $item->images : [],
                        'client_filenames' => is_array($item->client_filenames) ? $item->client_filenames : [],
                        'has_stand' => false,
                        'has_hook' => false,
                        'album_box' => false,
                        'album_box_type' => null,
                        'album_lining' => false,
                        'notes' => $item->notes,
                    ]];

                    $pricedList = $this->orderCreation->resolveOrderItemsForPricing(
                        $pricingInput,
                        $customer,
                        $order->priceAdjustmentPercent()
                    );
                    $priced = $pricedList[0] ?? null;

                    $newDisplayName = "Chỉ ép meka {$sizeKey} (Đổi từ: {$oldShortName} — Kế toán kiểm tra và tính lại giá tiền cho khách)";
                    $itemNoteAppend = "Khách dừng lại tại đây (Đơn đã in): Đổi từ [{$oldShortName}] sang [Chỉ ép meka {$sizeKey}] — BỎ KHUNG GỖ — Kế toán kiểm tra và tính lại giá tiền cho khách";

                    $item->product_id = $matchedMeka->id;
                    $item->product_code = $matchedMeka->code;
                    $item->product_name = $newDisplayName.' - '.$sizeKey;
                    $item->face_type_name = $matchedMeka->faceType?->name ?? '4K';
                    $item->frame_group_name = null;
                    $item->frame_type_name = null;
                    $item->color_name = null;
                    // Money columns first, then the accessory resets below win over them.
                    if (is_array($priced)) {
                        $item->fill($this->orderCreation->pricingAttributes($priced));
                    } else {
                        $item->base_price = (int) $matchedMeka->price;
                        $item->line_total = (int) $matchedMeka->price * max(1, (int) $item->quantity);
                    }
                    $item->has_stand = false;
                    $item->stand_price = 0;
                    $item->has_hook = false;
                    $item->album_box = false;
                    $item->album_box_type = null;
                    $item->box_price = 0;
                    $item->box_quantity = 0;
                    $item->album_lining = false;
                    $item->lining_price = 0;

                    $item->notes = ltrim(trim((string) $item->notes).' | '.$itemNoteAppend, ' |');
                    $item->print_note = ltrim(trim((string) $item->print_note).' - '.$itemNoteAppend, ' -');
                    $item->cnc_note = ltrim(trim((string) $item->cnc_note).' - BỎ HOÀN THIỆN KHUNG/GỖ (CHỈ ÉP MEKA)', ' -');
                    $item->save();

                    $newGoodsSubtotal += (int) $item->line_total;
                    $conversionNotes[] = "Đổi [{$oldShortName}] -> [Chỉ ép meka {$sizeKey}] (".number_format((int) $item->line_total).'đ)';
                } else {
                    // 3. Sản phẩm cần hoàn thiện khác chưa có mã/giá trong CHỈ ÉP MEKA (4K):
                    // Ghi rõ "Kế toán sẽ kiểm tra và tính lại giá tiền cho Quý khách"
                    $hasUnpricedItems = true;
                    $sizeLabel = $sizeKey !== '' ? $sizeKey : 'theo cỡ ảnh';
                    $unpricedLabel = "Chỉ ép meka {$sizeLabel} (Đổi từ: {$oldShortName} — Kế toán sẽ kiểm tra và tính lại giá tiền cho Quý khách)";
                    $unpricedNote = "Khách dừng lại tại đây (Đơn đã in): Đổi từ [{$oldShortName}] sang [Chỉ ép meka {$sizeLabel}] — BỎ KHUNG GỖ — Kế toán sẽ kiểm tra và tính lại giá tiền cho Quý khách";

                    $item->product_name = $unpricedLabel.($sizeKey !== '' ? ' - '.$sizeKey : '');
                    $item->frame_group_name = null;
                    $item->frame_type_name = null;
                    $item->color_name = null;
                    $item->has_stand = false;
                    $item->stand_price = 0;
                    $item->has_hook = false;
                    $item->album_box = false;
                    $item->album_box_type = null;
                    $item->box_price = 0;
                    $item->box_quantity = 0;
                    $item->album_lining = false;
                    $item->lining_price = 0;
                    $item->display_size_breakdown = null;
                    $item->notes = ltrim(trim((string) $item->notes).' | '.$unpricedNote, ' |');
                    $item->print_note = ltrim(trim((string) $item->print_note).' - '.$unpricedNote, ' -');
                    $item->cnc_note = ltrim(trim((string) $item->cnc_note).' - BỎ HOÀN THIỆN KHUNG/GỖ (CHỈ ÉP MEKA)', ' -');
                    $item->save();

                    $newGoodsSubtotal += (int) ($item->line_total ?? 0);
                    $conversionNotes[] = "Đổi [{$oldShortName}] -> [Chỉ ép meka {$sizeLabel}] (Kế toán sẽ kiểm tra và tính lại giá tiền cho Quý khách)";
                }
            }

            $rushSurcharge = 0;
            if ($order->rush && (int) $order->rush_surcharge > 0) {
                $rushSurcharge = (int) round($newGoodsSubtotal * Order::RUSH_SURCHARGE_RATE);
            }
            $order->rush_surcharge = $rushSurcharge;
            $order->total_amount = $newGoodsSubtotal + $rushSurcharge;
            if ($order->isPausedOrder()) {
                $order->cancel_reason = null;
            }

            $summaryText = implode('; ', $conversionNotes);
            $accountantBanner = $hasUnpricedItems
                ? '[KHÁCH DỪNG LẠI TẠI ĐÂY - ĐƠN ĐÃ IN - ĐỔI SANG CHỈ ÉP MEKA]: Kế toán sẽ kiểm tra và tính lại giá tiền cho Quý khách. Chi tiết: '.$summaryText
                : '[KHÁCH DỪNG LẠI TẠI ĐÂY - ĐƠN ĐÃ IN - ĐỔI SANG CHỈ ÉP MEKA]: Kế toán kiểm tra và tính lại giá tiền cho khách. Chi tiết: '.$summaryText;

            $order->notes = ltrim(trim((string) $order->notes)."\n".$accountantBanner);
            $order->save();

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => $order->status,
                'user_id' => Auth::id(),
                'note' => $accountantBanner,
            ]);

            DB::commit();

            $customerName = $this->resolveWorkshopCustomerName($order);
            $this->callAiOrderEndpoint('/api/order-cancel-notice', [
                'order_code' => $order->code,
                'customer_name' => $customerName,
                'created_at' => $order->created_at?->toIso8601String(),
                'reason' => $accountantBanner,
                'mode' => 'stop_at_printed',
            ]);

            $this->triggerAdminOrderAlert(
                $order,
                'ORDER_STOP_MEKA',
                'critical',
                "ĐƠN #{$order->code} ({$customerName}) DỪNG TẠI ĐÂY -> CHỈ ÉP MEKA",
                "Khách bấm DỪNG LẠI TẠI ĐÂY (Đơn đã in): Vẫn tiếp tục in ảnh nhưng đổi sang CHỈ ÉP MEKA (BỎ HOÀN THIỆN KHUNG/GỖ). {$accountantBanner}"
            );

            $this->appendCounterPrintNote($order, 'STOP_AT_PRINTED_MEKA', $accountantBanner);

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Đã cập nhật đơn hàng sang Chỉ ép meka và thông báo cho bộ phận sản xuất & kế toán.', new OrderResource($order));
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error('[SidebarOrderAction] stopAtPrintedMekaOnly error', [
                'order_id' => $id,
                'message' => $e->getMessage(),
            ]);

            return $this->apiResponse(false, 'Cập nhật đơn hàng thất bại: '.$e->getMessage());
        }
    }

    /**
     * Khách bấm nút "Sửa Đơn" trên Sidebar:
     * - Kiểm tra nếu đơn đã vào `@GHEP_KHUNG` -> trả về `in_ghep_khung = true` để hiện Modal 3 (ĐƠN HÀNG ĐÃ ĐƯỢC IN).
     * - Nếu chưa vào `@GHEP_KHUNG`:
     *   + Lưu snapshot danh sách ảnh hiện tại trước khi sửa.
     *   + Gắn cờ `PAUSED_EDIT_MARKER` (`[TẠM DỪNG SỬA ĐƠN]`) để đơn hiển thị cờ Tạm dừng cùng cột trạng thái Hủy đơn và mở khóa sửa đơn cho khách.
     *   + Đổi tên thư mục nhận đơn trên máy xưởng thành `@@@@@ TẠM DỪNG {TÊN KHÁCH} {MÃ ĐƠN} - @@@@@`.
     */
    public function pauseForEdit(Request $request, $id): JsonResponse
    {
        try {
            $order = $this->resolveCustomerOwnedOrder($request, (int) $id);
            if (! $order) {
                return $this->apiResponse(false, 'Không tìm thấy đơn hàng.', [], 404);
            }

            if ($order->status === Order::STATUS_CANCELLED) {
                return $this->apiResponse(false, "Đơn hàng #{$order->code} đã hủy nên không thể sửa.");
            }

            if (in_array($order->status, [Order::STATUS_PRODUCED, Order::STATUS_DELIVERING, Order::STATUS_DELIVERED], true)) {
                return $this->apiResponse(false, "Đơn hàng #{$order->code} đã hoàn thiện sản xuất / giao hàng nên không thể tạm dừng sửa đơn.");
            }

            if ($this->isOrderInGhepKhungDb($order)) {
                return $this->apiResponse(false, 'Đơn hàng đã được in.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'in_ghep_khung' => true,
                    'state' => 'IN_GHEP_KHUNG',
                ]);
            }

            $customerName = $this->resolveWorkshopCustomerName($order);
            $requiresPayment = $order->requiresPaymentConfirmation();

            if (! $requiresPayment) {
                $aiPause = $this->callAiOrderEndpoint('/api/order-pause', [
                    'order_code' => $order->code,
                    'customer_name' => $customerName,
                    'created_at' => $order->created_at?->toIso8601String(),
                    'reason' => 'Khách hàng bấm Sửa Đơn (tạm dừng để thay/thêm file ảnh)',
                ]);

                if (! empty($aiPause['in_ghep_khung']) && empty($aiPause['success'])) {
                    return $this->apiResponse(false, 'Đơn hàng đã được in.', [
                        'order_id' => $order->id,
                        'order_code' => $order->code,
                        'in_ghep_khung' => true,
                        'state' => 'IN_GHEP_KHUNG',
                    ]);
                }
            }

            // Lưu snapshot ảnh gốc và thông số chi tiết của đơn trước khi khách sửa
            $snapshotDir = storage_path('app/order_pause_snapshots');
            if (! is_dir($snapshotDir)) {
                @mkdir($snapshotDir, 0775, true);
            }
            $snapshotFile = "{$snapshotDir}/{$order->code}.json";
            if (! is_file($snapshotFile) || ! $order->isPausedOrder()) {
                $baselineImages = $this->buildComposerImagesForOrder($order);
                $itemsSnapshot = $this->buildOrderChangeSnapshot($order);
                @file_put_contents($snapshotFile, json_encode([
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'paused_at' => now()->toIso8601String(),
                    'images' => $baselineImages,
                    'items_snapshot' => $itemsSnapshot,
                ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            }

            if (! $order->isPausedForCustomerEdit()) {
                $order->cancel_reason = Order::PAUSED_EDIT_MARKER.' Khách đang tạm dừng đơn để sửa file/ảnh ('.now()->format('H:i d/m/Y').')';
                $order->save();

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => $order->status,
                    'user_id' => Auth::id(),
                    'note' => $requiresPayment
                        ? 'Khách bấm Sửa Đơn trên Sidebar (đơn đang chờ thanh toán): Mở khóa để sửa file / thay ảnh.'
                        : 'Khách bấm Sửa Đơn trên Sidebar: Tạm dừng in đơn để sửa file / thay ảnh.',
                ]);

                if (! $requiresPayment) {
                    $this->triggerAdminOrderAlert(
                        $order,
                        'ORDER_PAUSE',
                        'warning',
                        "KHÁCH TẠM DỪNG SỬA ĐƠN #{$order->code} ({$customerName})",
                        "Khách hàng {$customerName} đang tạm dừng đơn #{$order->code} để sửa file / thay ảnh mới. Thư mục nhận đơn trên máy xưởng đã chuyển sang TẠM DỪNG chờ khách bấm Tiếp tục."
                    );
                }
            }

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Đã tạm dừng đơn hàng để quý khách sửa đơn / thay ảnh.', new OrderResource($order));
        } catch (Throwable $e) {
            Log::error('[SidebarOrderAction] pauseForEdit error', [
                'order_id' => $id,
                'message' => $e->getMessage(),
            ]);

            return $this->apiResponse(false, 'Không thể tạm dừng đơn hàng để sửa: '.$e->getMessage());
        }
    }

    /**
     * Khi khách sửa đơn xong (thêm ảnh, bỏ ảnh cũ thay ảnh mới) và bấm nút "Tiếp Tục":
     * - Tính toán phần chênh lệch (Delta): các ảnh cũ đã xoá (`removed_urls`) và các ảnh mới khách vừa thêm/thay (`added_images`).
     * - Chỉ gửi các file ảnh mới vào máy AI Upscale (`/api/order-resume-delta`).
     * - Khi upscale xong, máy AI copy đè vào thư mục đang tạm dừng, đổi tên thư mục về bình thường để tiếp tục in,
     *   và bắn callback gỡ cờ tạm dừng, đưa đơn về trạng thái bình thường.
     */
    public function resumeAfterEdit(Request $request, $id): JsonResponse
    {
        try {
            $order = $this->resolveCustomerOwnedOrder($request, (int) $id);
            if (! $order) {
                return $this->apiResponse(false, 'Không tìm thấy đơn hàng.', [], 404);
            }

            // Đồng bộ ngay OrderItemPhoto (mã QR / sequence) cho các ảnh mới vừa lưu
            try {
                GenerateOrderRecognitionArtifactsJob::dispatchSync($order->id);
            } catch (Throwable $artifactErr) {
                Log::warning('[SidebarOrderAction] GenerateOrderRecognitionArtifactsJob sync warning: '.$artifactErr->getMessage());
            }

            $order->refresh()->load(['items.photos', 'items.product.category', 'user.parentAccount']);
            $snapshotFile = storage_path("app/order_pause_snapshots/{$order->code}.json");

            // Đơn đang ở trạng thái CHỜ THANH TOÁN (`requiresPaymentConfirmation()`):
            // Sau khi khách sửa xong vẫn phải giữ nguyên ở trạng thái chờ thanh toán (`status = created`, `ai_dispatched_at = null`),
            // tuyệt đối KHÔNG đẩy xuống máy AI / máy in. Trạng thái chờ thanh toán chỉ mất khi trực tiếp nhân viên bấm "Đã nhận tiền".
            if ($order->requiresPaymentConfirmation()) {
                @unlink($snapshotFile);

                $order->status = Order::STATUS_CREATED;
                $order->cancel_reason = null;
                $order->save();

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => Order::STATUS_CREATED,
                    'user_id' => Auth::id(),
                    'note' => 'Khách hoàn tất Sửa Đơn — đơn tiếp tục giữ ở trạng thái Chờ thanh toán (chờ nhân viên xác nhận Đã nhận tiền).',
                ]);

                $order->load(['items.product']);

                return $this->apiResponse(true, 'Đã lưu thông tin chỉnh sửa đơn hàng.', new OrderResource($order));
            }

            // Đơn chưa từng dispatch AI (`ai_dispatched_at === null`):
            // Đưa đơn đi đầy đủ qua các bước của hệ thống (AI composer, upscaler, sync xưởng) từ đầu đến cuối.
            if ($order->ai_dispatched_at === null) {
                @unlink($snapshotFile);
                $order->cancel_reason = null;
                $order->save();

                ComposeOrderImagesJob::dispatch($order);

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => $order->status,
                    'user_id' => Auth::id(),
                    'note' => 'Khách hoàn tất Sửa Đơn và bấm Tiếp tục: Chuyển đơn sang hệ thống AI Composer & Upscaler để xử lý in.',
                ]);

                $order->load(['items.product']);

                return $this->apiResponse(true, 'Đã gửi yêu cầu in đơn hàng sang hệ thống AI.', new OrderResource($order));
            }

            $currentImages = $this->buildComposerImagesForOrder($order);
            $oldImages = [];
            $oldItemsSnapshot = null;
            if (is_file($snapshotFile)) {
                $decoded = json_decode((string) @file_get_contents($snapshotFile), true);
                if (is_array($decoded)) {
                    if (isset($decoded['images']) && is_array($decoded['images'])) {
                        $oldImages = $decoded['images'];
                    }
                    if (isset($decoded['items_snapshot']) && is_array($decoded['items_snapshot'])) {
                        $oldItemsSnapshot = $decoded['items_snapshot'];
                    }
                }
            }

            $currentItemsSnapshot = $this->buildOrderChangeSnapshot($order);
            $hasOrderSpecsChanged = ($oldItemsSnapshot !== null)
                ? ($oldItemsSnapshot != $currentItemsSnapshot)
                : false; // legacy snapshot without items_snapshot: decided from the image diff below

            $oldUrlCounts = [];
            $oldSignatureCounts = [];
            foreach ($oldImages as $oldImg) {
                $u = trim((string) ($oldImg['url'] ?? ''));
                if ($u === '') {
                    continue;
                }
                $oldUrlCounts[$u] = ($oldUrlCounts[$u] ?? 0) + 1;
                $sig = implode('|', [
                    $u,
                    (float) ($oldImg['width_cm'] ?? 0),
                    (float) ($oldImg['height_cm'] ?? 0),
                    trim((string) ($oldImg['face_type'] ?? '')),
                    (int) ($oldImg['copies'] ?? 1),
                    trim((string) ($oldImg['product_name'] ?? '')),
                ]);
                $oldSignatureCounts[$sig] = ($oldSignatureCounts[$sig] ?? 0) + 1;
            }

            $currentUrlSet = [];
            $addedImages = [];
            $remainingSigCounts = $oldSignatureCounts;

            foreach ($currentImages as $curImg) {
                $u = trim((string) ($curImg['url'] ?? ''));
                if ($u === '') {
                    continue;
                }
                $currentUrlSet[$u] = true;
                $sig = implode('|', [
                    $u,
                    (float) ($curImg['width_cm'] ?? 0),
                    (float) ($curImg['height_cm'] ?? 0),
                    trim((string) ($curImg['face_type'] ?? '')),
                    (int) ($curImg['copies'] ?? 1),
                    trim((string) ($curImg['product_name'] ?? '')),
                ]);

                if (($remainingSigCounts[$sig] ?? 0) > 0) {
                    $remainingSigCounts[$sig]--;
                } else {
                    $addedImages[] = $curImg;
                }
            }

            $removedUrls = [];
            foreach (array_keys($oldUrlCounts) as $oldUrl) {
                if (! isset($currentUrlSet[$oldUrl])) {
                    $removedUrls[] = $oldUrl;
                }
            }

            if ($oldItemsSnapshot === null) {
                $hasOrderSpecsChanged = ! empty($addedImages) || ! empty($removedUrls);
            }

            $customerName = $this->resolveWorkshopCustomerName($order);
            $isLabMachine = $this->resolveOrderIsLabMachine($order);
            $priorityMark = PriorityCustomerService::resolvePriorityMark($order) ?? 'none';
            $deliveryNotes = trim((string) ($order->delivery_notes ?? ''));

            $aiResume = $this->callAiOrderEndpoint('/api/order-resume-delta', [
                'order_code' => $order->code,
                'customer_name' => $customerName,
                'created_at' => $order->created_at?->toIso8601String(),
                'added_images' => $addedImages,
                'removed_urls' => $removedUrls,
                'all_images' => $currentImages,
                'callback_url' => config('services.workshop.callback_url'),
                'callback_token' => config('services.workshop.callback_token'),
                'delivery_notes' => $deliveryNotes !== '' ? $deliveryNotes : null,
                'rush' => (bool) $order->rush,
                'is_staff_rush' => (bool) $order->is_staff_rush,
                'priority_mark' => $priorityMark,
                'is_lab' => $isLabMachine,
            ]);

            @unlink($snapshotFile);

            // Nếu có phát sinh hoặc bớt số lượng ảnh, thay đổi kích thước, mã khung...:
            // Phải ra thêm 1 phiếu trên máy POS-80 với chữ SỬA ĐƠN để nhân viên biết đơn này chuẩn (phiếu trước bỏ đi).
            // Nếu khách không thay đổi gì thì không in thêm phiếu sau.
            if ($hasOrderSpecsChanged) {
                try {
                    PrintOrderReceiptJob::dispatch($order->id, 'order_edited');
                } catch (Throwable $printErr) {
                    Log::warning('[OrderResume] PrintOrderReceiptJob dispatch warning: '.$printErr->getMessage());
                }
            }

            $hasNoChanges = empty($addedImages) && empty($removedUrls);
            $hasNoAddedImages = empty($addedImages);
            $enqueuedDelta = ! empty($aiResume['enqueued_delta_job'])
                || (! empty($aiResume['queued_images_count']) && (int) $aiResume['queued_images_count'] > 0);
            $completedImmediately = $hasNoAddedImages
                || (((bool) ($aiResume['completed_immediately'] ?? false) || $hasNoChanges) && ! $enqueuedDelta);

            if ($completedImmediately) {
                $order->cancel_reason = null;
                $isStillProcessingAi = ! empty($aiResume['was_job_unfinished']);
                if ($order->status === Order::STATUS_CREATED && $order->ai_dispatched_at !== null && ! $isStillProcessingAi) {
                    $order->status = Order::STATUS_PRINTING;
                }
                $order->save();

                $logNote = ! $hasOrderSpecsChanged
                    ? 'Khách bấm Tiếp tục (không thay đổi file/ảnh/quy cách): Tiếp tục tiến trình in bình thường (không in thêm phiếu).'
                    : 'Khách hoàn tất Sửa Đơn và bấm Tiếp tục (có thay đổi quy cách/ảnh) — đã mở khóa thư mục in và phát sinh in phiếu SỬA ĐƠN trên máy POS-80.';

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => $order->status,
                    'user_id' => Auth::id(),
                    'note' => $logNote,
                ]);
            } else {
                // Có ảnh mới đang chạy qua AI Upscale -> giữ cờ tạm dừng đang đồng bộ cho tới khi printer_sync copy đè xong và bắn callback RESUMED_PRINTER_SYNC_DONE
                $order->cancel_reason = Order::PAUSED_SYNCING_MARKER.' Đang upscale & copy đè '.count($addedImages).' ảnh mới khách thay ('.now()->format('H:i d/m/Y').')';
                if ($order->ai_dispatched_at === null) {
                    $order->ai_dispatched_at = now();
                }
                $order->save();

                $logNote = 'Khách hoàn tất Sửa Đơn và bấm Tiếp tục: Đang upscale '.count($addedImages).' file ảnh mới để ghi đè vào thư mục in'
                    .($hasOrderSpecsChanged ? ' (phát sinh in phiếu SỬA ĐƠN trên máy POS-80).' : '.');

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => $order->status,
                    'user_id' => Auth::id(),
                    'note' => $logNote,
                ]);
            }

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Đã gửi yêu cầu tiếp tục in đơn hàng.', new OrderResource($order));
        } catch (Throwable $e) {
            Log::error('[SidebarOrderAction] resumeAfterEdit error', [
                'order_id' => $id,
                'message' => $e->getMessage(),
            ]);

            return $this->apiResponse(false, 'Không thể tiếp tục đơn hàng: '.$e->getMessage());
        }
    }

    private function resolveCustomerOwnedOrder(Request $request, int $id): ?Order
    {
        $auth = $request->user();
        $query = Order::with(['items.product.category', 'items.photos', 'user.parentAccount']);

        if ($auth instanceof User) {
            $visibleIds = $auth->visibleOrderUserIds();
            if ($visibleIds !== null) {
                $query->whereIn('user_id', $visibleIds);
            }
        } else {
            $query->where('user_id', Auth::id());
        }

        return $query->find($id);
    }

    private function isOrderInGhepKhungDb(Order $order): bool
    {
        return in_array($order->status, [Order::STATUS_PRINTED, Order::STATUS_IN_PRODUCTION], true)
            || $order->hasItemInGhepKhung();
    }

    private function resolveWorkshopCustomerName(Order $order): string
    {
        $customerName = trim((string) ($order->shop_name ?? ''))
            ?: trim((string) ($order->customer_name ?? ''))
            ?: trim((string) ($order->delivery_name ?? ''))
            ?: $order->code;

        if ($this->resolveOrderIsLabMachine($order) && ! preg_match('/\bLAB\b/i', $customerName)) {
            $customerName = "{$customerName} LAB";
        }

        return $customerName;
    }

    private function resolveOrderIsLabMachine(Order $order): bool
    {
        $togglesFile = storage_path('app/compositor_toggles_config.json');
        if (is_file($togglesFile)) {
            $togglesRaw = @file_get_contents($togglesFile);
            $togglesData = is_string($togglesRaw) ? json_decode($togglesRaw, true) : null;
            if (is_array($togglesData) && ! empty($togglesData['lab_4k_all_customers'])) {
                return true;
            }
        }

        $orderUser = $order->user;
        if (! $orderUser) {
            return false;
        }
        $owner = $orderUser->isSubaccount() ? ($orderUser->parentAccount ?? $orderUser) : $orderUser;

        return (bool) ($owner?->convention?->print_lab_machine);
    }

    /**
     * Dựng bản chụp thông số chi tiết của đơn (items, số lượng, kích thước, mã khung, phụ kiện, ảnh...)
     * để đối chiếu xem khách có thực sự thay đổi gì không khi sửa đơn.
     *
     * @return array<string, mixed>
     */
    private function buildOrderChangeSnapshot(Order $order): array
    {
        $order->loadMissing(['items.product.category']);
        $itemsData = [];

        foreach ($order->items->sortBy('id') as $item) {
            $rawImages = is_array($item->images) ? $item->images : [];
            $normalizedImages = [];
            foreach ($rawImages as $img) {
                if (is_string($img) && trim($img) !== '') {
                    $u = trim($img);
                    $path = parse_url($u, PHP_URL_PATH) ?: $u;
                    $normalizedImages[] = ltrim($path, '/');
                }
            }
            sort($normalizedImages);

            $itemsData[] = [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => trim((string) ($item->product?->name ?: $item->product_name)),
                'quantity' => (int) ($item->quantity ?? 1),
                'uploaded_quantity' => (int) ($item->uploaded_quantity ?? 0),
                'width_cm' => round((float) ($item->width_cm ?? 0), 2),
                'height_cm' => round((float) ($item->height_cm ?? 0), 2),
                'is_custom_size' => (bool) $item->is_custom_size,
                'frame_type_name' => trim((string) ($item->frame_type_name ?? '')),
                'frame_group_name' => trim((string) ($item->frame_group_name ?? '')),
                'face_type_name' => trim((string) ($item->face_type_name ?? '')),
                'color_name' => trim((string) ($item->color_name ?? '')),
                'album_lining' => (bool) $item->album_lining,
                'album_box' => (bool) $item->album_box,
                'album_box_type' => trim((string) ($item->album_box_type ?? '')),
                'has_stand' => (bool) $item->has_stand,
                'has_hook' => (bool) $item->has_hook,
                'notes' => trim((string) ($item->notes ?? '')),
                'images' => $normalizedImages,
            ];
        }

        return [
            'delivery_notes' => trim((string) ($order->delivery_notes ?? '')),
            'notes' => trim((string) ($order->notes ?? '')),
            'rush' => (bool) $order->rush,
            'items' => $itemsData,
        ];
    }

    /**
     * Dựng mảng ảnh chuẩn gửi sang AI Upscale (tương đương ComposeOrderImagesJob) để đối chiếu Delta khi Sửa Đơn.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buildComposerImagesForOrder(Order $order): array
    {
        $order->loadMissing(['items.photos', 'items.product.category']);
        $baseUrl = rtrim((string) config('app.url'), '/');
        $images = [];

        foreach ($order->items as $item) {
            $itemImages = is_array($item->images) ? $item->images : [];
            $itemOriginals = is_array($item->original_images) ? $item->original_images : [];
            $widthCm = (float) ($item->width_cm ?? 10);
            $heightCm = (float) ($item->height_cm ?? 15);
            $faceType = $item->isAlbum() ? 'album' : (trim((string) ($item->face_type_name ?? '')) ?: null);
            $copies = max(1, (int) ($item->quantity ?? 1));
            $rawNotes = trim((string) ($item->notes ?? ''));
            if ($rawNotes !== '' && preg_match('/\.(?:jpe?g|png|webp|tif|tiff|psd)$/i', $rawNotes)) {
                $clientFolder = trim((string) ($item->product?->name ?: $item->product_name));
            } else {
                $clientFolder = $rawNotes !== '' ? $rawNotes : trim((string) ($item->product?->name ?: $item->product_name));
            }

            $photosBySequence = $item->photos->keyBy(fn ($photo) => (int) $photo->sequence);
            $itemQrPayload = $item->photos->first()?->group_qr_payload ?: "{$order->code}-ITEM{$item->id}";

            foreach ($itemImages as $idx => $url) {
                if (! is_string($url) || trim($url) === '') {
                    continue;
                }

                $previewUrl = trim($url);
                if (str_starts_with($previewUrl, '/')) {
                    $previewUrl = $baseUrl.$previewUrl;
                }

                $matchedPhoto = $photosBySequence->get($idx + 1);
                $originalUrl = $this->resolveStoredOriginalUrlForOrder($itemOriginals[$idx] ?? null, $baseUrl)
                    ?? $this->resolveOriginalImageUrlForOrder($previewUrl, $baseUrl);

                $storedClientNames = is_array($item->client_filenames) ? $item->client_filenames : [];
                $clientFilename = isset($storedClientNames[$idx]) && trim((string) $storedClientNames[$idx]) !== ''
                    ? trim((string) $storedClientNames[$idx])
                    : basename(parse_url($originalUrl ?? $previewUrl, PHP_URL_PATH) ?: ($originalUrl ?? $previewUrl));

                $images[] = [
                    'url' => $originalUrl ?? $previewUrl,
                    'width_cm' => $widthCm,
                    'height_cm' => $heightCm,
                    'photo_code' => $matchedPhoto?->code,
                    'group_qr_payload' => $matchedPhoto?->group_qr_payload ?? $itemQrPayload,
                    'face_type' => $faceType,
                    'copies' => $copies,
                    'client_filename' => $clientFilename,
                    'client_folder' => $clientFolder,
                    'product_name' => $item->product?->name ?: $item->product_name,
                    'album_lining' => (bool) $item->album_lining,
                ];
            }
        }

        return $images;
    }

    private function resolveStoredOriginalUrlForOrder(?string $stored, string $baseUrl): ?string
    {
        if (! is_string($stored) || trim($stored) === '') {
            return null;
        }

        $path = parse_url(trim($stored), PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }

        $relative = ltrim($path, '/');
        if (str_starts_with($relative, 'storage/')) {
            $relative = substr($relative, strlen('storage/'));
        }

        if (! Storage::disk('public')->exists($relative)) {
            return null;
        }

        return $baseUrl.'/storage/'.$relative;
    }

    private function resolveOriginalImageUrlForOrder(string $previewUrl, string $baseUrl): ?string
    {
        $path = parse_url($previewUrl, PHP_URL_PATH);
        if (! is_string($path) || $path === '') {
            return null;
        }

        $relative = ltrim($path, '/');
        if (str_starts_with($relative, 'storage/')) {
            $relative = substr($relative, strlen('storage/'));
        }

        $originalRelative = $this->resolveOriginalPathFromPreview($relative);
        if ($originalRelative === null || ! Storage::disk('public')->exists($originalRelative)) {
            return null;
        }

        return $baseUrl.'/storage/'.$originalRelative;
    }

    /**
     * Gọi sang máy chủ AI Upscale (`services.workshop.url`).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function callAiOrderEndpoint(string $endpointPath, array $payload): array
    {
        $baseUrl = rtrim((string) config('services.workshop.url'), '/');
        $apiKey = (string) config('services.image_composer.api_key', '');
        $url = $baseUrl.'/'.ltrim($endpointPath, '/');

        try {
            $response = Http::timeout(12)
                ->withHeaders([
                    'X-API-Key' => $apiKey,
                    'Accept' => 'application/json',
                ])
                ->post($url, $payload);

            if ($response->successful()) {
                return (array) $response->json();
            }

            Log::warning("[SidebarOrderAction] AI endpoint {$endpointPath} returned HTTP ".$response->status(), [
                'body' => $response->body(),
            ]);
        } catch (Throwable $e) {
            Log::warning("[SidebarOrderAction] AI endpoint {$endpointPath} unreachable: ".$e->getMessage());
        }

        return [];
    }

    /**
     * Đồng bộ delta sang máy AI khi đơn đã từng dispatch AI được sửa trực tiếp qua updateItems.
     * Đảm bảo ảnh mới khách sửa đi đủ qua các bước (AI composer, upscale, sync máy in).
     */
    private function syncDeltaToAiAfterDirectUpdate(Order $order): void
    {
        $currentImages = $this->buildComposerImagesForOrder($order);
        if (empty($currentImages)) {
            return;
        }

        $customerName = $this->resolveWorkshopCustomerName($order);
        $isLabMachine = $this->resolveOrderIsLabMachine($order);
        $priorityMark = PriorityCustomerService::resolvePriorityMark($order) ?? 'none';
        $deliveryNotes = trim((string) ($order->delivery_notes ?? ''));

        $this->callAiOrderEndpoint('/api/order-resume-delta', [
            'order_code' => $order->code,
            'customer_name' => $customerName,
            'created_at' => $order->created_at?->toIso8601String(),
            'added_images' => $currentImages,
            'removed_urls' => [],
            'all_images' => $currentImages,
            'callback_url' => config('services.workshop.callback_url'),
            'callback_token' => config('services.workshop.callback_token'),
            'delivery_notes' => $deliveryNotes !== '' ? $deliveryNotes : null,
            'rush' => (bool) $order->rush,
            'is_staff_rush' => (bool) $order->is_staff_rush,
            'priority_mark' => $priorityMark,
            'is_lab' => $isLabMachine,
        ]);
    }

    private function triggerAdminOrderAlert(
        Order $order,
        string $source,
        string $severity,
        string $title,
        string $message
    ): void {
        try {
            $customerName = $order->shop_name ?: ($order->customer_name ?: 'Khách lẻ');
            DB::table('system_alerts')->insert([
                'source' => $source,
                'order_code' => $order->code,
                'customer_name' => $customerName,
                'severity' => $severity,
                'title' => $title,
                'message' => $message,
                'error_detail' => $message,
                'status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('[SidebarOrderAction] triggerAdminOrderAlert failed: '.$e->getMessage());
        }
    }

    private function appendCounterPrintNote(Order $order, string $actionType, string $noteText): void
    {
        CounterPrintNoteService::append(
            content: $noteText,
            author: 'Hệ thống',
            title: 'GHI CHÚ CHO QUẦY',
            order: $order,
            actionType: $actionType
        );
    }

    /**
     * In thêm 1 ảnh từ đơn hàng đã in trong vòng 1-2 tháng (62 ngày):
     * - Tạo đơn hàng mới độc lập (mã đơn mới, hoá đơn mới, chiết khấu khách hàng).
     * - Bỏ qua thời gian chờ 20 phút và bỏ qua chạy lại GPU Upscale.
     * - Máy AI tự động tìm đúng file đã upscale của khách trong thư mục ảnh đã in, tạo thư mục đơn mới +
     *   gán mã QR đơn mới (<new_order_code>-ITEM<new_item_id>), lưu bản gốc tại
     *
     *   @DONE\Đã in hôm nay và đưa thẳng vào @GHEP_KHUNG hôm nay.
     */
    public function reprintPhoto(Request $request, $id): JsonResponse
    {
        try {
            /** @var User|null $auth */
            $auth = $request->user();
            if (! $auth instanceof User) {
                return $this->apiResponse(false, 'Vui lòng đăng nhập để thực hiện thao tác này.');
            }

            if ($auth->status !== User::ACTIVE) {
                return $this->apiResponse(false, 'Tài khoản của bạn chưa được kích hoạt.');
            }

            $sourceOrder = $this->resolveCustomerOwnedOrder($request, (int) $id);
            if (! $sourceOrder) {
                return $this->apiResponse(false, 'Không tìm thấy đơn hàng gốc hoặc bạn không có quyền thao tác.', [], 404);
            }

            if ($sourceOrder->status === Order::STATUS_CANCELLED) {
                return $this->apiResponse(false, 'Đơn hàng gốc đã bị hủy, không thể in thêm từ đơn này.');
            }

            if ($sourceOrder->created_at && $sourceOrder->created_at->lt(now()->subDays(62)->startOfDay())) {
                return $this->apiResponse(false, 'Chỉ hỗ trợ In Thêm cho các đơn hàng trong vòng 2 tháng (62 ngày) gần nhất.');
            }

            $isPrintedOrDispatched = $sourceOrder->ai_dispatched_at !== null
                || in_array($sourceOrder->status, [
                    Order::STATUS_PRINTING,
                    Order::STATUS_PRINTED,
                    Order::STATUS_IN_PRODUCTION,
                    Order::STATUS_PRODUCED,
                    Order::STATUS_DELIVERING,
                    Order::STATUS_DELIVERED,
                ], true);

            if (! $isPrintedOrDispatched) {
                return $this->apiResponse(false, 'Đơn hàng này đang trong thời gian chờ sửa đơn (chưa in). Quý khách có thể sửa trực tiếp trên đơn.');
            }

            $validated = $request->validate([
                'source_item_id' => ['required', 'integer'],
                'photo_index' => ['required', 'integer', 'min:0'],
                'product_id' => ['required', 'integer', 'exists:products,id'],
                'quantity' => ['required', 'integer', 'min:1', 'max:200'],
                'is_custom_size' => ['nullable', 'boolean'],
                'custom_width_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
                'custom_height_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
                'custom_material' => ['nullable', 'string', 'max:50'],
                'custom_frame_code' => ['nullable', 'string', 'max:50'],
                'custom_frame_color' => ['nullable', 'string', 'max:50'],
                'pricing_size_label' => ['nullable', 'string', 'max:50'],
                'orientation' => ['nullable', 'string', 'max:20'],
                'has_stand' => ['nullable', 'boolean'],
                'has_hook' => ['nullable', 'boolean'],
                'album_box' => ['nullable', 'boolean'],
                'album_box_type' => ['nullable', 'string', 'in:standard,premium,photo'],
                'rush' => ['nullable', 'boolean'],
                'notes' => ['nullable', 'string', 'max:1000'],
                'delivery_notes' => ['nullable', 'string', 'max:1000'],
            ]);

            $sourceItemId = (int) $validated['source_item_id'];
            $photoIndex = (int) $validated['photo_index'];

            $sourceOrder->loadMissing(['items.photos', 'items.product.category']);

            $sourceItemIndex = 0;
            /** @var OrderItem|null $sourceItem */
            $sourceItem = null;
            foreach ($sourceOrder->items->values() as $idx => $candidateItem) {
                if ((int) $candidateItem->id === $sourceItemId) {
                    $sourceItem = $candidateItem;
                    $sourceItemIndex = $idx + 1;
                    break;
                }
            }

            if (! $sourceItem) {
                return $this->apiResponse(false, 'Không tìm thấy mục sản phẩm gốc trong đơn hàng.');
            }

            $sourceImages = is_array($sourceItem->images) ? array_values($sourceItem->images) : [];
            if (! isset($sourceImages[$photoIndex]) || ! is_string($sourceImages[$photoIndex]) || trim($sourceImages[$photoIndex]) === '') {
                return $this->apiResponse(false, 'Không tìm thấy ảnh được chọn trong mục sản phẩm gốc.');
            }

            $selectedImageUrl = trim($sourceImages[$photoIndex]);
            $sourceItemCode = $this->orderCreation->itemCode($sourceOrder->code, $sourceItemIndex);
            $sourceSequence = $photoIndex + 1;
            $sourceFilename = basename(parse_url($selectedImageUrl, PHP_URL_PATH) ?: $selectedImageUrl);

            $storedClientNames = is_array($sourceItem->client_filenames) ? array_values($sourceItem->client_filenames) : [];
            $clientFilename = isset($storedClientNames[$photoIndex]) && is_string($storedClientNames[$photoIndex]) && trim($storedClientNames[$photoIndex]) !== ''
                ? trim($storedClientNames[$photoIndex])
                : $sourceFilename;

            // Đảm bảo file _preview.webp của đơn gốc tồn tại trên ổ đĩa VPS (nếu thiếu thì tự khôi phục từ máy 157 @DONE\Đã in)
            $disk = Storage::disk('public');
            $sourceRelativePath = $this->orderCreation->publicDiskPath($selectedImageUrl);

            if (! $disk->exists($sourceRelativePath)) {
                $restored = $this->restoreOrderPreviewFromAiServer(
                    $sourceOrder->code,
                    $sourceOrder->created_at?->format('Y-m-d') ?? '',
                    $sourceItemCode,
                    $sourceSequence,
                    $sourceFilename,
                    $sourceRelativePath
                );

                if (! $restored || ! $disk->exists($sourceRelativePath)) {
                    return $this->apiResponse(
                        false,
                        "Không tìm thấy dữ liệu ảnh gốc của đơn #{$sourceOrder->code} trên máy chủ lưu trữ để in thêm."
                    );
                }
            }

            // Sao chép file preview của đơn gốc sang thư mục nháp tạm riêng (`reprint_tmp`)
            // để `OrderCreationService::purgeConsumedDraftSources()` chỉ xoá file tạm này
            // và TUYỆT ĐỐI KHÔNG xoá mất file `_preview.webp` của đơn gốc!
            /** @var User $owner */
            $owner = ($auth->parent_user_id && $auth->parentAccount) ? $auth->parentAccount : $auth;
            $tmpUuid = Str::lower((string) Str::ulid());
            $tmpRelativePath = $owner->draftFolder().'/orders/reprint_tmp/'.$tmpUuid.'_preview.webp';
            if (! $disk->copy($sourceRelativePath, $tmpRelativePath)) {
                return $this->apiResponse(false, 'Không thể khởi tạo tệp ảnh tạm cho đơn in thêm.');
            }
            $tmpDraftUrl = '/storage/'.ltrim($tmpRelativePath, '/');

            $customerLabel = trim((string) (
                $owner->shop_name
                ?: $owner->name
                ?: $sourceOrder->shop_name
                ?: $sourceOrder->customer_name
                ?: 'Khách hàng'
            ));
            $timeTag = now()->timezone('Asia/Ho_Chi_Minh')->format('H\hi');
            $coupleName = mb_substr("{$customerLabel} - In thêm từ #{$sourceOrder->code} ({$timeTag})", 0, 255);

            $userNote = trim((string) ($validated['notes'] ?? ''));
            $deliveryNotes = trim((string) ($validated['delivery_notes'] ?? $userNote));
            $reprintBadgeNote = "[In thêm từ đơn #{$sourceOrder->code}]";
            $combinedItemNotes = $userNote !== '' ? "{$reprintBadgeNote} {$userNote}" : $reprintBadgeNote;

            $createPayload = [
                'couple_name' => $coupleName,
                'delivery_name' => $sourceOrder->delivery_name ?: $owner->name,
                'delivery_phone' => $sourceOrder->delivery_phone ?: $owner->phone,
                'delivery_address' => $sourceOrder->delivery_address,
                'address_line' => $sourceOrder->address_line,
                'province' => $sourceOrder->province,
                'delivery_notes' => $deliveryNotes !== '' ? $deliveryNotes : null,
                'notes' => $combinedItemNotes,
                'rush' => (bool) ($validated['rush'] ?? false),
                'skip_auto_ai_dispatch' => true,
                'items' => [
                    [
                        'product_id' => (int) $validated['product_id'],
                        'quantity' => (int) $validated['quantity'],
                        'is_custom_size' => (bool) ($validated['is_custom_size'] ?? false),
                        'custom_width_cm' => $validated['custom_width_cm'] ?? null,
                        'custom_height_cm' => $validated['custom_height_cm'] ?? null,
                        'custom_material' => $validated['custom_material'] ?? null,
                        'custom_frame_code' => $validated['custom_frame_code'] ?? null,
                        'custom_frame_color' => $validated['custom_frame_color'] ?? null,
                        'pricing_size_label' => $validated['pricing_size_label'] ?? null,
                        'orientation' => $validated['orientation'] ?? null,
                        'has_stand' => (bool) ($validated['has_stand'] ?? false),
                        'has_hook' => (bool) ($validated['has_hook'] ?? false),
                        'album_box' => (bool) ($validated['album_box'] ?? false),
                        'album_box_type' => $validated['album_box_type'] ?? null,
                        'notes' => $combinedItemNotes,
                        'images' => [$tmpDraftUrl],
                        'client_filenames' => [$clientFilename],
                    ],
                ],
            ];

            $newOrder = $this->orderCreation->create($createPayload, $auth, $auth, false);

            // Đánh dấu đơn mới đã đẩy AI (chặn mọi lệnh hẹn giờ/chạy lại upscale) và chuyển sang Đang in
            $newOrder->forceFill([
                'ai_dispatched_at' => now(),
                'status' => Order::STATUS_PRINTING,
            ])->save();

            $newOrder->load(['items.photos', 'items.product.category', 'user.parentAccount']);

            /** @var OrderItem|null $newItem */
            $newItem = $newOrder->items->first();
            $newItemCode = $this->orderCreation->itemCode($newOrder->code, 1);
            $newPhoto = $newItem?->photos?->first();
            $groupQrPayload = $newPhoto?->group_qr_payload ?: "{$newOrder->code}-ITEM{$newItem?->id}";
            $photoCode = $newPhoto?->code ?: "{$newItemCode}-001";

            // Sao chép cả file gốc chất lượng cao sang đơn mới nếu đơn gốc vẫn còn file gốc trên VPS
            $sourceOriginalImages = is_array($sourceItem->original_images) ? array_values($sourceItem->original_images) : [];
            $sourceOriginalUrl = isset($sourceOriginalImages[$photoIndex]) && is_string($sourceOriginalImages[$photoIndex]) && trim($sourceOriginalImages[$photoIndex]) !== ''
                ? trim($sourceOriginalImages[$photoIndex])
                : '';
            $newOriginalUrl = '';
            if ($sourceOriginalUrl !== '' && $newItem) {
                $sourceOriginalDiskPath = $this->orderCreation->publicDiskPath($sourceOriginalUrl);
                if ($disk->exists($sourceOriginalDiskPath)) {
                    $newPreviewFirst = is_array($newItem->images) && ! empty($newItem->images[0]) ? (string) $newItem->images[0] : '';
                    if ($newPreviewFirst !== '') {
                        $newPreviewDiskPath = $this->orderCreation->publicDiskPath($newPreviewFirst);
                        $newOrderDir = dirname($newPreviewDiskPath);
                        $origExt = pathinfo($sourceOriginalDiskPath, PATHINFO_EXTENSION) ?: 'jpg';
                        $newOrigBase = preg_replace('/_preview\.webp$/i', '.'.$origExt, basename($newPreviewDiskPath)) ?: ('img_001.'.$origExt);
                        $newOriginalDiskPath = $newOrderDir.'/'.$newOrigBase;
                        if ($disk->copy($sourceOriginalDiskPath, $newOriginalDiskPath)) {
                            $newOriginalUrl = '/storage/'.ltrim($newOriginalDiskPath, '/');
                            $newItem->forceFill([
                                'original_images' => [$newOriginalUrl],
                            ])->save();
                        }
                    }
                }
            }

            // Xác định tên file đích chuẩn xưởng (bỏ _preview.webp -> .jpg)
            $newMovedPreview = is_array($newItem?->images) && ! empty($newItem->images[0])
                ? (string) $newItem->images[0]
                : '';
            $targetBase = basename(parse_url($newMovedPreview, PHP_URL_PATH) ?: $newMovedPreview);
            $targetFilename = preg_replace('/_preview\.webp$/i', '.jpg', $targetBase) ?: 'img_001.jpg';
            if (! preg_match('/\.(?:jpe?g|png|webp|tif|tiff)$/i', $targetFilename)) {
                $targetFilename .= '.jpg';
            }

            $faceTypeLabel = $newItem ? $this->resolveReprintFaceTypeLabel($newItem) : '4K (~ meka)';
            $workshopCustomerName = $this->resolveWorkshopCustomerName($newOrder);
            $isLabMachine = $this->resolveOrderIsLabMachine($newOrder);
            $priorityMark = PriorityCustomerService::resolvePriorityMark($newOrder) ?? 'none';
            $baseUrl = rtrim((string) config('app.url'), '/');
            // Ưu tiên fallbackImageUrl là file gốc chất lượng cao, tuyệt đối không dùng _preview.webp
            $fallbackImageUrl = '';
            if ($newOriginalUrl !== '') {
                $fallbackImageUrl = str_starts_with($newOriginalUrl, 'http') ? $newOriginalUrl : $baseUrl.$newOriginalUrl;
            } elseif ($newMovedPreview !== '' && ! str_contains($newMovedPreview, '_preview.webp')) {
                $fallbackImageUrl = str_starts_with($newMovedPreview, 'http') ? $newMovedPreview : $baseUrl.$newMovedPreview;
            }

            $aiPayload = [
                'source_order_code' => $sourceOrder->code,
                'source_order_date' => $sourceOrder->created_at?->format('Y-m-d') ?? '',
                'source_item_code' => $sourceItemCode,
                'source_sequence' => $sourceSequence,
                'source_filename' => $sourceFilename,
                'source_width_cm' => (float) ($sourceItem->width_cm ?? 0),
                'source_height_cm' => (float) ($sourceItem->height_cm ?? 0),
                'new_order_code' => $newOrder->code,
                'new_item_code' => $newItemCode,
                'group_qr_payload' => $groupQrPayload,
                'photo_code' => $photoCode,
                'customer_name' => $workshopCustomerName,
                'shop_slug' => $owner->storageFolderSlug(),
                'is_lab' => $isLabMachine,
                'rush' => (bool) $newOrder->rush,
                'is_staff_rush' => (bool) $newOrder->is_staff_rush,
                'priority_mark' => $priorityMark,
                'delivery_notes' => $deliveryNotes,
                'width_cm' => (float) ($newItem?->width_cm ?? 20),
                'height_cm' => (float) ($newItem?->height_cm ?? 30),
                'face_type' => $faceTypeLabel,
                'copies' => max(1, (int) ($newItem?->quantity ?? 1)),
                'target_filename' => $targetFilename,
                'product_name' => (string) ($newItem?->product?->name ?: $newItem?->product_name ?: ''),
                'client_filename' => $clientFilename,
                'client_folder' => (string) ($newItem?->product?->name ?: $newItem?->product_name ?: $faceTypeLabel),
                'fallback_image_url' => $fallbackImageUrl,
            ];

            $aiResult = $this->callAiOrderEndpoint('/api/reprint-to-ghep-khung', $aiPayload);

            // Tạo artifacts nhận diện & in phiếu lệnh sản xuất POS-80 cho đơn mới
            GenerateOrderRecognitionArtifactsJob::dispatch($newOrder->id);
            PrintOrderReceiptJob::dispatch($newOrder->id, 'order_created');

            OrderStatusLog::create([
                'order_id' => $newOrder->id,
                'status' => Order::STATUS_PRINTING,
                'user_id' => $auth->id,
                'note' => "Đơn In Thêm từ đơn gốc #{$sourceOrder->code} (ảnh #{$sourceSequence}: {$clientFilename}) — đã lấy file đã in đưa thẳng vào @GHEP_KHUNG (bỏ qua chờ 20 phút & bỏ qua upscale).",
            ]);

            $newOrder->refresh()->load([
                'items.product.category',
                'items.photos',
                'statusLogs' => fn ($q) => $q->with('user:id,name')->orderBy('created_at'),
            ]);

            return $this->apiResponse(
                true,
                "Đã tạo đơn In Thêm #{$newOrder->code} và chuyển thẳng vào khâu ghép in!",
                new OrderResource($newOrder)
            );
        } catch (ValidationException $ve) {
            $firstErr = collect($ve->errors())->flatten()->first() ?: 'Dữ liệu không hợp lệ.';

            return $this->apiResponse(false, (string) $firstErr, $ve->errors());
        } catch (Throwable $e) {
            Log::error('[ReprintPhoto] Failed to create reprint order', [
                'source_order_id' => $id,
                'user_id' => Auth::id(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->apiResponse(false, 'Không thể tạo đơn in thêm: '.$e->getMessage());
        }
    }

    private function resolveReprintFaceTypeLabel(OrderItem $item): string
    {
        if ($item->isAlbum()) {
            return 'album';
        }

        $catId = (int) ($item->product?->product_category_id ?? 0);
        $catCode = strtoupper(trim((string) ($item->product?->category?->code ?? '')));
        $catName = mb_strtoupper(trim((string) ($item->product?->category?->name ?? '')));
        $pCode = strtoupper(trim((string) ($item->product?->code ?? $item->product_code ?? '')));
        $pName = strtoupper(trim((string) ($item->product?->name ?? $item->product_name ?? '')));
        $faceName = mb_strtoupper(trim((string) ($item->face_type_name ?? '')));

        if ($catId === 13 || $catCode === 'STD' || str_contains($catName, 'STANDEE') || str_starts_with($pCode, 'STD') || str_starts_with($pName, 'STD') || str_contains($pName, 'STANDEE')) {
            $combined = "{$pCode} {$pName} {$faceName}";
            if (str_contains($combined, '4KM') || str_contains($combined, '4K MỜ') || str_contains($combined, '4K MO') || $faceName === 'MỜ' || $faceName === 'MO') {
                return 'STD 4KM';
            }
            if (str_contains($combined, 'PP')) {
                return 'STD PP';
            }
            $cleanFace = trim((string) ($item->face_type_name ?? ''));

            return $cleanFace !== '' ? "STD {$cleanFace}" : 'STD';
        }

        $faceType = trim((string) ($item->face_type_name ?? '')) ?: '4K (~ meka)';
        $notesCombined = trim(($item->notes ?? '').' '.($item->print_note ?? ''));
        if ($notesCombined !== '') {
            $clean = Str::slug($notesCombined, ' ');
            if (preg_match('/\b(?:8k\s*)?(?:untral|ultral|ultra|sieu\s*phang)?\s*bo\s*trang\b/i', $clean)) {
                $faceType = "{$faceType} bo trang";
            } elseif (preg_match('/\b(?:8k\s*)?(?:untral|ultral|ultra|sieu\s*phang)?\s*bo\s*den\b/i', $clean)) {
                $faceType = "{$faceType} bo den";
            }
        }

        return $faceType;
    }

    private function restoreOrderPreviewFromAiServer(
        string $orderCode,
        string $orderDate,
        string $itemCode,
        int $sequence,
        string $filename,
        string $targetRelativePath
    ): bool {
        $baseUrl = rtrim((string) config('services.workshop.url'), '/');
        $url = $baseUrl.'/api/order-preview-webp';

        try {
            $response = Http::timeout(15)->get($url, [
                'order_code' => $orderCode,
                'order_date' => $orderDate,
                'item_code' => $itemCode,
                'sequence' => $sequence,
                'filename' => $filename,
                'quality' => 50,
            ]);

            if ($response->successful() && strlen($response->body()) > 100) {
                return Storage::disk('public')->put($targetRelativePath, $response->body());
            }
        } catch (Throwable $e) {
            Log::warning('[ReprintPhoto] restoreOrderPreviewFromAiServer failed: '.$e->getMessage(), [
                'order_code' => $orderCode,
                'target' => $targetRelativePath,
            ]);
        }

        return false;
    }

    private function ensureOrderPreviewsRestored(Order $order): void
    {
        try {
            if (! $order->created_at || $order->created_at->lt(\Carbon\Carbon::parse('2026-11-01 00:00:00'))) {
                return;
            }
            if ($order->created_at->lt(now()->subDays(63))) {
                return;
            }
            $disk = Storage::disk('public');
            $restoredCount = 0;
            $orderCode = (string) $order->code;
            $orderDate = $order->created_at->format('Y-m-d');
            foreach ($order->items->values() as $itemIndex => $item) {
                $images = is_array($item->images) ? $item->images : [];
                $clientNames = is_array($item->client_filenames) ? $item->client_filenames : [];
                $itemCode = sprintf('%s-%02d', $orderCode, $itemIndex + 1);
                foreach ($images as $idx => $relPath) {
                    if (! is_string($relPath) || trim($relPath) === '') {
                        continue;
                    }
                    $relPath = ltrim(preg_replace('#^/?storage/#', '', trim($relPath)), '/');
                    $previewPath = preg_replace('/\.[^.\/]+$/', '_preview.webp', $relPath) ?: ($relPath.'_preview.webp');
                    if ($disk->exists($previewPath) || $disk->exists($relPath)) {
                        continue;
                    }
                    $clientFilename = isset($clientNames[$idx]) && is_string($clientNames[$idx])
                        ? $clientNames[$idx]
                        : basename($relPath);
                    $this->restoreOrderPreviewFromAiServer(
                        $orderCode,
                        $orderDate,
                        $itemCode,
                        $idx + 1,
                        $clientFilename,
                        $previewPath
                    );
                    $restoredCount++;
                    if ($restoredCount >= 10) {
                        return;
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('[OrderShow] ensureOrderPreviewsRestored skipped: '.$e->getMessage());
        }
    }
}
