<?php

namespace Modules\Admin\Http\Controllers;

use App\Events\Order\OrderSplit;
use App\Http\Controllers\Controller;
use App\Http\Resources\Order\OrderCollection;
use App\Http\Resources\Order\OrderDeliveryProofResource;
use App\Http\Resources\Order\OrderResource;
use App\Http\Resources\User\UserResource;
use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Jobs\Order\GenerateOrderRecognitionArtifactsJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Address;
use App\Models\Order;
use App\Models\OrderDeliveryProof;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\OrderScanItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Services\Accountant\CustomerPushService;
use App\Services\Material\MaterialConsumptionService;
use App\Services\Order\AdminOrderEditService;
use App\Services\Order\ConfirmDeliveryService;
use App\Services\Order\CounterPrintNoteService;
use App\Services\Order\Exceptions\OrderItemImagesMissingException;
use App\Services\Order\OrderConfirmationService;
use App\Services\Order\OrderCreationService;
use App\Services\Order\OrderItemsUpdateService;
use App\Services\Order\OrderPaymentConfirmationService;
use App\Services\Order\ProductionStatusSync;
use App\Services\OrderCodeGenerator;
use App\Services\OrderRecognitionService;
use App\Support\RevenueSecurityGuard;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Admin\Http\Requests\Order\AdminOrderUpdateItemsRequest;
use Modules\Admin\Http\Requests\Order\ConfirmDeliveryRequest;
use Modules\Admin\Http\Requests\Order\ConfirmOrderPaymentRequest;
use Modules\Admin\Http\Requests\Order\OrderPhotoScanRequest;
use Modules\Admin\Http\Requests\Order\OrderSplitRequest;
use Modules\Admin\Http\Requests\Order\OrderStoreRequest;
use Throwable;

class OrderController extends Controller
{
    private const PRODUCED_NOT_READY_MESSAGE = 'Tất cả đơn con phải được xác nhận CNC/Gia công (hoặc đã hoàn thành) trước khi chuyển sang Đã sản xuất.';

    private const NOT_DISPATCHED_MESSAGE = 'Đơn chưa được gửi xử lý ảnh nên chưa chuyển sang Chuẩn bị in được. Hãy xác nhận xử lý đơn trước.';

    public static function isKhungTItem($item): bool
    {
        if ($item instanceof OrderItem) {
            return $item->isKhungTItem();
        }

        $catId = $item->product?->product_category_id;
        $code = strtoupper((string) ($item->product_code ?? ''));
        $name = (string) ($item->product_name ?? '');
        $frame = strtoupper((string) ($item->frame_type_name ?? ''));

        // Category 4: BỘ KHUNG T, Category 8: Bộ khung tự chọn
        if ($catId === 4 || $catId === 8) {
            return true;
        }

        // Mã bắt đầu bằng T hoặc BK (T14KNK1, BK2030..., T2...) hoặc tên có Khung T / Bộ khung
        if (preg_match('/^(T[0-9]|BK)/i', $code) || stripos($name, 'Khung T') !== false || stripos($name, 'bộ khung') !== false) {
            return true;
        }

        // Ảnh bàn mã B (hoặc AB) kèm khung NK hoặc AL
        // Ví dụ: B1521 4k NK1, B2030 SAN AL1V...
        $isCodeB = (bool) preg_match('/^(B|AB)[0-9]/i', $code);
        $hasNkOrAl = str_contains($code, 'NK') || str_contains($code, 'AL') || str_contains($frame, 'NK') || str_contains($frame, 'AL');

        if ($isCodeB && $hasNkOrAl) {
            return true;
        }

        return false;
    }

    public static function isAlbumItem($item): bool
    {
        $catId = $item->product?->product_category_id;
        $code = strtoupper((string) ($item->product_code ?? ''));
        $name = (string) ($item->product_name ?? '');

        // Category 6: ALBUM hoặc Category 20: Sửa tờ album
        if (in_array($catId, [6, 20])) {
            return true;
        }

        // Có loại bìa album
        if (! empty($item->album_cover_type)) {
            return true;
        }

        // Mã hoặc tên chứa Album / AB...-T
        if (stripos($name, 'Album') !== false || str_contains($code, 'ALB') || preg_match('/^AB[0-9]+-[0-9]+T/i', $code)) {
            return true;
        }

        return false;
    }

    public function __construct(
        protected OrderCreationService $orderCreation,
        protected OrderItemsUpdateService $itemsUpdate,
        protected AdminOrderEditService $adminEdit,
    ) {}

    public function stats(Request $request): JsonResponse
    {
        if (! RevenueSecurityGuard::isUnlocked($request)) {
            return response()->json([
                'stats' => [],
                'locked' => true,
                'code' => 'REVENUE_LOCKED',
                'password_set' => RevenueSecurityGuard::isConfigured(),
            ], 403);
        }

        $today = now()->startOfDay();
        $yesterday = now()->subDay()->startOfDay();
        $yesterdayEnd = now()->subDay()->endOfDay();

        // Get 7 days trend data
        $trendData = $this->get7DayTrend();

        // Today counts
        $todayTotal = Order::whereDate('created_at', $today)->count();
        $processing = Order::whereIn('status', [
            Order::STATUS_CREATED,
            Order::STATUS_IN_PRODUCTION,
        ])->count();
        $completed = Order::whereDate('updated_at', $today)
            ->where('status', Order::STATUS_DELIVERED)
            ->count();
        $rushCount = Order::where('rush', true)
            ->whereNotIn('status', [Order::STATUS_DELIVERED, Order::STATUS_CANCELLED])
            ->count();
        $inhouseUserId = User::inhouseUserId() ?? 0;

        $revenue = Order::whereDate('updated_at', $today)
            ->where('status', Order::STATUS_DELIVERED)
            ->where(function ($q) use ($inhouseUserId) {
                $q->where('user_id', '!=', $inhouseUserId)->orWhereNull('user_id');
            })
            ->sum('total_amount');
        $failedCount = Order::where('status', Order::STATUS_CANCELLED)
            ->whereDate('updated_at', $today)
            ->count();

        // Yesterday counts for comparison
        $yesterdayTotal = Order::whereBetween('created_at', [$yesterday, $yesterdayEnd])->count();
        $yesterdayCompleted = Order::whereBetween('updated_at', [$yesterday, $yesterdayEnd])
            ->where('status', Order::STATUS_DELIVERED)
            ->count();
        $yesterdayRevenue = Order::whereBetween('updated_at', [$yesterday, $yesterdayEnd])
            ->where('status', Order::STATUS_DELIVERED)
            ->where(function ($q) use ($inhouseUserId) {
                $q->where('user_id', '!=', $inhouseUserId)->orWhereNull('user_id');
            })
            ->sum('total_amount');
        $yesterdayFailed = Order::whereBetween('updated_at', [$yesterday, $yesterdayEnd])
            ->where('status', Order::STATUS_CANCELLED)
            ->count();

        return response()->json([
            'stats' => [
                [
                    'title' => 'Tổng đơn hôm nay',
                    'value' => $todayTotal,
                    'change' => $this->calcChange($todayTotal, $yesterdayTotal),
                    'changeType' => $this->changeType($todayTotal, $yesterdayTotal),
                    'direction' => $this->direction($todayTotal, $yesterdayTotal),
                    'icon' => 'solar:bag-3-outline',
                    'chartData' => $trendData['orders'],
                ],
                [
                    'title' => 'Đang xử lý',
                    'value' => $processing,
                    'change' => '',
                    'changeType' => 'neutral',
                    'direction' => 'neutral',
                    'icon' => 'solar:clock-circle-outline',
                    'chartData' => [],
                ],
                [
                    'title' => 'Hoàn thành',
                    'value' => $completed,
                    'change' => $this->calcChange($completed, $yesterdayCompleted),
                    'changeType' => $this->changeType($completed, $yesterdayCompleted),
                    'direction' => $this->direction($completed, $yesterdayCompleted),
                    'icon' => 'solar:check-circle-outline',
                    'chartData' => $trendData['completed'],
                ],
                [
                    'title' => 'Đơn gấp',
                    'value' => $rushCount,
                    'change' => '',
                    'changeType' => $rushCount > 0 ? 'negative' : 'neutral',
                    'direction' => 'neutral',
                    'icon' => 'solar:fire-outline',
                    'chartData' => [],
                ],
                [
                    'title' => 'Doanh thu',
                    'value' => $this->formatMoney($revenue),
                    'change' => $this->calcChange($revenue, $yesterdayRevenue),
                    'changeType' => $this->changeType($revenue, $yesterdayRevenue),
                    'direction' => $this->direction($revenue, $yesterdayRevenue),
                    'icon' => 'solar:wallet-money-outline',
                    'chartData' => $trendData['revenue'],
                ],
                [
                    'title' => 'Đơn lỗi',
                    'value' => $failedCount,
                    'change' => $this->calcChange($failedCount, $yesterdayFailed, true),
                    'changeType' => $this->changeType($failedCount, $yesterdayFailed, true),
                    'direction' => $this->direction($failedCount, $yesterdayFailed),
                    'icon' => 'solar:danger-triangle-outline',
                    'chartData' => $trendData['failed'],
                ],
            ],
        ]);
    }

    private function direction(int|float $current, int|float $previous): string
    {
        if ($current > $previous) {
            return 'up';
        }
        if ($current < $previous) {
            return 'down';
        }

        return 'neutral';
    }

    private function get7DayTrend(): array
    {
        $inhouseUserId = User::inhouseUserId() ?? 0;
        $days = [];
        for ($i = 6; $i >= 0; $i--) {
            $days[] = now()->subDays($i)->format('Y-m-d');
        }

        $orders = [];
        $completed = [];
        $revenue = [];
        $failed = [];

        foreach ($days as $day) {
            $dayLabel = now()->parse($day)->format('D');

            $orders[] = [
                'day' => $dayLabel,
                'value' => Order::whereDate('created_at', $day)->count(),
            ];

            $completed[] = [
                'day' => $dayLabel,
                'value' => Order::whereDate('updated_at', $day)
                    ->where('status', Order::STATUS_DELIVERED)
                    ->count(),
            ];

            $revenue[] = [
                'day' => $dayLabel,
                'value' => (int) Order::whereDate('updated_at', $day)
                    ->where('status', Order::STATUS_DELIVERED)
                    ->where(function ($q) use ($inhouseUserId) {
                        $q->where('user_id', '!=', $inhouseUserId)->orWhereNull('user_id');
                    })
                    ->sum('total_amount'),
            ];

            $failed[] = [
                'day' => $dayLabel,
                'value' => Order::whereDate('updated_at', $day)
                    ->where('status', Order::STATUS_CANCELLED)
                    ->count(),
            ];
        }

        return [
            'orders' => $orders,
            'completed' => $completed,
            'revenue' => $revenue,
            'failed' => $failed,
        ];
    }

    private function calcChange(int|float $current, int|float $previous, bool $inverse = false): string
    {
        if ($previous == 0) {
            return $current > 0 ? '+100%' : '0%';
        }
        $change = (($current - $previous) / $previous) * 100;
        $sign = $change >= 0 ? '+' : '';

        return $sign.round($change).'%';
    }

    private function changeType(int|float $current, int|float $previous, bool $inverse = false): string
    {
        if ($current === $previous) {
            return 'neutral';
        }
        $isPositive = $current > $previous;
        if ($inverse) {
            $isPositive = ! $isPositive;
        }

        return $isPositive ? 'positive' : 'negative';
    }

    private function formatMoney(int|float $amount): string
    {
        if ($amount >= 1000000000) {
            return round($amount / 1000000000, 1).'B';
        }
        if ($amount >= 1000000) {
            return round($amount / 1000000, 1).'M';
        }
        if ($amount >= 1000) {
            return round($amount / 1000, 1).'K';
        }

        return (string) $amount;
    }

    /**
     * Danh sách đơn cho admin — `GET /v1/admin/orders`.
     *
     * Trần `per_page` là 5000 để khớp lựa chọn "Tất cả" trên giao diện: màn kanban
     * KHÔNG có phân trang nên số đơn xem được đúng bằng `per_page`. Trần cũ 100 cắt
     * mọi lựa chọn 200/500/1000/5000, khoảng 12/07–18/08/2026 có 567 đơn thật mà chỉ
     * hiện 100 — đơn biến mất khỏi bảng kanban chứ không báo lỗi gì.
     *
     * Chỉ eager-load `user` (3 cột) + `parentOrder`, CỐ TÌNH bỏ `items.product` và
     * `user.addresses`: danh sách không đọc tới chúng. Thẻ đơn kanban chỉ hiện mã /
     * ngày / cờ gấp / tên / SĐT / địa chỉ / tiền, còn chi tiết dòng hàng do
     * `OrderDetailModal` (và `SplitOrderModal` nhận `detail` từ nó) fetch riêng qua
     * `GET /v1/admin/orders/{id}`. `OrderCollection` bọc `items` trong
     * `whenLoaded('items')` nên bỏ eager-load là khoá đó tự biến mất, không vỡ payload.
     * Đo thật với 568 đơn: 4.518 KB / 2.874 ms → 500 KB / 289 ms.
     *
     * `withCount('items')` PHẢI giữ — `OrderCollection` trả `items_count` cho thẻ đơn.
     */
    public function index(Request $request)
    {
        $per_page = min((int) ($request->per_page ?? 20), 5000);
        $page = $request->page ?? 1;
        $currentUser = $request->user();
        $isShipper = $currentUser && $currentUser->isShipper();
        $isKhungT = $currentUser && $currentUser->isKhungT();
        $isAlbum = $currentUser && $currentUser->isAlbum();
        $isProduction = $currentUser && $currentUser->isProduction();

        // `creationLog.user` = TAI KHOAN DA GUI DON (nguoi bam nut), khac `user` =
        // tai khoan dung ten don. Eager-load chu KHONG lazy: trang danh sach lay toi
        // 5000 dong/trang, doc kieu lazy la 5000 query.
        $query = Order::with([
            'user:id,name,phone,parent_user_id',
            'user.addresses',
            'user.parentAccount.addresses',
            'parentOrder:id,code',
            'creationLog:id,order_id,status,user_id',
            'creationLog.user:id,name,username,is_staff',
            'deliveryUser:id,name,phone',
        ])
            ->withCount('items')
            // `OrderCollection.can_cancel` reads this instead of one items query per row.
            ->withExists(['items as has_item_in_ghep_khung' => fn ($q) => $q->where(fn ($w) => Order::whereItemInGhepKhung($w))])
            ->keywords(urldecode($request->keywords))
            ->status(($request->status !== 'all' && ! $isShipper) ? $request->status : null)
            ->date($request->start_date, $request->end_date);

        // Yêu cầu:
        // - Đơn đang tạm dừng sửa đơn (PAUSED_EDIT_MARKER) hoặc đơn Đã hủy mới trong 2 ngày gần nhất đưa lên trên cùng (0);
        // - Đơn đang xử lý (created, printing, in_production, produced, delivering...) giữ ở nhóm chính (1);
        // - Đơn Đã giao (delivered) và đơn Đã hủy cũ quá 2 ngày chuyển xuống cuối danh sách (2).
        // - Không orderBy('sort_order') toàn bảng khi lấy chung nhiều trạng thái để tránh đơn kéo thả (sort_order > 1)
        //   ở một cột bị các cột khác (sort_order = 1) đẩy rớt khỏi trang 1 (KanbanBoard đã tự sort sort_order trong từng cột).
        $recentCancelCutoff = now()->subDays(2)->startOfDay()->toDateTimeString();
        $hasSingleActiveStatusFilter = $request->filled('status')
            && ! is_array($request->status)
            && ! in_array($request->status, ['all', 'cancelled', 'delivered'], true)
            && ! $isShipper
            && ! str_contains((string) $request->status, ',');

        $query->orderByRaw(
            "CASE
                WHEN cancel_reason LIKE '%[TẠM DỪNG SỬA ĐƠN%' THEN 0
                WHEN status = 'cancelled' AND updated_at >= ? THEN 0
                WHEN status IN ('delivered', 'cancelled') THEN 2
                ELSE 1
            END ASC",
            [$recentCancelCutoff]
        );

        if ($hasSingleActiveStatusFilter) {
            $query->orderBy('sort_order');
        }

        $query->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->boolean('shipping') || $isShipper) {
            $query->with('deliveryProofs');
        }

        // Eager load items nhẹ cho Dropdown chi tiết sản phẩm (không load ảnh, siêu nhanh ~56ms)
        // Eager load items cho cả Dropdown chi tiết, Bảng danh sách và Kanban
        $query->with([
            'items:id,order_id,product_id,product_code,product_name,width_cm,height_cm,face_type_name,frame_type_name,frame_group_name,album_cover_type,quantity,uploaded_quantity,extra_quantity,status,print_confirmed_by,print_confirmed_at,cnc_confirmed_by,cnc_confirmed_at',
            'items.product:id,product_category_id',
            'items.product.category:id,code,name',
            // Their keys are not selected above, so these resolve to null without a query; listing them
            // keeps `ProductResource` from lazy loading (guarded outside production).
            'items.product.faceType',
            'items.product.frameGroup',
            'items.product.frameType',
            'items.printConfirmedByUser:id,name',
            'items.cncConfirmedByUser:id,name',
        ]);

        // Lọc theo phòng ban Khung T
        if ($isKhungT) {
            $query->whereHas('items', function ($iq) {
                $iq->where(function ($q) {
                    $q->whereHas('product', fn ($pq) => $pq->whereIn('product_category_id', [4, 8]))
                        ->whereRegexpCi('product_code', '^(T[0-9]|BK)', false, 'or')
                        ->orWhere('product_name', 'LIKE', '%Khung T%')
                        ->orWhere('product_name', 'LIKE', '%khung T%')
                        ->orWhere(function ($bq) {
                            $bq->where(function ($cQ) {
                                $cQ->whereRegexpCi('product_code', '^(B|AB)[0-9]');
                            })->where(function ($fQ) {
                                $fQ->where('product_code', 'LIKE', '%NK%')
                                    ->orWhere('product_code', 'LIKE', '%AL%')
                                    ->orWhere('frame_type_name', 'LIKE', '%NK%')
                                    ->orWhere('frame_type_name', 'LIKE', '%AL%');
                            });
                        });
                });
            });
        }

        // Lọc theo phòng ban Album
        if ($isAlbum) {
            $query->whereHas('items', function ($iq) {
                $iq->where(function ($q) {
                    $q->whereHas('product', fn ($pq) => $pq->whereIn('product_category_id', [6, 20]))
                        ->orWhereNotNull('album_cover_type')
                        ->orWhere('product_name', 'LIKE', '%Album%')
                        ->orWhere('product_name', 'LIKE', '%album%')
                        ->orWhere('product_code', 'LIKE', '%ALB%')
                        ->whereRegexpCi('product_code', '^AB[0-9]+-[0-9]+T', false, 'or');
                });
            });
        }

        // Lọc theo phòng ban Gỗ / 4K to & nhỏ
        if ($isProduction) {
            $query->whereHas('items', function ($iq) {
                $iq->whereDoesntHave('product', fn ($pq) => $pq->whereIn('product_category_id', [4, 6, 20]))
                    ->whereRegexpCi('product_code', '^(T[0-9]|BK)', true)
                    ->where('product_name', 'NOT LIKE', '%Khung T%')
                    ->where('product_name', 'NOT LIKE', '%khung T%')
                    ->where('product_name', 'NOT LIKE', '%Album%')
                    ->where('product_name', 'NOT LIKE', '%album%')
                    ->whereNull('album_cover_type');
            });
        }

        // Yêu cầu 10: Tài khoản Shipper - chỉ thấy đơn gán cho chính mình & trạng thái produced/delivering
        if ($isShipper) {
            $query->where('delivery_user_id', $currentUser->id);
            if ($request->filled('status') && $request->status !== 'all') {
                $query->whereIn('status', array_values(array_intersect(Order::shipperVisibleStatusList(), (array) $request->status)));
            } else {
                // Mặc định hoặc 'all': hiện mọi đơn được gán cho shipper (trừ đơn huỷ)
                $query->whereNotIn('status', [Order::STATUS_CANCELLED]);
            }
        } else {
            // Yêu cầu 2: Lọc đơn ưu tiên: rush = 1 và LOẠI TRỪ Đang giao, Đã giao, Huỷ
            if ($request->has('rush')) {
                $isRush = filter_var($request->rush, FILTER_VALIDATE_BOOLEAN);
                if ($isRush) {
                    $query->where('rush', true)
                        ->whereNotIn('status', [
                            Order::STATUS_DELIVERING,
                            Order::STATUS_DELIVERED,
                            Order::STATUS_CANCELLED,
                        ]);
                } else {
                    $query->where('rush', false);
                }
            }

            if ($request->boolean('shipping')) {
                $query->where(function ($q) {
                    $q->whereIn('status', [
                        Order::STATUS_PRODUCED,
                        Order::STATUS_DELIVERING,
                        Order::STATUS_DELIVERED,
                    ])->orWhereNotNull('delivery_user_id');
                });
            }

            if ($request->filled('delivery_user_id')) {
                $query->where('delivery_user_id', (int) $request->delivery_user_id);
            }
        }

        if ($request->user_id) {
            $query->where('user_id', (int) $request->user_id);
        }

        $data = $query->paginate(
            $per_page,
            ['*'],
            'page',
            $page
        );

        // Lọc sản phẩm hiển thị ở cấp mặt hàng (Item level) cho 3 khâu sản xuất
        if ($isKhungT) {
            $data->getCollection()->transform(function ($order) {
                if ($order->relationLoaded('items')) {
                    $filtered = $order->items->filter(fn ($it) => $it->getDepartment() === 'khung_t')->values();
                    $order->setRelation('items', $filtered);
                    $order->items_count = $filtered->count();
                }

                return $order;
            });
        } elseif ($isAlbum) {
            $data->getCollection()->transform(function ($order) {
                if ($order->relationLoaded('items')) {
                    $filtered = $order->items->filter(fn ($it) => $it->getDepartment() === 'album')->values();
                    $order->setRelation('items', $filtered);
                    $order->items_count = $filtered->count();
                }

                return $order;
            });
        } elseif ($isProduction) {
            $data->getCollection()->transform(function ($order) {
                if ($order->relationLoaded('items')) {
                    $filtered = $order->items->filter(fn ($it) => $it->getDepartment() === 'go')->values();
                    $order->setRelation('items', $filtered);
                    $order->items_count = $filtered->count();
                }

                return $order;
            });
        }

        return OrderCollection::collection($data);
    }

    /**
     * Admin tạo đơn hộ khách — `POST /v1/admin/orders`.
     *
     * Đi CHUNG `OrderCreationService` với form khách tự đặt: tiền của đơn (giá bộ
     * + phụ kiện + chiết khấu khách + phụ thu ảnh vượt cỡ + phụ phí đơn gấp) chỉ
     * được tính ở một nơi duy nhất. Hai bản logic = sớm muộn cũng lệch tiền, mà
     * lệch tiền thì không ai báo lỗi — chỉ có sổ kế toán sai.
     *
     * Ba điểm khác đường khách tự đặt:
     * - đơn đứng tên `target_user_id` (khách được chọn trên form), không phải admin
     *   đang đăng nhập; người bấm nút chỉ được ghi vào `order_status_logs`;
     * - `silent: true` → khách KHÔNG nhận thông báo trong app / push FCM
     *   cho đơn mà chính họ không bấm tạo. Các side-effect khác (event chạy AI,
     *   cache thống kê, đồng bộ kế toán) VẪN chạy như thường;
     * - quyền vào endpoint do middleware `admin.permission:create-order` gác ở tầng
     *   route, controller không tự kiểm quyền.
     */
    public function store(OrderStoreRequest $request): JsonResponse
    {
        // Lọc is_staff = IS_USER để admin không tạo đơn đứng tên một admin khác.
        // Nhân viên (sub-account) của cửa hàng VẪN hợp lệ — họ cũng là IS_USER, và
        // service tự resolve tên/SĐT/shop/địa chỉ về tài khoản chủ (parentAccount).
        $owner = User::where('is_staff', User::IS_USER)
            ->find((int) $request->validated('target_user_id'));

        if (! $owner) {
            return $this->rejectCustomer('Khách hàng không hợp lệ.');
        }

        // Cùng một luật với endpoint khách tự đặt: tài khoản chưa kích hoạt thì
        // không có đơn nào được tạo. KHÔNG mở cờ bypass cho admin.
        if ($owner->status !== User::ACTIVE) {
            return $this->rejectCustomer('Tài khoản khách hàng này chưa được kích hoạt nên chưa tạo được đơn. Vui lòng kích hoạt tài khoản trước.');
        }

        /** @var User $actor */
        $actor = $request->user();

        try {
            $order = $this->orderCreation->create($request->validated(), $owner, $actor, silent: true);

            return $this->apiResponse(true, 'Tạo thành công', new OrderResource($order));
        } catch (OrderItemImagesMissingException $exception) {
            // Giữ NGUYÊN shape của endpoint khách, từng khoá một: form tạo đơn parse
            // `errors.items[]` để tô đỏ đúng ô sản phẩm còn thiếu ảnh.
            return response()->json([
                'status' => false,
                'message' => $exception->getMessage(),
                'errors' => [
                    'items' => $exception->itemErrors(),
                ],
                'result' => [],
            ], 422);
        } catch (Throwable $exception) {
            Log::error('[AdminOrderStore] Resource creation failed', [
                'admin_id' => $actor->id,
                'target_user_id' => $owner->id,
                'exception' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            return $this->apiResponse(false, 'Tạo thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Từ chối tạo đơn vì khách được chọn không dùng được: không tồn tại, là tài
     * khoản admin, hoặc chưa được kích hoạt.
     *
     * Trả 422 kèm `errors.target_user_id` để form tạo đơn tô đỏ đúng ô chọn khách,
     * giống hệt cách Laravel trả lỗi validate của chính request này.
     */
    private function rejectCustomer(string $message): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => $message,
            'errors' => [
                'target_user_id' => [$message],
            ],
            'result' => [],
        ], 422);
    }

    public function moveUp(int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);
            $currentSort = (int) $order->sort_order;
            $nextSort = max(1, $currentSort - 1);

            if ($nextSort === $currentSort) {
                return $this->apiResponse(true, 'Đơn hàng đã ở vị trí cao nhất.');
            }

            $order->sort_order = $nextSort;
            $order->save();

            return $this->apiResponse(true, 'Đã đẩy lên một bậc.');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function moveTop(int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);
            if ((int) $order->sort_order === 1) {
                return $this->apiResponse(true, 'Đơn hàng đã ở vị trí cao nhất.');
            }

            $order->sort_order = 1;
            $order->save();

            return $this->apiResponse(true, 'Đã đẩy lên top.');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function show($id): JsonResponse
    {
        try {
            $order = Order::with([
                'items.product',
                'items.photos',
                'items.printConfirmedByUser',
                'items.cncConfirmedByUser',
                'user.addresses',
                'assignedUser',
                'deliveryUser',
                'deliveryProofs.user',
                'parentOrder:id,code,status',
                'childOrders:id,code,status,total_amount,parent_order_id',
                'paymentConfirmedByUser:id,name',
                'statusLogs' => function ($query) {
                    $query->with('user:id,name')->orderBy('created_at');
                },
            ])
                ->findOrFail($id);

            if ($this->shipperCannotSee($order)) {
                return $this->apiResponse(false, 'Bạn không có quyền xem đơn này.', null, 403);
            }

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', [
                'order' => new OrderResource($order),
                'user' => new UserResource($order->user),
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    public function markRush(Request $request, int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);
            $nextRush = ! $order->rush;

            // Yêu cầu 2: Chỉ Quản trị viên / Quản trị hệ thống mới được phép TẮT ưu tiên
            if ($order->rush && ! $nextRush) {
                $user = $request->user() ?? auth()->user() ?? auth('admin')->user();
                if (! $user || ! $user->isAdminOrSuperAdmin()) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Bạn không có quyền tắt ưu tiên đơn hàng. Thao tác này chỉ dành cho Quản trị viên.',
                        'result' => null,
                    ], 403);
                }
            }

            $order->rush = $nextRush;
            $order->is_staff_rush = $nextRush;
            $order->save();

            return $this->apiResponse(true, $order->rush ? 'Đã ưu tiên gấp.' : 'Đã bỏ ưu tiên gấp.', [
                'id' => $order->id,
                'rush' => $order->rush,
                'is_staff_rush' => (bool) $order->is_staff_rush,
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function hubStats(Request $request): JsonResponse
    {
        $user = $request->user();
        $isShipper = $user && $user->isShipper();
        $isKhungT = $user && $user->isKhungT();
        $isAlbum = $user && $user->isAlbum();

        // Yêu cầu 2: Đơn ưu tiên loại trừ Đang giao, Đã giao, Huỷ
        $rushQuery = Order::where('rush', true)
            ->whereNotIn('status', [
                Order::STATUS_DELIVERING,
                Order::STATUS_DELIVERED,
                Order::STATUS_CANCELLED,
            ]);

        $allQuery = Order::where('status', '!=', Order::STATUS_CANCELLED);

        // Thống kê đơn ưu tiên theo phòng ban Khung T
        if ($isKhungT) {
            $khungFilter = function ($iq) {
                $iq->where(function ($q) {
                    $q->whereHas('product', fn ($pq) => $pq->whereIn('product_category_id', [4, 8]))
                        ->whereRegexpCi('product_code', '^(T[0-9]|BK)', false, 'or')
                        ->orWhere('product_name', 'LIKE', '%Khung T%')
                        ->orWhere('product_name', 'LIKE', '%khung T%')
                        ->orWhere(function ($bq) {
                            $bq->where(function ($cQ) {
                                $cQ->whereRegexpCi('product_code', '^(B|AB)[0-9]');
                            })->where(function ($fQ) {
                                $fQ->where('product_code', 'LIKE', '%NK%')
                                    ->orWhere('product_code', 'LIKE', '%AL%')
                                    ->orWhere('frame_type_name', 'LIKE', '%NK%')
                                    ->orWhere('frame_type_name', 'LIKE', '%AL%');
                            });
                        });
                });
            };
            $rushQuery->whereHas('items', $khungFilter);
        } elseif ($isAlbum) {
            $albumFilter = function ($iq) {
                $iq->where(function ($q) {
                    $q->whereHas('product', fn ($pq) => $pq->whereIn('product_category_id', [6, 20]))
                        ->orWhereNotNull('album_cover_type')
                        ->orWhere('product_name', 'LIKE', '%Album%')
                        ->orWhere('product_name', 'LIKE', '%album%')
                        ->orWhere('product_code', 'LIKE', '%ALB%')
                        ->whereRegexpCi('product_code', '^AB[0-9]+-[0-9]+T', false, 'or');
                });
            };
            $rushQuery->whereHas('items', $albumFilter);
        }

        $rushCount = $rushQuery->count();
        $allCount = $allQuery->count();

        // Đơn ship: Nếu là Shipper thì chỉ đếm đơn gán cho chính shipper đó (đang cần giao)
        $shippingQuery = Order::query();
        if ($isShipper) {
            $shippingQuery->where('delivery_user_id', $user->id)
                ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_DELIVERED]);
        } else {
            $shippingQuery->where(function ($q) {
                $q->whereIn('status', [
                    Order::STATUS_PRODUCED,
                    Order::STATUS_DELIVERING,
                ])->orWhereNotNull('delivery_user_id');
            })->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_DELIVERED]);
        }
        $shippingCount = $shippingQuery->count();

        return response()->json([
            'status' => true,
            'result' => [
                'rush_count' => $rushCount,
                'all_count' => $allCount,
                'shipping_count' => $shippingCount,
            ],
        ]);
    }

    public function shippers(): JsonResponse
    {
        // Chỉ lấy đúng tài khoản có vai trò shipper, không lấy nhân viên khác
        $shippers = User::whereHas('roles', function ($q) {
            $q->where('name', User::ROLE_SHIPPER);
        })
            ->where('status', User::ACTIVE)
            ->select(['id', 'name', 'phone', 'username'])
            ->get();

        return response()->json([
            'status' => true,
            'result' => $shippers,
        ]);
    }

    public function addDeliveryProof(ConfirmDeliveryRequest $request, ConfirmDeliveryService $deliveries, int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);
            $user = $request->user() ?? auth()->user() ?? auth('admin')->user();

            if (! $user) {
                return response()->json(['status' => false, 'message' => 'Chưa đăng nhập'], 401);
            }

            // Shipper chỉ được cập nhật cho đơn của chính mình; admin/superadmin/mod có quyền trên mọi đơn
            if ($user->isShipper() && (int) $order->delivery_user_id !== (int) $user->id) {
                return response()->json([
                    'status' => false,
                    'message' => 'Bạn không có quyền cập nhật ảnh giao hàng cho đơn hàng của người khác.',
                ], 403);
            }

            $url = $request->input('url');
            if (empty($url) && ! $request->hasFile('image')) {
                return response()->json([
                    'status' => false,
                    'message' => 'Vui lòng chọn hoặc tải lên hình ảnh giao hàng.',
                ], 422);
            }

            // Mark delivered only from a status the "Xác nhận giao" button accepts, through the same
            // service (payment hold, item auto-confirm, delivered_at). Otherwise just keep the photo.
            $wantsDelivered = $request->boolean('mark_delivered') || $order->status === Order::STATUS_DELIVERING;
            if ($wantsDelivered && in_array($order->status, ConfirmDeliveryService::CONFIRMABLE_STATUSES, true)) {
                $result = $deliveries->confirm($order, $user, $request->file('image'), $url, $request->input('note'));
                if (! $result['ok']) {
                    return response()->json(['status' => false, 'message' => $result['message']], $result['code']);
                }

                $order = $result['order'];
                $proof = OrderDeliveryProof::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
            } else {
                if ($request->hasFile('image')) {
                    $url = '/storage/'.$request->file('image')->store('delivery_proofs', 'public');
                }

                $proof = OrderDeliveryProof::create([
                    'order_id' => $order->id,
                    'user_id' => $user->id,
                    'url' => $url,
                    'media_type' => 'image',
                    'note' => $request->input('note'),
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Đã lưu hình ảnh giao hàng thành công.',
                'result' => [
                    'proof' => new OrderDeliveryProofResource($proof),
                    'status' => $order->status,
                ],
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => false, 'message' => 'Không tìm thấy đơn hàng.'], 404);
        } catch (Throwable $e) {
            return response()->json(['status' => false, 'message' => 'Lỗi lưu ảnh giao hàng: '.$e->getMessage()], 500);
        }
    }

    /**
     * Nút đỏ "Xác nhận giao" của shipper: ảnh tuỳ chọn, chốt `delivered`.
     */
    public function confirmDelivery(ConfirmDeliveryRequest $request, ConfirmDeliveryService $deliveries, int $id): JsonResponse
    {
        $order = Order::find($id);
        if (! $order) {
            return response()->json(['status' => false, 'message' => 'Không tìm thấy đơn hàng.'], 404);
        }

        $result = $deliveries->confirm(
            $order,
            $request->user(),
            $request->file('image'),
            $request->validated('url'),
            $request->validated('note'),
        );

        return response()->json([
            'status' => $result['ok'],
            'message' => $result['message'],
            'result' => [
                'id' => $result['order']->id,
                'status' => $result['order']->status,
                'delivery_carrier' => $result['order']->delivery_carrier,
                'delivered_at' => $result['order']->delivered_at,
            ],
        ], $result['code']);
    }

    public function updatePackageCount(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['status' => false, 'message' => self::UNAUTHENTICATED_MESSAGE], 401);
        }

        $order = Order::findOrFail($id);

        // Shipper chỉ được sửa đơn gán cho mình; Admin/Moderator được sửa bất kỳ đơn nào
        if ($user->isShipper() && (int) $order->delivery_user_id !== (int) $user->id) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền cập nhật số kiện cho đơn hàng này.',
            ], 403);
        }

        if (! $user->isShipper() && ! $user->canEditDeliveryInfo() && ! $user->isAdminOrSuperAdmin()) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền cập nhật số kiện.',
            ], 403);
        }

        $request->validate([
            'package_count' => 'required|integer|min:1|max:99',
        ]);

        $order->package_count = (int) $request->input('package_count');
        $order->save();

        return response()->json([
            'status' => true,
            'message' => 'Cập nhật số kiện thành công.',
            'result' => [
                'id' => $order->id,
                'package_count' => $order->package_count,
            ],
        ]);
    }

    public function assignShipper(Request $request, int $id): JsonResponse
    {
        $request->validate(
            ['delivery_user_id' => 'nullable|integer|exists:users,id'],
            ['delivery_user_id.integer' => 'Người giao hàng không hợp lệ.', 'delivery_user_id.exists' => 'Không tìm thấy người giao hàng.'],
        );

        try {
            $order = Order::findOrFail($id);
            $deliveryUserId = $request->input('delivery_user_id');
            $order->delivery_user_id = $deliveryUserId ? (int) $deliveryUserId : null;
            $order->save();

            return $this->apiResponse(true, 'Cập nhật người giao hàng thành công.', [
                'id' => $order->id,
                'delivery_user_id' => $order->delivery_user_id,
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy đơn hàng.');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function batchAssignShipper(Request $request): JsonResponse
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'delivery_user_id' => 'nullable|integer',
        ]);

        $ids = $request->input('ids', []);
        $deliveryUserId = $request->input('delivery_user_id');
        $targetUserId = $deliveryUserId ? (int) $deliveryUserId : null;

        Order::whereIn('id', $ids)->update([
            'delivery_user_id' => $targetUserId,
        ]);

        return $this->apiResponse(true, 'Đã cập nhật người giao hàng cho các đơn được chọn.');
    }

    public function batchRush(Request $request): JsonResponse
    {
        $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'integer',
            'rush' => 'required|boolean',
        ]);

        $ids = $request->input('ids', []);
        $rush = $request->boolean('rush');

        // Yêu cầu 2: Chỉ Quản trị viên / Quản trị hệ thống mới được phép TẮT ưu tiên
        if (! $rush) {
            $user = $request->user() ?? auth()->user() ?? auth('admin')->user();
            if (! $user || ! $user->isAdminOrSuperAdmin()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Bạn không có quyền tắt ưu tiên đơn hàng. Thao tác này chỉ dành cho Quản trị viên.',
                    'result' => null,
                ], 403);
            }
        }

        $updateData = ['rush' => $rush];
        if ($rush) {
            $updateData['is_staff_rush'] = true;
        } else {
            $updateData['is_staff_rush'] = false;
        }

        Order::whereIn('id', $ids)->update($updateData);

        return $this->apiResponse(true, $rush ? 'Đã đánh dấu ưu tiên các đơn được chọn.' : 'Đã bỏ ưu tiên các đơn được chọn.');
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);

            // Delete cascades the logs and orphans the SO/HD in the accountant: only orders that
            // never went into production (or were cancelled) and never reached the accountant.
            if (! in_array($order->status, [Order::STATUS_CREATED, Order::STATUS_CANCELLED], true)
                || $order->accountant_synced_at !== null) {
                return $this->apiResponse(false, 'Chỉ xoá được đơn ở "Nhận và xử lý ảnh" hoặc đã huỷ, chưa đồng bộ sang kế toán. Hãy huỷ đơn thay vì xoá.', null, 422);
            }

            $order->delete();

            return $this->apiResponse(true, 'Đã xóa đơn hàng thành công.');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xóa đơn hàng thất bại: '.$exception->getMessage());
        }
    }

    public function advanceStatus(ConfirmDeliveryService $deliveries, int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);

            // Đơn chờ thanh toán trước khi sản xuất: nút "chuyển bước" không được đẩy nó sang
            // "Đang in" — chỉ "[ĐÃ NHẬN TIỀN]" mở khoá (quy tắc 2 + 3, 13/09/2026).
            if ($order->requiresPaymentConfirmation()) {
                return $this->apiResponse(false, Order::PAYMENT_HOLD_MESSAGE);
            }

            // Thứ tự tiến trình lấy từ nguồn chuẩn Order::statusSequence().
            $sequence = Order::statusSequence();

            $current = $order->status ?? Order::STATUS_CREATED;
            $index = array_search($current, $sequence, true);
            if ($index === false || $index >= count($sequence) - 1) {
                return $this->apiResponse(true, 'Đơn hàng đã ở trạng thái cuối cùng.', [
                    'status' => $order->status,
                ]);
            }

            $next = $sequence[$index + 1];

            if ($next === Order::STATUS_PRODUCED && ! $order->hasCompletedAllProductionItems()) {
                return $this->apiResponse(false, self::PRODUCED_NOT_READY_MESSAGE);
            }

            if ($current === Order::STATUS_CREATED && $order->ai_dispatched_at === null) {
                return $this->apiResponse(false, self::NOT_DISPATCHED_MESSAGE);
            }

            // Same path as the "Xác nhận giao" button: delivered_at, carrier, item auto-confirm.
            if ($next === Order::STATUS_DELIVERED) {
                $result = $deliveries->confirm($order, Auth::user(), null, null, null);

                return $this->apiResponse($result['ok'], $result['ok'] ? 'Đã chuyển trạng thái.' : $result['message'], [
                    'status' => $result['order']->status,
                ]);
            }

            (new ProductionStatusSync)->walkTo($order, $next);

            return $this->apiResponse(true, 'Đã chuyển trạng thái.', [
                'status' => $order->status,
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Mở khóa đơn sửa (Tạm dừng) hoặc khôi phục đơn hủy để chuyển sang Chuẩn bị in.
     * Áp dụng cho: Quầy, Admin, Super-Admin.
     */
    public function resumeToPrinting(Request $request, int $id): JsonResponse
    {
        try {
            $user = $request->user() ?? Auth::user();
            if (! $user instanceof User || $user->is_staff !== User::IS_STAFF) {
                return $this->apiResponse(false, 'Bạn không có quyền thực hiện thao tác này.', null);
            }

            if (! $user->isAdminOrSuperAdmin() && ! $user->hasPermission(User::PERMISSION_RESUME_ORDER)) {
                return $this->apiResponse(false, 'Chỉ tài khoản Quầy, Admin hoặc Super-Admin mới có quyền mở khóa hoặc khôi phục đơn sang Chuẩn bị in.', null, 403);
            }

            $order = Order::with(['items.photos', 'user'])->findOrFail($id);

            $reason = (string) ($order->cancel_reason ?? '');
            $isPaused = $order->isPausedOrder()
                || str_contains($reason, Order::PAUSED_EDIT_MARKER)
                || str_contains($reason, '[TẠM DỪNG');
            $isCancelled = $order->status === Order::STATUS_CANCELLED;

            if (! $isPaused && ! $isCancelled) {
                return $this->apiResponse(false, 'Đơn hàng không ở trạng thái Sửa đơn (Tạm dừng) hoặc Đã hủy.');
            }

            $wasCancelled = $isCancelled;
            $oldCancelReason = $order->cancel_reason;

            // Kiểm tra bảo mật doanh thu: Đơn thuộc diện thanh toán trước mà chưa thanh toán
            $requiresHold = $order->requiresPaymentConfirmation();
            $nextStatus = $requiresHold ? Order::STATUS_CREATED : Order::STATUS_PRINTING;

            $order->cancel_reason = null;
            $order->fail_reason = null;
            $order->status = $nextStatus;
            if (! $requiresHold && $order->ai_dispatched_at === null) {
                $order->ai_dispatched_at = now();
            }
            $order->save();

            // Xóa file snapshot tạm dừng sửa đơn nếu có
            $snapshotPath = storage_path("app/order_pause_snapshots/{$order->code}.json");
            if (file_exists($snapshotPath)) {
                @unlink($snapshotPath);
            }

            // Ghi nhật ký trạng thái kiểm toán
            $actorName = trim((string) ($user->full_name ?: ($user->name ?: $user->username)));
            $actorRole = $user->isAdminOrSuperAdmin() ? 'Admin' : ($user->isDeliveryStaff() ? 'Quầy' : 'Nhân sự');
            $actionDesc = $wasCancelled ? 'Khôi phục đơn hủy' : 'Mở khóa đơn sửa (Tạm dừng)';
            $targetDesc = $requiresHold ? 'Nhận in (Chờ thanh toán)' : 'Chuẩn bị in';
            $logNote = "[{$actorRole}: {$actorName}] {$actionDesc} -> Chuyển sang {$targetDesc}".($oldCancelReason ? " (Ghi chú cũ: {$oldCancelReason})" : '');

            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => $nextStatus,
                'user_id' => $user->id,
                'note' => $logNote,
            ]);

            Log::info("{$actorRole} {$actorName} đã {$actionDesc} cho đơn {$order->code}", [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'new_status' => $nextStatus,
                'requires_hold' => $requiresHold,
                'actor_id' => $user->id,
            ]);

            // Nếu không bị hold thanh toán: dispatch compose ảnh xuống xưởng
            if (! $requiresHold) {
                ComposeOrderImagesJob::dispatch($order);
            }

            $order->refresh()->load(['items.photos', 'user']);

            $msg = $requiresHold
                ? 'Đã khôi phục đơn hàng. Do khách thuộc diện thanh toán trước, đơn được đưa về trạng thái "Nhận in (Chờ thanh toán)". Vui lòng bấm [ĐÃ NHẬN TIỀN] để cho vào in.'
                : ($wasCancelled
                    ? 'Đã khôi phục đơn hủy thành công và chuyển sang Chuẩn bị in.'
                    : 'Đã mở khóa đơn sửa thành công và chuyển sang Chuẩn bị in.');

            return $this->apiResponse(true, $msg, [
                'order' => new OrderResource($order),
                'status' => $order->status,
                'is_paused' => false,
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy đơn hàng.', null);
        } catch (Throwable $exception) {
            Log::error('resumeToPrinting failed: '.$exception->getMessage(), [
                'id' => $id,
                'trace' => $exception->getTraceAsString(),
            ]);

            return $this->apiResponse(false, 'Lỗi khi chuyển trạng thái đơn: '.$exception->getMessage(), null);
        }
    }

    /**
     * Set order status to a specific value (used for drag-and-drop).
     */
    public function setStatus(Request $request, ConfirmDeliveryService $deliveries, int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);

            // 7 bước của luồng chạy + `cancelled`.
            $validStatuses = [...Order::statusSequence(), Order::STATUS_CANCELLED];

            $newStatus = $request->input('status');
            if (! in_array($newStatus, $validStatuses, true)) {
                return $this->apiResponse(false, 'Trạng thái không hợp lệ.');
            }

            // Đơn chờ thanh toán chỉ được HUỶ (hoặc giữ nguyên "Nhận in"). PHẢI chặn trước
            // `walkTo()`: nó trả false cho đơn đang giữ và nhánh dự phòng bên dưới sẽ ĐẶT THẲNG
            // trạng thái mới — tức kéo thả vẫn lọt sang "Đang in" (quy tắc 3, 13/09/2026).
            if ($order->requiresPaymentConfirmation()
                && ! in_array($newStatus, [Order::STATUS_CREATED, Order::STATUS_CANCELLED], true)) {
                return $this->apiResponse(false, Order::PAYMENT_HOLD_MESSAGE);
            }

            if ($newStatus === Order::STATUS_PRODUCED && ! $order->hasCompletedAllProductionItems()) {
                return $this->apiResponse(false, self::PRODUCED_NOT_READY_MESSAGE);
            }

            $oldStatus = $order->status;
            if ($oldStatus === $newStatus) {
                return $this->apiResponse(true, 'Trạng thái không thay đổi.', [
                    'status' => $order->status,
                ]);
            }

            $sequence = Order::statusSequence();
            $from = array_search($oldStatus, $sequence, true);
            $to = array_search($newStatus, $sequence, true);
            $isForward = $from !== false && $to !== false && $to > $from;
            $isRoutineCancel = $newStatus === Order::STATUS_CANCELLED
                && $from !== false
                && $from < array_search(Order::STATUS_PRODUCED, $sequence, true);

            // Backward moves, leaving `cancelled`, and cancelling a produced/shipped order rewrite
            // history the workshop and the accountant already acted on: admin-only, explicit `force`.
            if (! $isForward && ! $isRoutineCancel) {
                if (! $request->boolean('force')) {
                    return $this->apiResponse(false, 'Chỉ được chuyển tiếp, hoặc huỷ đơn chưa sản xuất xong. Lùi trạng thái / huỷ đơn đã sản xuất cần Admin xác nhận (gửi kèm force).');
                }

                $actor = $request->user();
                if (! $actor instanceof User || ! $actor->isAdminOrSuperAdmin()) {
                    return $this->apiResponse(false, 'Chỉ Admin / Super-Admin mới được lùi trạng thái hoặc huỷ đơn đã sản xuất.', null, 403);
                }
            }

            if ($isForward && $oldStatus === Order::STATUS_CREATED && $order->ai_dispatched_at === null) {
                return $this->apiResponse(false, self::NOT_DISPATCHED_MESSAGE);
            }

            if ($isForward && $newStatus === Order::STATUS_DELIVERED) {
                // Same path as the "Xác nhận giao" button: delivered_at, carrier, item auto-confirm.
                $result = $deliveries->confirm($order, $request->user(), null, null, null);
                if (! $result['ok']) {
                    return $this->apiResponse(false, $result['message']);
                }
            } elseif ($isForward) {
                // Kéo tới một mốc phía trước thì ĐI QUA TỪNG TRẠNG THÁI MỘT, mỗi bước
                // ghi một dòng log. Kéo thẳng từ 'Đang in' sang 'Đã sản xuất' mà chỉ
                // ghi mốc cuối là timeline mất trắng hai khâu ở giữa.
                (new ProductionStatusSync)->walkTo($order, $newStatus);
            } else {
                if (in_array($newStatus, [Order::STATUS_DELIVERING, Order::STATUS_DELIVERED], true)) {
                    (new ProductionStatusSync)->autoConfirmRemainingItemsForDelivery($order);
                }
                // Lùi lại, hoặc ra ngoài luồng chính ('cancelled'): đặt thẳng.
                $order->status = $newStatus;
                $staffReason = null;
                if ($newStatus === Order::STATUS_CANCELLED) {
                    $staffReason = trim((string) ($request->input('cancel_reason') ?? $request->input('reason') ?? ''));
                    if ($staffReason !== '') {
                        $order->cancel_reason = $staffReason;
                    }
                }
                $order->save();

                $logNote = Order::getStatusNote($newStatus);
                if ($newStatus === Order::STATUS_CANCELLED && ! empty($order->cancel_reason)) {
                    $logNote .= ': '.$order->cancel_reason;
                }

                // Nothing reverses the SO/HD already pushed: say so where the accountant will look.
                if ($order->accountant_synced_at !== null || $order->accountant_invoiced_at !== null) {
                    $logNote .= ' [Kế toán] SO/HD đã gửi sang phần mềm kế toán không tự cập nhật theo trạng thái này — cần kế toán điều chỉnh tay.';
                    Log::warning('Order status rewritten after accountant sync; SO/HD in the accountant are now stale.', [
                        'order_id' => $order->id,
                        'order_code' => $order->code,
                        'from' => $oldStatus,
                        'to' => $newStatus,
                        'actor_id' => Auth::id(),
                        'accountant_synced_at' => $order->accountant_synced_at,
                        'accountant_invoiced_at' => $order->accountant_invoiced_at,
                    ]);
                }

                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => $newStatus,
                    'user_id' => Auth::id(),
                    'note' => $logNote,
                ]);

                if ($newStatus === Order::STATUS_CANCELLED) {
                    $staffUser = Auth::user();
                    $staffName = $staffUser?->name ?: $staffUser?->username ?: 'Nhân viên';
                    CounterPrintNoteService::createOrderCancellationNote(
                        order: $order,
                        actorType: 'staff',
                        actorName: $staffName,
                        reason: $staffReason ?: $order->cancel_reason
                    );
                }

                // Forced back to "Nhận và xử lý ảnh": re-compose the images.
                if ($newStatus === Order::STATUS_CREATED) {
                    ComposeOrderImagesJob::dispatch($order);
                }
            }

            return $this->apiResponse(true, 'Đã cập nhật trạng thái.', [
                'status' => $order->status,
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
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

    public function togglePrintConfirm(int $orderItemId): JsonResponse
    {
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

            // Re-evaluate the order status from its items (ProductionStatusSync).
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
        try {
            $item = OrderItem::findOrFail($orderItemId);

            if ($item->cnc_confirmed_by) {
                $item->cnc_confirmed_by = null;
                $item->cnc_confirmed_at = null;
                if ($item->status === OrderItem::STATUS_PRODUCED) {
                    $item->status = $item->print_confirmed_by ? OrderItem::STATUS_IN_PRODUCTION : OrderItem::STATUS_CREATED;
                }
            } else {
                $item->cnc_confirmed_by = Auth::id();
                $item->cnc_confirmed_at = now();
                $item->status = OrderItem::STATUS_PRODUCED;
            }
            $item->save();
            $item->load(['cncConfirmedByUser']);

            // Re-evaluate the order status from its items (ProductionStatusSync).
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
     * ADMIN sửa đơn (thay ảnh) khi đơn đang ở trạng thái "Đang in".
     *
     * Khách hàng chốt 2026-09-05. Ba hàng rào, TÁCH BẠCH nhau — đừng gộp:
     *
     *  1. QUYỀN — middleware `admin.permission:update-order` ở tầng route. Nó kiểm
     *     `is_staff = staff` VÀ quyền đọc từ bảng `roles.permissions`, nên nhân viên
     *     xưởng / shipper / tài khoản khách đều không chạm tới được. ⚠️ KHÔNG dùng
     *     `OrderPolicy` cho việc này: `OrderPolicy::before()` trả `true` cho MỌI
     *     tài khoản `is_staff`, tức mọi ability mới thêm vào policy đều tự động mở
     *     cho cả nhân sự xưởng — đúng thứ khách dặn không được mở.
     *
     *  2. TRẠNG THÁI ĐƠN — `Order::isAdminEditable()`: chỉ `printing`, và chỉ khi
     *     `accountant_invoiced_at` còn NULL (đã phát hành hoá đơn kế toán thì khoá,
     *     tránh lệch sổ).
     *
     *  3. TIỀN — không tự tính. Toàn bộ đi qua `OrderItemsUpdateService`, tức đúng
     *     `OrderCreationService::resolveOrderItemsForPricing()` mà luồng khách dùng.
     *     Nhờ vậy `packageQuantity` / số bản in / giá ảnh vượt / chiết khấu giữ
     *     nguyên hành vi đã deploy (3 ảnh × 2 bản = 6 bản).
     *
     * CỐ Ý không scope `where('user_id', ...)` như luồng khách: admin sửa đơn CỦA
     * KHÁCH. Nhưng gốc chiết khấu vẫn phải là chủ shop của ĐƠN, không phải tài khoản
     * admin đang đăng nhập — nên `$customer` lấy từ `$order->user`.
     */
    /**
     * XEM TRƯỚC thay đổi — chạy đúng engine tính tiền nhưng KHÔNG ghi một dòng nào.
     *
     * Khách chốt 2026-09-05: admin phải nhìn được trước/sau/chênh lệch rồi mới xác nhận.
     * Vì thế bước này BẮT BUỘC dùng chung `AdminOrderEditService` với bước ghi — nếu
     * tính preview bằng một đường khác thì con số admin duyệt không phải con số sẽ lưu.
     */
    public function previewItems(AdminOrderUpdateItemsRequest $request, int $id): JsonResponse
    {
        try {
            $order = Order::with(['items.product', 'user'])->findOrFail($id);

            if (! $order->isAdminEditable()) {
                return $this->apiResponse(false, $this->adminEditBlockedMessage($order));
            }

            $owner = $order->user;
            if (! $owner) {
                return $this->apiResponse(false, 'Đơn không còn gắn với tài khoản khách nào.');
            }

            $actor = $request->user();
            $allowInactive = $actor && $actor->isSuperAdmin();
            $result = $this->adminEdit->compute($order, $request->validated('items', []), $owner->parentAccount ?? $owner, $allowInactive);

            if (! $result['ok']) {
                return $this->apiResponse(false, $result['message']);
            }

            return $this->apiResponse(true, 'OK', [
                'rows' => $result['rows'],
                'totals' => $result['totals'],
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Không tính được thay đổi: '.$exception->getMessage());
        }
    }

    /**
     * GỬI LẠI XUỐNG xưởng — đẩy lại bộ ảnh hiện tại của đơn sang workshop-upscale.
     *
     * CỐ Ý là một nút RIÊNG, không chạy tự động sau khi sửa (khách chốt phương án (b)
     * ngày 2026-09-05): `ComposeOrderImagesJob` xưa nay chỉ chạy khi đơn về trạng thái
     * `created`, nên tự bắn sau mỗi lần sửa là ghi đè thư mục ngay lúc thợ đang in.
     * Admin báo xưởng trước rồi bấm.
     */
    public function resendCompose(int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);

            // Job cũng tự bỏ qua đơn chờ thanh toán — chặn ở đây để admin nhận câu trả lời thật
            // thay vì "Đã gửi lại" cho một lần gửi không bao giờ chạy.
            if ($order->requiresPaymentConfirmation()) {
                return $this->apiResponse(false, Order::PAYMENT_HOLD_MESSAGE);
            }

            ComposeOrderImagesJob::dispatch($order);

            Log::info('Admin gửi lại ảnh xuống xưởng', [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'status' => $order->status,
                'admin_id' => Auth::id(),
            ]);

            return $this->apiResponse(true, 'Đã gửi lại ảnh của đơn xuống xưởng.');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Gửi lại thất bại: '.$exception->getMessage());
        }
    }

    /**
     * "[ĐÃ NHẬN TIỀN]" — cho phép sản xuất đơn của khách thuộc diện thanh toán trước khi sản
     * xuất (chính sách khách, 13/09/2026). Luật + dấu vết nằm ở
     * `OrderPaymentConfirmationService`; quyền `update-order` gác ở route.
     */
    public function confirmPayment(ConfirmOrderPaymentRequest $request, OrderPaymentConfirmationService $payments, int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);

            $result = $payments->confirm($order, $request->user(), $request->validated());

            $order = $result['order']->load([
                'items.product',
                'paymentConfirmedByUser:id,name',
                'statusLogs' => function ($query) {
                    $query->with('user:id,name')->orderBy('created_at');
                },
            ]);

            return $this->apiResponse($result['ok'], $result['message'], [
                'order' => new OrderResource($order),
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xác nhận thanh toán thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Admin xác nhận đơn hộ khách hàng (đơn còn trong cửa sổ chờ).
     */
    public function confirmOnBehalf(
        Request $request,
        OrderConfirmationService $confirmation,
        int $id,
    ): JsonResponse {
        try {
            $actor = $request->user();
            if (! $actor instanceof User || $actor->is_staff !== User::IS_STAFF) {
                return $this->apiResponse(false, 'Bạn không có quyền thực hiện thao tác này.', null, 403);
            }

            $order = Order::findOrFail($id);

            if (! $confirmation->confirm($order, runNow: true)) {
                return $this->apiResponse(false, 'Đơn hàng đã được xác nhận hoặc không còn ở trạng thái chờ.');
            }

            $actorName = trim((string) ($actor->name ?? 'Admin'));
            OrderStatusLog::create([
                'order_id' => $order->id,
                'status' => $order->status,
                'user_id' => $actor->id,
                'note' => "Admin {$actorName} đã xác nhận đơn hộ khách hàng.",
            ]);

            Log::info('[admin] Xác nhận đơn hộ khách hàng', [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'admin_id' => $actor->id,
            ]);

            $order = $order->fresh()->load([
                'items.product',
                'paymentConfirmedByUser:id,name',
                'statusLogs' => function ($query) {
                    $query->with('user:id,name')->orderBy('created_at');
                },
            ]);

            $message = $order->isAwaitingPayment()
                ? 'Đã xác nhận đơn hộ khách. Đơn sẽ được sản xuất sau khi xác nhận đã nhận thanh toán.'
                : 'Đã xác nhận đơn hộ khách và chuyển xuống xưởng xử lý ngay.';

            return $this->apiResponse(true, $message, [
                'order' => new OrderResource($order),
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Xác nhận đơn thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Why `Order::isAdminEditable()` said no. Invoiced orders are fixed on the accountant side:
     * re-syncing is a no-op there (it dedupes on doc_no), so editing here would split the books.
     */
    private function adminEditBlockedMessage(Order $order): string
    {
        return $order->accountant_invoiced_at !== null
            ? 'Đơn đã phát hành hoá đơn kế toán nên không sửa được ở đây — sửa trên phần mềm kế toán.'
            : 'Chỉ sửa được đơn đang ở trạng thái "Chuẩn bị in".';
    }

    public function updateItems(AdminOrderUpdateItemsRequest $request, int $id): JsonResponse
    {
        DB::beginTransaction();

        try {
            $order = Order::with(['items.product', 'user'])->findOrFail($id);

            if (! $order->isAdminEditable()) {
                DB::rollBack();

                return $this->apiResponse(false, $this->adminEditBlockedMessage($order));
            }

            $owner = $order->user;
            if (! $owner) {
                DB::rollBack();

                return $this->apiResponse(false, 'Đơn không còn gắn với tài khoản khách nào.');
            }
            $customer = $owner->parentAccount ?? $owner;

            $actor = $request->user();
            $allowInactive = $actor && $actor->isSuperAdmin();
            $consumedSources = [];
            $result = $this->adminEdit->apply($order, $request->validated('items', []), $customer, $owner, $consumedSources, $allowInactive);

            if (! $result['ok']) {
                DB::rollBack();

                return $this->apiResponse(false, $result['message']);
            }

            DB::commit();

            // Chỉ dọn ảnh nháp khi đơn đã ghi chắc. Rollback thì giữ nguyên để còn sửa lại.
            $this->adminEdit->purgeConsumedDraftSources($consumedSources);

            // Ảnh đổi ⇒ dữ liệu nhận diện (QR/vân tay ảnh) phải dựng lại, y như
            // luồng khách. Bỏ bước này là thợ quét QR ra đơn cũ.
            GenerateOrderRecognitionArtifactsJob::dispatch($order->id);

            // Yêu cầu 11: Nếu đơn đang in sửa kích thước/khung/SL -> Hoàn kho cũ và xuất lại theo thông số mới
            try {
                if ($order->status === Order::STATUS_PRINTING) {
                    app(MaterialConsumptionService::class)->recalculateConsumptionOnOrderUpdated($order, $request->user());
                }
            } catch (Throwable $matEx) {
                Log::error('Lỗi tính lại tiêu hao vật tư sau khi admin sửa đơn #'.$order->code.': '.$matEx->getMessage());
            }

            try {
                OrderStatusLog::create([
                    'order_id' => $order->id,
                    'status' => 'item_updated_while_printing',
                    'user_id' => Auth::id(),
                    'note' => 'Admin sửa thông tin ảnh/sản phẩm khi đơn đang in'.(isset($result['totals']['delta']) && $result['totals']['delta'] != 0 ? ' (chênh lệch: '.number_format($result['totals']['delta']).'đ)' : ''),
                ]);
            } catch (Throwable $logEx) {
                Log::warning('Không thể ghi log sửa đơn đang in: '.$logEx->getMessage());
            }

            Log::info('Admin sửa đơn đang in', [
                'order_id' => $order->id,
                'order_code' => $order->code,
                'admin_id' => Auth::id(),
                'total_amount' => $order->total_amount,
                'delta' => $result['totals']['delta'] ?? 0,
            ]);

            $order->load(['items.product']);

            return $this->apiResponse(true, 'Đã cập nhật đơn hàng.', [
                'order' => new OrderResource($order),
                'diff' => ['rows' => $result['rows'], 'totals' => $result['totals']],
            ]);
        } catch (ModelNotFoundException $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    public function updateNotes(Request $request, int $id): JsonResponse
    {
        try {
            $request->validate([
                'notes' => ['nullable', 'string', 'max:2000'],
            ]);

            $order = Order::findOrFail($id);
            $order->notes = $request->input('notes');
            $order->save();

            return $this->apiResponse(true, 'Đã lưu ghi chú nội bộ.', [
                'id' => $order->id,
                'notes' => $order->notes,
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy đơn hàng.');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lưu ghi chú thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Bắt lại tay việc đẩy đơn sang phần mềm kế toán khi job tự động thất bại.
     *
     * CỐ Ý KHÔNG clear `accountant_synced_at` nữa: kế toán chốt trùng theo
     * (doc_type, doc_no) nên lần bắn thứ hai chỉ trả `skipped` — không một dòng nào
     * bên kế toán đổi — trong khi cờ tự bật lại và nút báo "Đồng bộ thành công!".
     * Nút đó thành lời nói dối, và tệ hơn: nếu sau này endpoint sync biết cập nhật
     * chứng từ, nút này lập tức thành nút GHI ĐÈ SỔ cho mọi admin, không xác nhận,
     * không log nghiệp vụ. Muốn sửa chứng từ thì thao tác trên phần mềm kế toán.
     */
    public function syncAccountant(int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);

            $coveringOrderId = $order->accountantCoveredByOrderId();
            if ($coveringOrderId !== null) {
                $coveringCode = Order::query()->whereKey($coveringOrderId)->value('code') ?? '#'.$coveringOrderId;

                return $this->apiResponse(false, sprintf(
                    'Đơn này được tách ra từ đơn %s — chứng từ kế toán nằm ở đơn gốc và đã bao trọn cả phần này. Không tạo chứng từ riêng.',
                    $coveringCode,
                ));
            }

            if ($order->accountant_synced_at !== null) {
                return $this->apiResponse(true, sprintf(
                    'Đơn đã có trên phần mềm kế toán từ %s — không tạo lại. Cần sửa chứng từ thì thao tác trên phần mềm kế toán.',
                    $order->accountant_synced_at->format('d/m/Y H:i'),
                ));
            }

            if (! $order->hasReachedProduced()) {
                return $this->apiResponse(false, 'Đơn chưa đạt trạng thái "Đã sản xuất" nên chưa đồng bộ được sang kế toán.');
            }

            SyncOrderToAccountantJob::dispatchSync($order->id);

            $order->refresh();
            if ($order->accountant_synced_at) {
                return $this->apiResponse(true, 'Đồng bộ Kế Toán thành công!');
            }

            return $this->apiResponse(false, 'Đồng bộ thất bại. Vui lòng kiểm tra kết nối.');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy đơn hàng.');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi đồng bộ: '.$exception->getMessage());
        }
    }

    /**
     * Bắt lại tay tín hiệu tạo Hoá đơn bán hàng (HD) bên kế toán khi job tự động
     * thất bại. Kế toán dựng HD từ SO đã đồng bộ nên đơn bắt buộc phải sync SO
     * trước và phải đã đạt "Sẵn sàng giao/Đóng gói".
     */
    public function createAccountantInvoice(int $id): JsonResponse
    {
        try {
            $order = Order::findOrFail($id);

            // Đơn con của một lần tách không có chứng từ riêng — HD dựng từ SO của
            // đơn gốc. Chuyển hướng thao tác sang đúng đơn giữ chứng từ.
            $coveringOrderId = $order->accountantCoveredByOrderId();
            if ($coveringOrderId !== null) {
                $coveringCode = Order::query()->whereKey($coveringOrderId)->value('code') ?? '#'.$coveringOrderId;

                return $this->apiResponse(false, sprintf(
                    'Đơn này được tách ra từ đơn %s — hoá đơn phải tạo từ đơn gốc (SO của đơn gốc đã bao trọn cả phần này).',
                    $coveringCode,
                ));
            }

            if (! $order->hasReachedDelivering()) {
                return $this->apiResponse(false, 'Đơn chưa đạt trạng thái "Đã sản xuất".');
            }

            if (! $order->hasCompletedAllProductionItems()) {
                return $this->apiResponse(false, 'Đơn chưa kết thúc đủ các khâu sản xuất cho toàn bộ sản phẩm theo đơn đặt hàng.');
            }

            if ($order->accountant_synced_at === null) {
                return $this->apiResponse(false, 'Đơn chưa đồng bộ sang kế toán. Bấm "Đồng bộ Kế Toán" trước.');
            }

            // Bấm tay = ép làm lại, kể cả khi cờ đã bật (kế toán lỡ xoá HD).
            CreateAccountantInvoiceJob::resetInvoicedFlag($order);

            CreateAccountantInvoiceJob::dispatchSync($order->id);

            if (! CreateAccountantInvoiceJob::invoicedColumnExists()) {
                return $this->apiResponse(true, 'Đã gửi yêu cầu tạo hoá đơn kế toán.');
            }

            $order->refresh();
            if ($order->accountant_invoiced_at) {
                return $this->apiResponse(true, 'Tạo hoá đơn kế toán thành công!');
            }

            return $this->apiResponse(false, 'Tạo hoá đơn thất bại. Vui lòng kiểm tra kết nối.');
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy đơn hàng.');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi tạo hoá đơn: '.$exception->getMessage());
        }
    }

    /**
     * Update sort order of multiple orders within the same status.
     * Expects: { orders: [{ id: number, sort_order: number }, ...] }
     */
    public function updateSortOrder(Request $request): JsonResponse
    {
        try {
            $ordersData = $request->input('orders', []);

            if (! is_array($ordersData) || empty($ordersData)) {
                return $this->apiResponse(false, 'Danh sách đơn hàng không hợp lệ.');
            }

            foreach ($ordersData as $orderData) {
                if (! isset($orderData['id']) || ! isset($orderData['sort_order'])) {
                    continue;
                }

                Order::where('id', $orderData['id'])
                    ->update(['sort_order' => (int) $orderData['sort_order']]);
            }

            return $this->apiResponse(true, 'Đã cập nhật thứ tự.');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Shippers only see orders assigned to them (same scope as index()).
     */
    private function shipperCannotSee(Order $order): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isShipper() && (int) $order->delivery_user_id !== (int) $user->id;
    }

    public function showByCode(string $code): JsonResponse
    {
        try {
            // statusLogs: the scan page shows "from -> to, by whom" right after a scan.
            $order = Order::with([
                'items.product',
                'user',
                'statusLogs' => fn ($q) => $q->with('user:id,name')->orderBy('created_at'),
            ])
                ->where('code', $code)
                ->firstOrFail();

            if ($this->shipperCannotSee($order)) {
                return $this->apiResponse(false, 'Bạn không có quyền xem đơn này.', null, 403);
            }

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', [
                'order' => new OrderResource($order),
                'user' => new UserResource($order->user),
            ]);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy dữ liệu: '.$exception->getMessage());
        }
    }

    public function qr(string $code): JsonResponse
    {
        $order = Order::query()
            ->select(['id', 'code'])
            ->where('code', $code)
            ->first();

        if (! $order) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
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
        $code = (string) $request->input('code');

        $photo = OrderItemPhoto::query()
            ->with(['item.order'])
            ->where('code', $code)
            ->first();

        if (! $photo || ! $photo->item || ! $photo->item->order) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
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

        $progress = $this->getOrderScanProgress($order->id, Auth::id());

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

    /**
     * Tách 1 phần items của đơn hàng ra đơn mới.
     *
     * Use cases:
     *   - Giao sớm: 1 phần items in xong → tách + chuyển sang produced
     *   - In lại: items lỗi → tách + đẩy về in_production
     *   - Khách gấp: ưu tiên 1 vài items → tách + mark rush
     *
     * Đơn con KHÔNG fire OrderCreated event (observer guard theo parent_order_id),
     * chỉ dispatch job cần thiết: ComposeOrderImagesJob + SyncOrderToAccountantJob.
     *
     * KẾ TOÁN — "một đơn gốc = một SO = một HD":
     * Tách đơn là việc chia lô SẢN XUẤT/GIAO HÀNG của xưởng, không phải nghiệp vụ
     * kế toán. Khách đặt X thì nợ X, dù xưởng in làm hai đợt. Nên khi đơn cha ĐÃ
     * lên sổ (`accountant_synced_at` khác null):
     *   - KHÔNG clear `accountant_synced_at` (clear chỉ tạo re-sync no-op vì
     *     OrderSyncService trả `skipped`, rồi cờ tự bật lại → báo thành công giả),
     *   - KHÔNG tạo SO thứ hai cho đơn con (đây chính là đường ghi doanh thu 2 lần),
     *   - Đơn con mang `accountant_covered_by_order_id` = đơn GỐC giữ chứng từ; SO
     *     của đơn gốc giữ nguyên mọi dòng nên đã bao trọn cả phần vừa tách.
     * Cần 2 hoá đơn riêng cho 2 lô giao → kế toán TỰ tách SO trên phần mềm kế toán
     * (SalesOrderSplitMergeController: di chuyển dòng nên bảo toàn tiền tuyệt đối).
     *
     * HỆ QUẢ CỐ Ý: sau khi tách, `sales_documents.total_amount` của SO cha KHÁC
     * `orders.total_amount` của đơn cha (SO giữ số gốc, đơn cha đã giảm). Đừng viết
     * job nào đối chiếu 1-1 hai số này theo mã đơn.
     *
     * Phụ phí đơn gấp được CHIA LẠI theo tỉ lệ tiền hàng chứ không nhân đôi:
     * tổng phụ phí (và tổng phải thu) của cha + con luôn bằng đúng số trước khi tách.
     */
    /**
     * Cập nhật Hạn giao hàng & Số ĐT xe/Nhà xe — Yêu cầu 8 & 12
     * Chỉ Super Admin, Admin và Moderator (Người kiểm duyệt) được phép sửa.
     */
    public function updateDeliveryInfo(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->canEditDeliveryInfo()) {
            return response()->json([
                'status' => false,
                'message' => 'Bạn không có quyền chỉnh sửa hạn giao hàng hoặc thông tin nhà xe.',
                'result' => null,
            ], 403);
        }

        try {
            $order = Order::findOrFail($id);

            // Cập nhật Hạn giao hàng nếu có truyền
            if ($request->has('expected_delivery_at')) {
                $rawDate = $request->input('expected_delivery_at');
                $order->expected_delivery_at = $rawDate
                    ? Carbon::parse($rawDate)->toDateTimeString()
                    : null;
            }

            // Cập nhật Số ĐT xe/Nhà xe nếu có truyền
            if ($request->has('delivery_address')) {
                $carrierInfo = trim((string) $request->input('delivery_address'));
                $order->delivery_address = $carrierInfo !== '' ? $carrierInfo : null;

                // Tự động ghi nhớ theo customer ID nếu khách chưa có nhà xe nào (không ghi đè nhà xe đã lưu)
                $ownerId = $order->user?->parent_user_id ?: $order->user_id;
                if ($ownerId && $carrierInfo !== '') {
                    $hasCarrier = Address::where('user_id', $ownerId)
                        ->where('address_type', 'carrier')
                        ->exists();
                    if (! $hasCarrier) {
                        Address::create([
                            'user_id' => $ownerId,
                            'address_type' => 'carrier',
                            'name' => null,
                            'phone' => null,
                            'address_line' => $carrierInfo,
                            'is_default' => true,
                        ]);
                    }

                    // Tự động điền số xe cho các đơn hàng đang hoạt động khác của khách đang bị trống
                    Order::where(function ($q) use ($ownerId, $order) {
                        $q->where('user_id', $ownerId);
                        if ($order->user_id && (int) $order->user_id !== (int) $ownerId) {
                            $q->orWhere('user_id', $order->user_id);
                        }
                    })
                        ->where('id', '!=', $order->id)
                        ->where(function ($q) {
                            $q->whereNull('delivery_address')->orWhere('delivery_address', '');
                        })
                        ->whereNotIn('status', [Order::STATUS_DELIVERED, Order::STATUS_CANCELLED])
                        ->update(['delivery_address' => $carrierInfo]);
                }
            }

            // Cập nhật địa chỉ khách hàng nếu có truyền
            if ($request->has('address_line')) {
                $addressLine = trim((string) $request->input('address_line'));
                $order->address_line = $addressLine !== '' ? $addressLine : null;
                // The pair is one unit: a new line never keeps the previous province.
                $province = trim((string) $request->input('province'));
                $order->province = $province !== '' ? $province : null;

                // Tự động ghi nhớ vào sổ địa chỉ khách hàng trên Admin
                $ownerId = $order->user?->parent_user_id ?: $order->user_id;
                if ($ownerId && $addressLine !== '') {
                    $defaultAddr = Address::where('user_id', $ownerId)
                        ->where('address_type', '!=', 'carrier')
                        ->orderByDesc('is_default')
                        ->first();

                    if ($defaultAddr) {
                        $defaultAddr->update([
                            'address_line' => $addressLine,
                            'province' => $order->province,
                        ]);
                    } else {
                        Address::create([
                            'user_id' => $ownerId,
                            'name' => $order->customer_name ?: 'Địa chỉ chính',
                            'phone' => $order->customer_phone,
                            'address_type' => 'home',
                            'address_line' => $addressLine,
                            'province' => $order->province,
                            'is_default' => 1,
                        ]);
                    }
                }
            }

            // Cập nhật Tên đơn hàng / Tên lô hàng (couple_name) nếu có truyền
            if ($request->has('couple_name')) {
                $coupleName = trim((string) $request->input('couple_name'));
                $order->couple_name = $coupleName !== '' ? mb_substr($coupleName, 0, 255) : null;
                if ($coupleName === '') {
                    $order->bride_name = null;
                    $order->groom_name = null;
                }
            }

            // Cập nhật Nhà xe đã gửi (delivery_carrier) khi Super Admin / Quầy sửa lại
            if ($request->has('delivery_carrier')) {
                $carrierVal = trim((string) $request->input('delivery_carrier'));
                $order->delivery_carrier = $carrierVal !== '' ? mb_substr($carrierVal, 0, 255) : null;
                if ($order->delivery_carrier !== null && ! $order->carrier_assigned_at) {
                    $order->carrier_assigned_at = now();
                }
            }

            // Cập nhật Nhân viên vận chuyển (delivery_user_id) khi Super Admin / Quầy sửa lại
            if ($request->has('delivery_user_id')) {
                $shipperId = $request->input('delivery_user_id');
                $order->delivery_user_id = ($shipperId !== null && $shipperId !== '') ? (int) $shipperId : null;
                if ($order->delivery_user_id) {
                    OrderStatusLog::query()
                        ->where('order_id', $order->id)
                        ->where('status', Order::STATUS_DELIVERED)
                        ->update(['user_id' => $order->delivery_user_id]);
                }
            }

            $order->save();
            $order->load('deliveryUser:id,name');

            if ($request->has('address_line') && config('services.accountant_sync.enabled')) {
                $ownerForSync = $order->user?->parentAccount ?? $order->user;
                if ($ownerForSync) {
                    app(CustomerPushService::class)->push($ownerForSync, overwrite: true);
                }
            }

            return $this->apiResponse(true, 'Cập nhật thông tin giao hàng thành công.', [
                'id' => $order->id,
                'expected_delivery_at' => $order->expected_delivery_at ? Carbon::parse($order->expected_delivery_at)->format('Y-m-d H:i:s') : null,
                'delivery_address' => $order->delivery_address,
                'delivery_carrier' => $order->delivery_carrier,
                'carrier_assigned_at' => $order->carrier_assigned_at ? Carbon::parse($order->carrier_assigned_at)->format('Y-m-d H:i:s') : null,
                'delivery_user_id' => $order->delivery_user_id,
                'delivery_user_name' => $order->deliveryUser?->name,
                'address_line' => $order->address_line,
                'province' => $order->province,
                'couple_name' => $order->couple_name,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->apiResponse(false, 'Không tìm thấy đơn hàng.');
        } catch (Throwable $e) {
            return $this->apiResponse(false, 'Lỗi cập nhật: '.$e->getMessage());
        }
    }

    /**
     * Tra cứu thông tin nhà xe đã lưu gần nhất theo khách hàng — Yêu cầu 12
     */
    public function latestCarrierInfo(Request $request): JsonResponse
    {
        $userId = $request->input('user_id') ? (int) $request->input('user_id') : null;
        $customerName = $request->input('customer_name');
        $customerPhone = $request->input('customer_phone');

        $carrierInfo = Order::resolveLatestCarrierInfo($userId, $customerPhone, $customerName);

        return response()->json([
            'status' => true,
            'result' => [
                'carrier_info' => $carrierInfo,
            ],
        ]);
    }

    public function split(
        OrderSplitRequest $request,
        OrderCodeGenerator $codeGenerator,
        OrderRecognitionService $recognition,
        int $id
    ): JsonResponse {
        try {
            $parent = Order::with('items')->findOrFail($id);
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy dữ liệu');
        }

        // Đơn còn chờ thanh toán: tách ra là sinh đơn con ở trạng thái tuỳ chọn — một cửa
        // vòng qua "[ĐÃ NHẬN TIỀN]". Nhận tiền xong rồi hãy tách (13/09/2026).
        if ($parent->requiresPaymentConfirmation()) {
            return $this->apiResponse(false, Order::PAYMENT_HOLD_MESSAGE);
        }

        try {
            $itemIds = (array) $request->input('order_item_ids', []);
            $newStatus = $request->input('new_status') ?? $parent->status;
            // The moved items already went through every step up to the parent's status (stock,
            // SO/HD were booked there): the child starts at that point and walks forward from it.
            // Starting it at `created` would deduct the same materials a second time on `printing`.
            $sequence = Order::statusSequence();
            $parentIndex = array_search($parent->status, $sequence, true);
            $startStatus = $parentIndex !== false && $parentIndex < array_search($newStatus, $sequence, true)
                ? $parent->status
                : $newStatus;
            // Item statuses stop at `produced` (OrderItem::STATUS_*).
            $itemStatus = array_search($newStatus, $sequence, true) > array_search(Order::STATUS_PRODUCED, $sequence, true)
                ? OrderItem::STATUS_PRODUCED
                : $newStatus;
            $markRush = $request->boolean('mark_rush');
            $note = (string) ($request->input('note') ?? '');

            $childCode = $codeGenerator->generate();

            /**
             * Đơn nào đang GIỮ chứng từ kế toán cho lô hàng này (null = chưa ai giữ,
             * mỗi đơn tự sync SO riêng như cũ).
             *
             * Thứ tự hai nhánh là CỐ Ý: hỏi "đơn cha có được đơn khác bao chứng từ
             * không" TRƯỚC. Tách đệ quy sinh ra đơn cha trung gian có
             * `accountant_synced_at` = NULL (đơn mới, chưa từng sync) nhưng vẫn nằm
             * trong chứng từ của đơn gốc; nếu chỉ xét `accountant_synced_at` thì
             * cháu sẽ tưởng mình tự do và tự đẻ SO thứ hai.
             */
            $coveringOrderId = $parent->accountantCoveredByOrderId()
                ?? ($parent->accountant_synced_at !== null ? $parent->id : null);

            $child = DB::transaction(function () use ($parent, $itemIds, $startStatus, $itemStatus, $markRush, $note, $childCode, $recognition, $coveringOrderId) {
                $child = new Order([
                    'code' => $childCode,
                    'user_id' => $parent->user_id,
                    'parent_order_id' => $parent->id,
                    'assigned_to' => $parent->assigned_to,
                    'status' => $startStatus,
                    'sort_order' => 1,
                    'payment_status' => 'unpaid',
                    'total_amount' => 0,
                    'customer_name' => $parent->customer_name,
                    'customer_phone' => $parent->customer_phone,
                    'shop_name' => $parent->shop_name,
                    'delivery_name' => $parent->delivery_name,
                    'bride_name' => $parent->bride_name,
                    'groom_name' => $parent->groom_name,
                    'delivery_phone' => $parent->delivery_phone,
                    'delivery_address' => $parent->delivery_address,
                    'address_line' => $parent->address_line,
                    'province' => $parent->province,
                    'postal_code' => $parent->postal_code,
                    'delivery_notes' => $parent->delivery_notes,
                    'expected_delivery_at' => $parent->expected_delivery_at,
                    'rush' => $markRush || (bool) $parent->rush,
                    'is_staff_rush' => $markRush ? true : (bool) $parent->is_staff_rush,
                    'rush_surcharge' => 0, // tính lại ở bước chia phụ phí bên dưới
                    'color_test' => $parent->color_test,
                    'split_delivery' => false,
                    'notes' => sprintf('[Tách từ %s] %s', $parent->code, $note),
                    // Đơn con là một phần của CÙNG đơn khách đặt ⇒ mang nguyên chính sách đã chép
                    // trên đơn gốc (quy tắc 4), không đọc lại hồ sơ khách.
                    'price_adjustment_applied' => $parent->price_adjustment_applied,
                    'payment_required_before_production' => (bool) $parent->payment_required_before_production,
                ]);

                // Đơn gốc đã nhận tiền (đơn còn chờ tiền bị chặn tách ở đầu hàm) ⇒ đơn con thừa
                // hưởng dấu vết xác nhận, không bị giữ lại lần hai. Số tiền để trống: khoản đã
                // thu nằm ở đơn gốc, chép sang là đếm hai lần.
                if ($parent->payment_required_before_production) {
                    $child->forceFill([
                        'payment_confirmed' => (bool) $parent->payment_confirmed,
                        'payment_confirmed_by' => $parent->payment_confirmed_by,
                        'payment_confirmed_at' => $parent->payment_confirmed_at,
                        'payment_method' => $parent->payment_method,
                        'payment_note' => sprintf('Đã thanh toán cùng đơn gốc %s.', $parent->code),
                    ]);
                }

                if ($coveringOrderId !== null && Order::accountantCoveredColumnExists()) {
                    $child->setAttribute(Order::COVERED_BY_COLUMN, $coveringOrderId);
                }

                $child->save();

                OrderItem::query()
                    ->whereIn('id', $itemIds)
                    ->update([
                        'order_id' => $child->id,
                        'status' => $itemStatus,
                    ]);

                /**
                 * QR đơn con nhúng mã đơn (`{code}-ITEM{id}`), nên item chuyển sang đơn
                 * mới phải được phát lại payload theo mã mới. Bỏ qua bước này thì
                 * resolveQrRecognition() vẫn đối chiếu mã cha và trả "không tìm thấy"
                 * khi xưởng quét. Đọc lại theo order_id để chỉ chạm item thực sự đã chuyển.
                 */
                OrderItem::query()
                    ->where('order_id', $child->id)
                    ->get()
                    ->each(function (OrderItem $movedItem) use ($child, $recognition): void {
                        OrderItemPhoto::query()
                            ->where('order_item_id', $movedItem->id)
                            ->update([
                                'group_qr_payload' => $recognition->buildGroupQrPayload($child->code, $movedItem),
                            ]);
                    });

                /**
                 * Phụ phí đơn gấp = 10% TIỀN HÀNG, là khoản cấp đơn hàng chứ không
                 * thuộc dòng nào. Vì 10%·A + 10%·B == 10%·(A+B), chia theo tỉ lệ tiền
                 * hàng giữ nguyên tổng phải thu. Phần dư làm tròn dồn về đơn cha
                 * (`$original - $childSurcharge`) nên tổng LUÔN khớp tuyệt đối, không
                 * bao giờ thu thừa của khách.
                 *
                 * Đọc phụ phí gốc TRƯỚC khi ghi đè bất cứ thứ gì.
                 * `min()` chặn trường hợp phụ phí cũ đã lệch (đơn cũ, sửa tay) làm
                 * phần của con vượt quá tổng gốc → cha bị âm.
                 */
                $originalSurcharge = (int) $parent->rush_surcharge;

                $childSubtotal = (int) OrderItem::query()
                    ->where('order_id', $child->id)
                    ->sum('line_total');
                $parentSubtotal = (int) OrderItem::query()
                    ->where('order_id', $parent->id)
                    ->sum('line_total');

                // CỐ Ý không sinh phụ phí mới: tách đơn (kể cả có mark_rush) là thao
                // tác NỘI BỘ của xưởng, không được phép phát sinh khoản thu mới.
                $childSurcharge = $originalSurcharge > 0
                    ? min($originalSurcharge, (int) round($childSubtotal * Order::RUSH_SURCHARGE_RATE))
                    : 0;
                $parentSurcharge = $originalSurcharge - $childSurcharge;

                $child->rush_surcharge = $childSurcharge;
                $child->total_amount = $childSubtotal + $childSurcharge;
                $child->save();

                $parent->rush_surcharge = $parentSurcharge;
                $parent->total_amount = $parentSubtotal + $parentSurcharge;
                $parent->split_delivery = true;
                // CỐ Ý KHÔNG clear accountant_synced_at — xem docblock của split().
                $parent->save();

                OrderStatusLog::create([
                    'order_id' => $parent->id,
                    'status' => $parent->status,
                    'user_id' => Auth::id(),
                    'note' => sprintf(
                        'Tách %d items sang đơn %s.',
                        count($itemIds),
                        $child->code,
                    ),
                ]);

                $childLogNote = sprintf('Tách từ đơn %s.', $parent->code);
                if ($coveringOrderId !== null) {
                    $coveringCode = $coveringOrderId === $parent->id
                        ? $parent->code
                        : (Order::query()->whereKey($coveringOrderId)->value('code') ?? '#'.$coveringOrderId);

                    $childLogNote .= sprintf(' Chứng từ kế toán nằm ở đơn gốc %s.', $coveringCode);
                }

                OrderStatusLog::create([
                    'order_id' => $child->id,
                    'status' => $child->status,
                    'user_id' => Auth::id(),
                    'note' => $childLogNote,
                ]);

                return $child;
            });

            // After the commit, so each step fires its own OrderStatusChanged (logs, material, notifications).
            (new ProductionStatusSync)->walkTo($child, $newStatus);

            /**
             * Đơn cha chưa lên sổ → mỗi đơn tự sync thành SO riêng như cũ.
             * Đơn cha ĐÃ lên sổ → không đơn nào được sync lại: SO của đơn gốc đã bao
             * trọn cả hai. Chỉ bắn tín hiệu dựng HD nếu đơn con giao trước đơn cha,
             * và bắn theo id ĐƠN GỐC (idempotent nhờ findExistingInvoice bên kế toán).
             */
            if ($coveringOrderId === null) {
                SyncOrderToAccountantJob::dispatch($parent->id);
                SyncOrderToAccountantJob::dispatch($child->id);
            } elseif ($child->isReadyForAccountantInvoice()) {
                CreateAccountantInvoiceJob::dispatch($coveringOrderId);
            }

            ComposeOrderImagesJob::dispatch($child);
            // Compose lại cho parent vì items giảm
            ComposeOrderImagesJob::dispatch($parent);

            OrderSplit::dispatch($parent, $child);

            $parent->refresh()->load([
                'items.product',
                'statusLogs' => fn ($q) => $q->with('user:id,name')->orderBy('created_at'),
                'childOrders:id,code,status,total_amount,parent_order_id',
            ]);
            $child->load([
                'items.product',
                'statusLogs' => fn ($q) => $q->with('user:id,name')->orderBy('created_at'),
                'parentOrder:id,code,status',
            ]);

            return $this->apiResponse(true, 'Tách đơn thành công', [
                'parent' => new OrderResource($parent),
                'child' => new OrderResource($child),
            ]);
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Tách đơn thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Danh sách đơn hàng sau 36 tiếng kể từ khi tạo mà còn thiếu ít nhất 1 khâu chưa quét xác nhận.
     * Cung cấp dữ liệu cảnh báo cố định ngang hàng với tiêu đề Danh sách đơn hàng.
     */
    public function overdueScanAlerts(Request $request): JsonResponse
    {
        $thresholdHours = 36;
        $cutoffTime = now()->subHours($thresholdHours);

        $orders = Order::query()
            ->with([
                'user:id,name,username,shop_name,phone',
                'items:id,order_id,product_id,product_code,product_name,status,print_confirmed_by,print_confirmed_at,cnc_confirmed_by,cnc_confirmed_at,frame_type_name,album_cover_type',
                // `OrderItem::getDepartment()` reads the product's category (was one query per item).
                'items.product:id,product_category_id',
            ])
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->where('created_at', '<=', $cutoffTime)
            ->where('created_at', '>=', now()->subDays(30))
            ->orderBy('created_at', 'asc')
            ->get();

        $resultOrders = [];

        foreach ($orders as $order) {
            $missingStages = [];
            $missingPrintCount = 0;
            $missingCncCount = 0;
            $missingDeptCounts = [
                'go' => 0,
                'album' => 0,
                'khung_t' => 0,
            ];

            foreach ($order->items as $item) {
                if (! $item->print_confirmed_by) {
                    $missingPrintCount++;
                }

                if (! $item->cnc_confirmed_by && $item->status !== OrderItem::STATUS_PRODUCED) {
                    $missingCncCount++;
                    $dept = method_exists($item, 'getDepartment') ? $item->getDepartment() : 'go';
                    if (isset($missingDeptCounts[$dept])) {
                        $missingDeptCounts[$dept]++;
                    }
                }
            }

            if ($missingPrintCount > 0) {
                $missingStages[] = 'Khâu In ấn';
            }
            if ($missingDeptCounts['go'] > 0) {
                $missingStages[] = 'Khâu 1: Gỗ / 4K';
            }
            if ($missingDeptCounts['album'] > 0) {
                $missingStages[] = 'Khâu 2: Album';
            }
            if ($missingDeptCounts['khung_t'] > 0) {
                $missingStages[] = 'Khâu 3: Khung T';
            }

            // Đơn đã giao (delivered) và đã xác nhận đủ 100% CNC thì đã hoàn tất, bỏ qua
            if ($order->status === Order::STATUS_DELIVERED && $missingCncCount === 0) {
                continue;
            }

            // Nếu các item đều đã xác nhận CNC & In nhưng đơn chưa được Quầy quét giao
            if (empty($missingStages) && ! in_array($order->status, [Order::STATUS_DELIVERING, Order::STATUS_DELIVERED], true)) {
                $missingStages[] = 'Khâu Quầy & Giao hàng';
            }

            if (empty($missingStages)) {
                continue;
            }

            $hoursElapsed = round(abs(now()->diffInMinutes($order->created_at)) / 60, 1);
            $customerName = $order->user?->shop_name ?: ($order->user?->name ?: ($order->customer_name ?: 'Khách lẻ'));

            $resultOrders[] = [
                'id' => $order->id,
                'code' => $order->code,
                'customer_name' => $customerName,
                'customer_phone' => $order->user?->phone ?: ($order->customer_phone ?: ''),
                'created_at' => $order->created_at?->format('Y-m-d H:i:s'),
                'created_at_human' => $order->created_at?->diffForHumans(short: true),
                'hours_elapsed' => $hoursElapsed,
                'status' => $order->status,
                'status_label' => Order::statusLabel((string) $order->status),
                'missing_stages' => $missingStages,
                'total_items' => $order->items->count(),
                'missing_print_count' => $missingPrintCount,
                'missing_cnc_count' => $missingCncCount,
            ];
        }

        return $this->apiResponse(true, 'Lấy cảnh báo quá hạn quét thành công', [
            'count' => count($resultOrders),
            'threshold_hours' => $thresholdHours,
            'orders' => $resultOrders,
        ]);
    }
}
