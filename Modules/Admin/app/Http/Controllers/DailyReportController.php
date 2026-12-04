<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Jobs\CreateAccountantInvoiceJob;
use App\Jobs\SyncOrderToAccountantJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Support\RevenueSecurityGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DailyReportController extends Controller
{
    /**
     * Endpoint chính cho Màn hình điều hành Kế toán / Tin Hàng Ngày.
     * Chỉ Admin/Super-Admin hoặc tài khoản có role Kế Toán mới được phép truy cập.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->apiResponse(false, 'Chưa đăng nhập.', null, 401);
        }

        // Kiểm tra quyền: Chỉ Kế Toán và Admin/SuperAdmin
        $canAccess = method_exists($user, 'canAccessAccountantDashboard')
            ? $user->canAccessAccountantDashboard()
            : ($user->isAdminOrSuperAdmin() || $user->isAccountant());

        if (! $canAccess) {
            return $this->apiResponse(false, 'Bạn không có quyền truy cập dữ liệu Kế toán và Tin hàng ngày.', null, 403);
        }

        try {
            $range = (string) $request->input('range', 'daily');
            [$startDate, $endDate, $filterMeta] = $this->resolveDateRange($request);

            // ─────────────────────────────────────────────────────────────
            // CÁC MỤC ĐIỀU HÀNH CHÍNH
            // ─────────────────────────────────────────────────────────────

            // Đồng bộ số dư công nợ thực tế (TK 131) từ hệ thống Kế toán 1 lần dùng chung
            $accountantBalances = $this->fetchAccountantBalancesMap();

            // Ô 1: 💰 KHÁCH THANH TOÁN: Khách thanh toán trước mới được in & Khách 20% (chỉ khi phát sinh đơn)
            $payingCustomersData = $this->getPayingCustomersSection($startDate, $endDate, $accountantBalances);

            // Ô 2: 💳 ĐẾN HẠN 5TR / 10TR (Mục VI)
            $debtLimitData = $this->getDebtLimitSection($accountantBalances);

            // Ô 3: 🧾 ĐƠN IN-HOUSE (Mục VII)
            $inhouseOrdersData = $this->getInhouseOrdersSection($startDate, $endDate);

            // Ô 6: 📸 ĐƠN HÀNG MẪU (Ghi chú mẫu, ảnh mẫu, anh mau, in mẫu, in mau)
            $sampleOrdersData = $this->getSampleOrdersSection($startDate, $endDate);

            // Ô 4: ⏳ KHÁCH IN TRONG 7 NGÀY (Khách trong admin ≥ 7 ngày không phát sinh đơn)
            $inactive7DaysData = $this->getInactive7DaysCustomersSection($accountantBalances);

            // Ô 5: ⚠️ CÔNG NỢ CẦN XỬ LÝ (Mục X) — Đồng bộ công nợ thực tế từ Kế toán
            $actionableDebtsData = $this->getActionableDebtsSection($startDate, $endDate, $accountantBalances);

            // Ô 7: 🧾 HÓA ĐƠN / NGÀY — Thống kê đơn trong ngày và đối soát xuất đủ hóa đơn Kế toán
            $dailyInvoicesData = $this->getDailyInvoicesSection($startDate, $endDate);

            // ─────────────────────────────────────────────────────────────
            // BÁO CÁO KẾ TOÁN CHUYÊN SÂU (GIỮ NGUYÊN, KHÓA MẬT KHẨU MỤC ĐỐI SOÁT DOANH THU)
            // ─────────────────────────────────────────────────────────────
            $deliveredUnpaidData = $this->getDeliveredUnpaidSection($accountantBalances);
            $reconciliationLabel = 'Đối soát Doanh thu & Thanh toán ('.($filterMeta['label'] ?? $range).')';
            if (RevenueSecurityGuard::isUnlocked($request, $reconciliationLabel)) {
                $reconciliationData = $this->getReconciliationSection($startDate, $endDate);
            } else {
                $reconciliationData = [
                    'locked' => true,
                    'summary' => null,
                    'anomalies' => [],
                ];
            }
            $cancellationsData = $this->getCancellationsAndRefundsSection($startDate, $endDate);
            $priceAdjustmentsData = $this->getPriceAdjustmentsSection($startDate, $endDate);
            $debtAgingData = $this->getDebtAgingSection($accountantBalances);

            return $this->apiResponse(true, 'Tải tin điều hành kế toán thành công', [
                'meta' => [
                    'range' => $range,
                    'start_date' => $startDate->toDateTimeString(),
                    'end_date' => $endDate->toDateTimeString(),
                    'filter_label' => $filterMeta['label'] ?? '',
                    'accountant_balance_available' => $accountantBalances !== null,
                ],
                // Tương thích ngược với Sidebar star indicator
                'summary' => [
                    'prepay_and_adjusted_count' => $payingCustomersData['count'],
                    'debt_limit_count' => $debtLimitData['total_due_count'],
                    'inhouse_orders_count' => $inhouseOrdersData['summary']['total_orders'],
                    'sample_orders_count' => $sampleOrdersData['summary']['total_orders'],
                    'inactive_7_days_count' => $inactive7DaysData['count'],
                    'cancelled_orders_count' => $cancellationsData['summary']['total_cancelled_orders'],
                    'edited_while_printing_count' => $priceAdjustmentsData['summary']['edit_while_printing_count'],
                ],
                // 5 thẻ tóm tắt nổi bật
                'overview_cards' => [
                    'paying_customers' => [
                        'count' => $payingCustomersData['count'],
                        'total_due' => $payingCustomersData['total_due_sum'],
                        'label' => 'Khách thanh toán',
                    ],
                    'debt_limit' => [
                        'count' => $debtLimitData['total_due_count'],
                        'count_5m' => $debtLimitData['count_5m'],
                        'count_10m' => $debtLimitData['count_10m'],
                        'label' => 'Đến hạn 5tr / 10tr',
                    ],
                    'inhouse' => [
                        'count' => $inhouseOrdersData['summary']['total_orders'],
                        'total_amount' => $inhouseOrdersData['summary']['total_amount'],
                        'label' => 'Đơn '.config('brand.name'),
                    ],
                    'sample_orders' => [
                        'count' => $sampleOrdersData['summary']['total_orders'],
                        'total_amount' => $sampleOrdersData['summary']['total_amount'],
                        'label' => 'Đơn hàng mẫu',
                    ],
                    'inactive_7_days' => [
                        'count' => $inactive7DaysData['count'],
                        'label' => 'Khách in trong 7 ngày',
                    ],
                    'actionable_debts' => [
                        'count' => $actionableDebtsData['count'],
                        'total_debt' => $actionableDebtsData['total_debt'],
                        'label' => 'Công nợ cần xử lý',
                    ],
                    'daily_invoices' => [
                        'total_count' => $dailyInvoicesData['total_count'],
                        'invoiced_count' => $dailyInvoicesData['invoiced_count'],
                        'missing_count' => $dailyInvoicesData['missing_count'],
                        'is_fully_invoiced' => $dailyInvoicesData['is_fully_invoiced'],
                        'status_label' => $dailyInvoicesData['status_label'],
                        'status_color' => $dailyInvoicesData['status_color'],
                        'label' => 'Hóa đơn / Ngày',
                    ],
                ],
                // Chi tiết các mục chính
                'daily_news' => [
                    'paying_customers' => $payingCustomersData['items'],
                    'debt_limit' => $debtLimitData,
                    'inhouse_orders' => $inhouseOrdersData,
                    'sample_orders' => $sampleOrdersData,
                    'inactive_7_days' => $inactive7DaysData['items'],
                    'actionable_debts' => $actionableDebtsData['items'],
                    'daily_invoices' => $dailyInvoicesData,
                ],
                // Chi tiết các báo cáo chuyên sâu
                'reports' => [
                    'delivered_unpaid' => $deliveredUnpaidData,
                    'reconciliation' => $reconciliationData,
                    'cancellations' => $cancellationsData,
                    'price_adjustments' => $priceAdjustmentsData,
                    'debt_aging' => $debtAgingData,
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->apiResponse(false, 'Lỗi tải dữ liệu kế toán: '.$e->getMessage());
        }
    }

    /**
     * Newest non-cancelled order of each given account, in ONE query (window function: PostgreSQL + sqlite).
     *
     * @param  array<int, int>  $userIds
     * @return Collection<int, Order> keyed by `user_id`
     */
    private function latestOrderPerUser(array $userIds): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        $ranked = Order::query()
            ->whereIn('user_id', array_values(array_unique($userIds)))
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->select('id', 'code', 'total_amount', 'status', 'created_at', 'user_id')
            ->selectRaw('row_number() over (partition by user_id order by created_at desc, id desc) as rn');

        return Order::query()
            ->fromSub($ranked, 'orders')
            ->where('rn', 1)
            ->get()
            ->keyBy('user_id');
    }

    /**
     * Unpaid, non-cancelled orders (newest first) of every studio = owner + team members, in ONE query.
     *
     * @param  Collection<int, User>  $owners  with `teamMembers` loaded
     * @param  array<string, int|float|string>  $balances  accountant balance per partner code
     * @return Collection<array-key, mixed> order collections keyed by owner id
     */
    private function unpaidOrdersByOwner(Collection $owners, array $balances): Collection
    {
        $ownerOf = [];
        foreach ($owners as $owner) {
            // Only owners with a positive balance are ever read by the callers; skip the rest.
            $partnerCode = trim((string) $owner->customer_code);
            if ((int) ($balances[$partnerCode === '' ? 'KH-'.$owner->id : $partnerCode] ?? 0) <= 0) {
                continue;
            }
            $ownerOf[$owner->id] = $owner->id;
            foreach ($owner->teamMembers as $member) {
                $ownerOf[$member->id] = $owner->id;
            }
        }

        if ($ownerOf === []) {
            return collect();
        }

        return Order::query()
            ->whereIn('user_id', array_keys($ownerOf))
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->where('payment_confirmed', false)
            ->select('id', 'code', 'total_amount', 'status', 'created_at', 'user_id')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy(fn (Order $o) => $ownerOf[$o->user_id]);
    }

    /**
     * Xác định khoảng thời gian lọc theo ngày, tháng, năm hoặc tùy chọn.
     */
    private function resolveDateRange(Request $request): array
    {
        $tz = 'Asia/Ho_Chi_Minh';
        $now = Carbon::now($tz);
        $range = (string) $request->input('range', 'daily');

        if ($range === 'monthly') {
            $monthParam = $request->input('month');
            if ($monthParam && preg_match('/^\d{4}-\d{2}$/', $monthParam)) {
                $target = Carbon::createFromFormat('Y-m', $monthParam, $tz);
            } else {
                $target = $now->copy();
            }
            $start = $target->copy()->startOfMonth();
            $end = $target->copy()->endOfMonth();
            $label = 'Tháng '.$target->format('m/Y');

            return [$start, $end, ['label' => $label, 'month' => $target->format('Y-m')]];
        }

        if ($range === 'year') {
            $yearParam = $request->input('year');
            $year = $yearParam ? (int) $yearParam : $now->year;
            $start = Carbon::createFromDate($year, 1, 1, $tz)->startOfDay();
            $end = Carbon::createFromDate($year, 12, 31, $tz)->endOfDay();
            $label = 'Năm '.$year;

            return [$start, $end, ['label' => $label, 'year' => $year]];
        }

        if ($range === 'custom') {
            $startDateParam = $request->input('start_date');
            $endDateParam = $request->input('end_date');
            $start = $startDateParam ? Carbon::parse($startDateParam, $tz)->startOfDay() : $now->copy()->subDays(7)->startOfDay();
            $end = $endDateParam ? Carbon::parse($endDateParam, $tz)->endOfDay() : $now->copy()->endOfDay();
            $label = 'Từ '.$start->format('d/m/Y').' đến '.$end->format('d/m/Y');

            return [$start, $end, ['label' => $label]];
        }

        // Mặc định: daily (ngày hôm nay hoặc ngày được chọn)
        $dateParam = $request->input('date');
        if ($dateParam && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam)) {
            $target = Carbon::parse($dateParam, $tz);
        } else {
            $target = $now->copy();
        }
        $start = $target->copy()->startOfDay();
        $end = $target->copy()->endOfDay();
        $label = 'Ngày '.$target->format('d/m/Y');

        return [$start, $end, ['label' => $label, 'date' => $target->format('Y-m-d')]];
    }

    /**
     * MỤC 1: 💰 KHÁCH THANH TOÁN (Mở mặc định)
     * Yêu cầu cập nhật:
     * - Chỉ hiển thị khách phải thanh toán trước mới được in (payment_before_production = 1 hoặc payment_required_before_production = 1)
     * - VÀ khách 20% (price_adjustment > 0)
     * - CHỈ HIỂN THỊ KHI CÓ PHÁT SINH ĐƠN trong kỳ.
     */
    private function getPayingCustomersSection(Carbon $startDate, Carbon $endDate, ?array $accountantBalances = null): array
    {
        if ($accountantBalances === null) {
            $accountantBalances = $this->fetchAccountantBalancesMap();
        }

        // 1. Lấy danh sách ID khách có đơn phát sinh trong kỳ
        $todayCustomerIds = Order::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->distinct()
            ->pluck('user_id')
            ->filter()
            ->all();

        if (empty($todayCustomerIds)) {
            return ['count' => 0, 'total_due_sum' => 0, 'items' => []];
        }

        $users = User::query()
            ->whereIn('id', $todayCustomerIds)
            ->with('parentAccount:id,customer_code,debt_limit,allow_debt')
            ->select('id', 'name', 'shop_name', 'phone', 'email', 'payment_before_production', 'price_adjustment', 'allow_debt', 'debt_limit', 'customer_code', 'parent_user_id')
            ->get()
            ->keyBy('id');

        // 2. Lấy tất cả đơn phát sinh hôm nay của các khách này
        $todayOrders = Order::query()
            ->whereIn('user_id', $todayCustomerIds)
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->select('id', 'code', 'user_id', 'total_amount', 'status', 'payment_confirmed', 'payment_required_before_production', 'created_at')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('user_id');

        // 3. Lấy tất cả đơn cũ chưa thanh toán (tạo trước $startDate)
        $oldUnpaidOrders = Order::query()
            ->whereIn('user_id', $todayCustomerIds)
            ->where('created_at', '<', $startDate)
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->where('payment_confirmed', false)
            ->select('id', 'code', 'user_id', 'total_amount', 'status', 'created_at')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('user_id');

        $items = [];
        $totalDueSum = 0;

        foreach ($todayCustomerIds as $userId) {
            $user = $users[$userId] ?? null;
            if (! $user) {
                continue;
            }

            $userTodayOrders = $todayOrders[$userId] ?? collect();
            if ($userTodayOrders->isEmpty()) {
                continue; // Chỉ hiển thị khi có phát sinh đơn
            }

            $userOldUnpaid = $oldUnpaidOrders[$userId] ?? collect();

            $isPayBefore = (bool) $user->payment_before_production
                || $userTodayOrders->contains(fn ($o) => (bool) $o->payment_required_before_production);

            $hasPriceAdj = (float) $user->price_adjustment > 0;

            // CHỈ HIỂN THỊ KHÁCH PHẢI THANH TOÁN TRƯỚC VÀ KHÁCH 20%
            if (! $isPayBefore && ! $hasPriceAdj) {
                continue;
            }

            // Đồng bộ công nợ thực tế TK 131 từ Kế toán
            $owner = $user->parentAccount ?: $user;
            $partnerCode = trim((string) $owner->customer_code);
            if ($partnerCode === '') {
                $partnerCode = 'KH-'.$owner->id;
            }

            if ($accountantBalances !== null) {
                $hasBalance = array_key_exists($partnerCode, $accountantBalances);
                $realDebt = $hasBalance ? (int) $accountantBalances[$partnerCode] : 0;
                $oldUnpaidAmount = max(0, $realDebt);

                if ($oldUnpaidAmount <= 0) {
                    $oldUnpaidCount = 0;
                    $matchedOldOrders = collect();
                } else {
                    // Áp dụng thuật toán FIFO: khớp lùi các đơn cũ chưa thanh toán tương ứng với số nợ Kế toán
                    $accumulated = 0;
                    $matchedOldOrders = collect();
                    foreach ($userOldUnpaid as $order) {
                        if ($accumulated >= $oldUnpaidAmount) {
                            break;
                        }
                        $matchedOldOrders->push($order);
                        $accumulated += (int) $order->total_amount;
                    }
                    $oldUnpaidCount = $matchedOldOrders->isNotEmpty() ? $matchedOldOrders->count() : 1;
                }
            } else {
                // Fallback nếu không kết nối được Kế toán
                $oldUnpaidAmount = (int) $userOldUnpaid->sum('total_amount');
                $oldUnpaidCount = $userOldUnpaid->count();
                $matchedOldOrders = $userOldUnpaid;
            }

            $types = [];
            if ($isPayBefore) {
                $types[] = 'Thanh toán trước mới in';
            }
            if ($hasPriceAdj) {
                $types[] = '+'.(float) $user->price_adjustment.'%';
            }
            if ($oldUnpaidCount > 0) {
                $types[] = 'Còn nợ '.$oldUnpaidCount.' đơn cũ';
            }

            $todayAmount = (int) $userTodayOrders->sum('total_amount');
            $totalDue = $todayAmount + $oldUnpaidAmount;
            $totalDueSum += $totalDue;

            // Trạng thái thanh toán hôm nay
            $todayPaidOrders = $userTodayOrders->where('payment_confirmed', 1)->count();
            $paymentStatusLabel = 'Chưa thanh toán';
            if ($todayPaidOrders === $userTodayOrders->count() && $userTodayOrders->count() > 0) {
                $paymentStatusLabel = 'Đã thanh toán đủ';
            } elseif ($todayPaidOrders > 0) {
                $paymentStatusLabel = 'Thanh toán 1 phần ('.$todayPaidOrders.'/'.$userTodayOrders->count().' đơn)';
            }

            $items[] = [
                'user_id' => $user->id,
                'name' => $user->name,
                'shop_name' => $user->shop_name ?: $user->name,
                'phone' => $user->phone ?: 'Chưa có SĐT',
                'email' => $user->email,
                'customer_type_label' => implode(' | ', $types),
                'is_pay_before' => $isPayBefore,
                'price_adjustment' => (float) $user->price_adjustment,
                'today_orders_count' => $userTodayOrders->count(),
                'today_amount' => $todayAmount,
                'old_unpaid_count' => $oldUnpaidCount,
                'old_unpaid_amount' => $oldUnpaidAmount,
                'total_due' => $totalDue,
                'payment_status_label' => $paymentStatusLabel,
                'today_orders' => $userTodayOrders->map(fn ($o) => [
                    'id' => $o->id,
                    'code' => $o->code,
                    'total_amount' => (int) $o->total_amount,
                    'status' => $o->status,
                    'payment_confirmed' => (bool) $o->payment_confirmed,
                    'created_at' => $o->created_at ? $o->created_at->format('H:i d/m') : '',
                ])->values()->all(),
                'old_orders' => $matchedOldOrders->take(5)->map(fn ($o) => [
                    'id' => $o->id,
                    'code' => $o->code,
                    'total_amount' => (int) $o->total_amount,
                    'status' => $o->status,
                    'created_at' => $o->created_at ? $o->created_at->format('d/m/Y') : '',
                ])->values()->all(),
            ];
        }

        usort($items, fn ($a, $b) => $b['total_due'] <=> $a['total_due']);

        return [
            'count' => count($items),
            'total_due_sum' => $totalDueSum,
            'items' => $items,
        ];
    }

    /**
     * MỤC 2: 💳 ĐẾN HẠN 5TR / 10TR
     */
    /**
     * Đồng bộ bảng số dư công nợ thực tế (TK 131) từ hệ thống Kế toán (accountant).
     *
     * @return array<string, int>|null
     */
    private function fetchAccountantBalancesMap(): ?array
    {
        try {
            $token = trim((string) config('services.accountant_sync.token', env('ACCOUNTANT_SYNC_TOKEN')));
            if ($token === '') {
                return null;
            }

            $url = config('brand.accountant_url').'/api/partner-statement?partner_code=*&date_from=2026-01-01&date_to='.date('Y-m-d');
            $response = Http::withHeaders([
                'Accept' => 'application/json',
                'X-WORKSHOP-TOKEN' => $token,
            ])
                ->timeout(5)
                ->get($url);

            if ($response->successful()) {
                $balances = $response->json('result.balances');
                if (is_array($balances)) {
                    $map = [];
                    foreach ($balances as $code => $val) {
                        if (is_numeric($val)) {
                            $map[(string) $code] = (int) round((float) $val);
                        }
                    }

                    return $map;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[DailyReport] Không lấy được số dư công nợ từ accountant: '.$e->getMessage());
        }

        return null;
    }

    private function getDebtLimitSection(?array $accountantBalances = null): array
    {
        $customers = User::query()
            ->where('allow_debt', 1)
            ->where('debt_limit', '>=', 5000000)
            ->with('teamMembers:id,parent_user_id')
            ->select('id', 'name', 'shop_name', 'phone', 'email', 'customer_code', 'debt_limit', 'allow_debt')
            ->get();

        if ($accountantBalances === null) {
            $accountantBalances = $this->fetchAccountantBalancesMap();
        }

        if ($accountantBalances === null) {
            return [
                'total_due_count' => 0,
                'count_5m' => 0,
                'count_10m' => 0,
                'group_5m' => [],
                'group_10m' => [],
            ];
        }

        $group5m = [];
        $group10m = [];

        $unpaidOrdersByOwner = $this->unpaidOrdersByOwner($customers, $accountantBalances);

        foreach ($customers as $c) {
            $teamIds = $c->teamMembers->pluck('id')->all();
            $allShopIds = array_merge([$c->id], $teamIds);

            $allOrdersDesc = $unpaidOrdersByOwner[$c->id] ?? collect();

            $partnerCode = trim((string) $c->customer_code);
            if ($partnerCode === '') {
                $partnerCode = 'KH-'.$c->id;
            }

            if (! array_key_exists($partnerCode, $accountantBalances)) {
                continue;
            }
            $currentDebt = (int) $accountantBalances[$partnerCode];

            $limit = (int) $c->debt_limit;

            if ($currentDebt <= 0) {
                continue;
            }

            // Xác định các đơn nợ liên quan theo nguyên tắc FIFO (đơn cũ đã được thanh toán trước,
            // số dư nợ hiện tại thuộc về các đơn mới nhất tính từ hiện tại lùi về trước).
            $unpaidOrders = collect();
            $accumulated = 0;
            foreach ($allOrdersDesc as $order) {
                if ($accumulated >= $currentDebt) {
                    break;
                }
                $unpaidOrders->prepend($order);
                $accumulated += (int) $order->total_amount;
            }

            $isOverLimit = $currentDebt >= $limit;
            $isNearLimit = $currentDebt >= ($limit * 0.8);

            $severity = 'normal';
            $severityLabel = 'Đang có nợ';
            if ($isOverLimit) {
                $severity = 'danger';
                $severityLabel = 'VƯỢT HẠN MỨC (Thanh toán ngay)';
            } elseif ($isNearLimit) {
                $severity = 'warning';
                $severityLabel = 'Chạm ngưỡng 80% (Cần thanh toán)';
            }

            $oldestDate = $unpaidOrders->first()?->created_at;

            $item = [
                'user_id' => $c->id,
                'name' => $c->name,
                'shop_name' => $c->shop_name ?: $c->name,
                'phone' => $c->phone ?: 'Chưa có SĐT',
                'email' => $c->email,
                'debt_limit' => $limit,
                'current_debt' => $currentDebt,
                'over_amount' => max(0, $currentDebt - $limit),
                'percent_used' => round(($currentDebt / $limit) * 100, 1),
                'unpaid_orders_count' => $unpaidOrders->count(),
                'oldest_order_date' => $oldestDate ? $oldestDate->format('d/m/Y') : '',
                'days_outstanding' => $oldestDate ? (int) floor($oldestDate->diffInDays(now())) : 0,
                'severity' => $severity,
                'severity_label' => $severityLabel,
                'unpaid_orders' => $unpaidOrders->take(10)->map(fn ($o) => [
                    'id' => $o->id,
                    'code' => $o->code,
                    'total_amount' => (int) $o->total_amount,
                    'status' => $o->status,
                    'created_at' => $o->created_at ? $o->created_at->format('d/m/Y') : '',
                ])->values()->all(),
            ];

            if ($limit < 8000000) {
                $item['group'] = '5TR';
                $group5m[] = $item;
            } else {
                $item['group'] = '10TR';
                $group10m[] = $item;
            }
        }

        $sorter = function ($a, $b) {
            $order = ['danger' => 0, 'warning' => 1, 'normal' => 2];
            $cmp = ($order[$a['severity']] ?? 3) <=> ($order[$b['severity']] ?? 3);

            return $cmp !== 0 ? $cmp : ($b['current_debt'] <=> $a['current_debt']);
        };

        usort($group5m, $sorter);
        usort($group10m, $sorter);

        $due5m = array_filter($group5m, fn ($i) => $i['severity'] !== 'normal');
        $due10m = array_filter($group10m, fn ($i) => $i['severity'] !== 'normal');

        return [
            'total_due_count' => count($due5m) + count($due10m),
            'count_5m' => count($due5m),
            'count_10m' => count($due10m),
            'group_5m' => array_values($group5m),
            'group_10m' => array_values($group10m),
        ];
    }

    /**
     * MỤC 3: 🧾 ĐƠN IN-HOUSE
     */
    private function getInhouseOrdersSection(Carbon $startDate, Carbon $endDate): array
    {
        $inhouseUserId = User::inhouseUserId();
        $orders = Order::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where(function ($q) use ($inhouseUserId) {
                // No configured account and no names = no in-house orders (never "match everything").
                $q->whereRaw('1 = 0');
                if ($inhouseUserId !== null) {
                    $q->orWhere('user_id', $inhouseUserId);
                }
                // Empty names would turn LIKE '%%' into "match everything".
                if ((string) config('brand.inhouse_partner_name') !== '') {
                    $q->orWhere('shop_name', 'LIKE', '%'.config('brand.inhouse_partner_name').'%')
                        ->orWhere('customer_name', 'LIKE', '%'.config('brand.inhouse_partner_name').'%');
                }
                if ((string) config('company.legal_name') !== '') {
                    $q->orWhere('customer_name', 'LIKE', '%'.config('company.legal_name').'%');
                }
            })
            ->with(['items:id,order_id,product_name,width_cm,height_cm,quantity,line_total'])
            ->orderByDesc('created_at')
            ->get();

        $items = $orders->map(function ($o) {
            $itemsSummary = $o->items->map(function ($item) {
                $dim = ($item->width_cm && $item->height_cm) ? " {$item->width_cm}x{$item->height_cm}" : '';

                return $item->product_name.$dim.' (x'.$item->quantity.')';
            })->implode(', ');

            return [
                'id' => $o->id,
                'code' => $o->code,
                'couple_name' => $o->couple_name,
                'customer_name' => $o->customer_name ?: config('brand.inhouse_partner_name'),
                'shop_name' => $o->shop_name ?: config('brand.inhouse_partner_name'),
                'created_at' => $o->created_at ? $o->created_at->format('H:i d/m/Y') : '',
                'items_count' => $o->items->count(),
                'items_summary' => $itemsSummary ?: 'Đơn không có chi tiết sản phẩm',
                'total_amount' => (int) $o->total_amount,
                // Derived for the admin app, which still reads this key (ADM-11); drop once it reads `payment_confirmed`.
                'payment_status' => $o->payment_confirmed ? 'paid' : 'unpaid',
                'payment_confirmed' => (bool) $o->payment_confirmed,
                'status' => $o->status,
            ];
        })->values()->all();

        return [
            'summary' => [
                'total_orders' => $orders->count(),
                'total_amount' => (int) $orders->sum('total_amount'),
            ],
            'items' => $items,
        ];
    }

    /**
     * MỤC 6: 📸 ĐƠN HÀNG MẪU
     * Lọc các đơn của khách có từ khóa mẫu (in mẫu, ảnh mẫu, mẫu...) tại 4 vị trí:
     * 1. orders.notes (Ghi chú đơn hàng)
     * 2. orders.delivery_notes (Ghi chú giao hàng)
     * 3. orders.couple_name (Tên thư mục gốc / Tên cô dâu chú rể)
     * 4. order_items.notes (Tên thư mục con sản phẩm / Ghi chú mục sản phẩm)
     */
    private function getSampleOrdersSection(Carbon $startDate, Carbon $endDate): array
    {
        $mau = "m\u{1eab}u"; // "mẫu" UTF-8
        $candidates = Order::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where(function ($q) use ($mau) {
                // whereLike = ILIKE on Postgres (case-insensitive, accent-sensitive). couple_name is a
                // case/accent-insensitive column, where Postgres refuses ILIKE, so it gets plain LIKE.
                $q->whereLike('notes', "%{$mau}%")
                    ->orWhereLike('notes', '%mau%')
                    ->orWhereLike('delivery_notes', "%{$mau}%")
                    ->orWhereLike('delivery_notes', '%mau%')
                    ->orWhere('couple_name', 'like', "%{$mau}%")
                    ->orWhere('couple_name', 'like', '%mau%')
                    ->orWhereHas('items', function ($iq) use ($mau) {
                        $iq->whereLike('notes', "%{$mau}%")
                            ->orWhereLike('notes', '%mau%');
                    });
            })
            ->with(['user:id,name,shop_name,phone', 'items:id,order_id,product_name,width_cm,height_cm,quantity,line_total,notes'])
            ->orderByDesc('created_at')
            ->get();

        $orders = $candidates->filter(fn (Order $o): bool => $o->extractSampleMatchedNotes() !== [])->values();

        $items = $orders->map(function (Order $o) {
            $itemsSummary = $o->items->map(function ($item) {
                $dim = ($item->width_cm && $item->height_cm) ? " {$item->width_cm}x{$item->height_cm}" : '';

                return $item->product_name.$dim.' (x'.$item->quantity.')';
            })->implode(', ');

            $matchedNotes = $o->extractSampleMatchedNotes();

            return [
                'id' => $o->id,
                'code' => $o->code,
                'customer_name' => $o->customer_name ?: ($o->user?->name ?? 'Khách hàng'),
                'shop_name' => $o->shop_name ?: ($o->user?->shop_name ?? ''),
                'phone' => $o->customer_phone ?: ($o->user?->phone ?? ''),
                'created_at' => $o->created_at ? $o->created_at->format('H:i d/m/Y') : '',
                'items_count' => $o->items->count(),
                'items_summary' => $itemsSummary ?: 'Đơn không có chi tiết sản phẩm',
                'total_amount' => (int) $o->total_amount,
                // Derived for the admin app, which still reads this key (ADM-11); drop once it reads `payment_confirmed`.
                'payment_status' => $o->payment_confirmed ? 'paid' : 'unpaid',
                'payment_confirmed' => (bool) $o->payment_confirmed,
                'status' => $o->status,
                'matched_note' => ! empty($matchedNotes) ? implode(' | ', $matchedNotes) : ($o->notes ?: $o->delivery_notes ?: $o->couple_name ?: 'Đơn có ghi chú mẫu'),
                'notes' => $o->notes,
                'delivery_notes' => $o->delivery_notes,
            ];
        })->values()->all();

        return [
            'summary' => [
                'total_orders' => $orders->count(),
                'total_amount' => (int) $orders->sum('total_amount'),
            ],
            'items' => $items,
        ];
    }

    /**
     * MỤC 4 (MỚI): ⏳ KHÁCH IN TRONG 7 NGÀY
     * Lấy danh sách khách hàng trong danh sách khách hàng admin mà 7 ngày trở lại không phát sinh đơn hàng nào tính từ thời điểm hiện tại.
     * Quy tắc: Tự động gom theo cụm Studio/Khách hàng (Tài khoản Chủ và các tài khoản nhân viên trực thuộc qua parent_user_id).
     * Nếu bất kỳ ai trong Studio gửi đơn trong 7 ngày -> Studio đang hoạt động, không đưa vào danh sách cảnh báo.
     * Hiển thị: Khách hàng, SĐT, đơn cuối ngày bao nhiêu, mã đơn cuối, giá trị đơn cuối, số ngày dừng in.
     */
    private function getInactive7DaysCustomersSection(?array $accountantBalances = null): array
    {
        $sevenDaysAgo = now()->subDays(7);

        // 1. Lấy danh sách ID user đã đặt đơn trong 7 ngày gần nhất
        $recentOrderUserIds = Order::query()
            ->where('created_at', '>=', $sevenDaysAgo)
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->distinct()
            ->pluck('user_id')
            ->filter()
            ->all();

        // 2. Lấy parent_user_id của các subaccount đã đặt đơn trong 7 ngày
        $activeSubaccountOwnerIds = User::query()
            ->whereIn('id', $recentOrderUserIds)
            ->whereNotNull('parent_user_id')
            ->pluck('parent_user_id')
            ->all();

        // Tất cả ID tài khoản chủ / studio đang hoạt động trong 7 ngày (tự đặt hoặc nhân viên đặt)
        $allActiveOwnerIds = array_unique(array_merge($recentOrderUserIds, $activeSubaccountOwnerIds));

        // 3. Lấy tất cả khách hàng trong danh sách admin (is_staff = user)
        // Chỉ lấy tài khoản chủ (parent_user_id IS NULL) đại diện cho Studio/Cửa hàng
        $customers = User::query()
            ->where('is_staff', User::IS_USER)
            ->where('status', '!=', 'banned')
            ->whereNull('parent_user_id')
            ->whereNotIn('id', $allActiveOwnerIds)
            ->with('teamMembers:id,parent_user_id')
            ->select('id', 'name', 'shop_name', 'phone', 'email', 'customer_code', 'allow_debt', 'debt_limit')
            ->get();

        // Đơn cuối của MỖI tài khoản trong một truy vấn (thay cho một `first()` mỗi khách).
        $lastOrderByUser = $this->latestOrderPerUser($customers->flatMap(
            fn (User $c) => array_merge([$c->id], $c->teamMembers->pluck('id')->all())
        )->all());

        $items = [];
        foreach ($customers as $c) {
            // Tập hợp ID gồm tài khoản chủ và các tài khoản nhân viên (subaccounts)
            $teamIds = $c->teamMembers->pluck('id')->all();
            $allShopIds = array_merge([$c->id], $teamIds);

            // Đơn hàng cuối cùng thực tế của cả studio (kể cả do thợ/nhân viên nào đặt)
            $lastOrder = collect($allShopIds)
                ->map(fn ($id) => $lastOrderByUser[$id] ?? null)
                ->filter()
                ->sortByDesc('created_at')
                ->first();

            $partnerCode = trim((string) $c->customer_code);
            if ($partnerCode === '') {
                $partnerCode = 'KH-'.$c->id;
            }
            $unpaidDebt = $accountantBalances !== null && array_key_exists($partnerCode, $accountantBalances)
                ? (int) $accountantBalances[$partnerCode]
                : null;

            $lastOrderAt = $lastOrder?->created_at;
            $daysSinceLast = $lastOrderAt ? (int) floor($lastOrderAt->diffInDays(now())) : null;

            $items[] = [
                'user_id' => $c->id,
                'name' => $c->name,
                'shop_name' => $c->shop_name ?: $c->name,
                'phone' => $c->phone ?: 'Chưa có SĐT',
                'email' => $c->email,
                'last_order_id' => $lastOrder?->id,
                'last_order_code' => $lastOrder?->code ?? null,
                'last_order_at' => $lastOrderAt ? $lastOrderAt->format('d/m/Y H:i') : 'Chưa từng gửi đơn',
                'last_order_date_only' => $lastOrderAt ? $lastOrderAt->format('d/m/Y') : 'Chưa có',
                'last_order_amount' => (int) ($lastOrder?->total_amount ?? 0),
                'days_since_last_order' => $daysSinceLast,
                'unpaid_debt' => $unpaidDebt,
            ];
        }

        // Sắp xếp: Khách từng có đơn và ngày dừng gửi đơn gần 7 ngày nhất lên đầu để kế toán/CSKH tiện liên hệ
        usort($items, function ($a, $b) {
            if ($a['days_since_last_order'] === null && $b['days_since_last_order'] === null) {
                return 0;
            }
            if ($a['days_since_last_order'] === null) {
                return 1;
            }
            if ($b['days_since_last_order'] === null) {
                return -1;
            }

            return $a['days_since_last_order'] <=> $b['days_since_last_order'];
        });

        return [
            'count' => count($items),
            'items' => $items,
        ];
    }

    /**
     * MỤC 5: ⚠️ CÔNG NỢ CẦN XỬ LÝ (Mục X)
     * Đồng bộ số dư công nợ thực tế (TK 131) từ hệ thống Kế toán (accountant).
     */
    private function getActionableDebtsSection(Carbon $startDate, Carbon $endDate, ?array $accountantBalances = null): array
    {
        if ($accountantBalances === null) {
            $accountantBalances = $this->fetchAccountantBalancesMap();
        }

        if ($accountantBalances === null) {
            return [
                'count' => 0,
                'total_debt' => null,
                'items' => [],
            ];
        }

        $actionable = [];
        $totalDebtSum = 0;

        $customers = User::query()
            ->where('is_staff', User::IS_USER)
            ->where('status', '!=', 'banned')
            ->whereNull('parent_user_id')
            ->with('teamMembers:id,parent_user_id')
            ->select('id', 'name', 'shop_name', 'phone', 'email', 'customer_code', 'debt_limit', 'allow_debt')
            ->get();

        // Accounts with any non-cancelled order (paid or not) in the period, in one query.
        $orderedInRange = Order::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->distinct()
            ->pluck('user_id')
            ->flip();

        $unpaidOrdersByOwner = $this->unpaidOrdersByOwner($customers, $accountantBalances);

        foreach ($customers as $c) {
            $partnerCode = trim((string) $c->customer_code);
            if ($partnerCode === '') {
                $partnerCode = 'KH-'.$c->id;
            }

            if (! array_key_exists($partnerCode, $accountantBalances)) {
                continue;
            }
            $totalDebt = (int) $accountantBalances[$partnerCode];
            if ($totalDebt <= 0) {
                continue;
            }

            $teamIds = $c->teamMembers->pluck('id')->all();
            $allShopIds = array_merge([$c->id], $teamIds);

            $allOrdersDesc = $unpaidOrdersByOwner[$c->id] ?? collect();

            // Tính số đơn nợ & ngày nợ cũ nhất theo nguyên tắc FIFO dựa trên số dư thực tế bên Kế toán
            $unpaidOrders = collect();
            $accumulated = 0;
            foreach ($allOrdersDesc as $order) {
                if ($accumulated >= $totalDebt) {
                    break;
                }
                $unpaidOrders->prepend($order);
                $accumulated += (int) $order->total_amount;
            }

            $oldestDate = $unpaidOrders->first()?->created_at;
            $daysOld = $oldestDate ? (int) floor($oldestDate->diffInDays(now())) : 0;
            $limit = (int) $c->debt_limit;
            $allowDebt = (bool) $c->allow_debt;

            $reasons = [];

            if ($allowDebt && $limit > 0 && $totalDebt > $limit) {
                $reasons[] = 'Vượt hạn mức nợ (Hạn mức '.number_format($limit).'đ)';
            }

            if (! $allowDebt && $totalDebt > 0) {
                $reasons[] = 'Chính sách KHÔNG cho nợ nhưng còn dư nợ';
            }

            if ($daysOld >= 30) {
                $reasons[] = 'Nợ lâu ngày ('.$daysOld.' ngày chưa thanh toán)';
            }

            $hasTodayOrder = $allOrdersDesc->contains(
                fn ($o) => $o->created_at && $o->created_at->between($startDate, $endDate)
            );
            if (! $hasTodayOrder) {
                $hasTodayOrder = collect($allShopIds)->contains(fn ($id) => $orderedInRange->has($id));
            }

            if ($hasTodayOrder && $totalDebt > 0 && empty($reasons)) {
                $reasons[] = 'Có đơn mới hôm nay nhưng còn nợ cũ';
            }

            if (! empty($reasons)) {
                $totalDebtSum += $totalDebt;
                $actionable[] = [
                    'user_id' => $c->id,
                    'name' => $c->name,
                    'shop_name' => $c->shop_name ?: $c->name,
                    'phone' => $c->phone ?: 'Chưa có SĐT',
                    'email' => $c->email,
                    'total_debt' => $totalDebt,
                    'debt_limit' => $limit,
                    'allow_debt' => $allowDebt,
                    'unpaid_orders_count' => $unpaidOrders->count(),
                    'days_outstanding' => $daysOld,
                    'oldest_order_date' => $oldestDate ? $oldestDate->format('d/m/Y') : 'Dư nợ TK 131',
                    'reasons' => $reasons,
                ];
            }
        }

        usort($actionable, fn ($a, $b) => $b['total_debt'] <=> $a['total_debt']);

        return [
            'count' => count($actionable),
            'total_debt' => $totalDebtSum,
            'items' => $actionable,
        ];
    }

    /**
     * BÁO CÁO XI: 🚚 ĐÃ GIAO – CHƯA THANH TOÁN
     * Đồng bộ số dư công nợ thực tế (TK 131) từ Kế toán: Loại bỏ các đơn của khách đã tất toán nợ (TK 131 <= 0).
     */
    private function getDeliveredUnpaidSection(?array $accountantBalances = null): array
    {
        if ($accountantBalances === null) {
            $accountantBalances = $this->fetchAccountantBalancesMap();
        }

        $orders = Order::query()
            ->where('status', 'delivered')
            ->where('payment_confirmed', false)
            ->with(['user:id,name,shop_name,phone,customer_code,parent_user_id', 'user.parentAccount:id,customer_code'])
            ->orderByRaw('delivered_at IS NULL')->orderByDesc('delivered_at')
            ->get();

        $groupToday = [];
        $group1_3 = [];
        $group4_7 = [];
        $groupOver7 = [];

        foreach ($orders as $o) {
            // Kiểm tra số dư công nợ TK 131 của khách
            if ($accountantBalances !== null) {
                $user = $o->user;
                $owner = $user?->parentAccount ?? $user;
                $partnerCode = trim((string) ($owner?->customer_code ?? ''));
                if ($partnerCode === '' && $owner) {
                    $partnerCode = 'KH-'.$owner->id;
                }
                if ($partnerCode !== '' && array_key_exists($partnerCode, $accountantBalances)) {
                    $bal = (int) $accountantBalances[$partnerCode];
                    if ($bal <= 0) {
                        continue; // Khách đã tất toán nợ bên Kế toán, bỏ qua không báo nợ
                    }
                }
            }

            $deliveredAt = $o->delivered_at ?: $o->updated_at;
            $daysDiff = $deliveredAt ? (int) floor($deliveredAt->diffInDays(now())) : 0;
            $amount = (int) $o->total_amount;
            $paid = (int) ($o->payment_amount ?: 0);
            $remaining = max(0, $amount - $paid);

            $item = [
                'id' => $o->id,
                'code' => $o->code,
                'customer_name' => $o->customer_name ?: ($o->user?->name ?? 'Khách'),
                'shop_name' => $o->shop_name ?: ($o->user?->shop_name ?? ''),
                'phone' => $o->customer_phone ?: ($o->user?->phone ?? ''),
                'delivered_at' => $deliveredAt ? $deliveredAt->format('H:i d/m/Y') : '',
                'days_since_delivery' => $daysDiff,
                'total_amount' => $amount,
                'paid_amount' => $paid,
                'remaining_amount' => $remaining,
            ];

            if ($daysDiff <= 0) {
                $groupToday[] = $item;
            } elseif ($daysDiff <= 3) {
                $group1_3[] = $item;
            } elseif ($daysDiff <= 7) {
                $group4_7[] = $item;
            } else {
                $groupOver7[] = $item;
            }
        }

        $allDeliveredItems = array_merge($groupToday, $group1_3, $group4_7, $groupOver7);
        $totalCount = count($allDeliveredItems);
        $totalRemaining = (int) array_sum(array_column($allDeliveredItems, 'remaining_amount'));

        return [
            'summary' => [
                'total_count' => $totalCount,
                'total_remaining' => $totalRemaining,
                'today_count' => count($groupToday),
                'days_1_3_count' => count($group1_3),
                'days_4_7_count' => count($group4_7),
                'over_7_days_count' => count($groupOver7),
            ],
            'today' => $groupToday,
            'days_1_3' => $group1_3,
            'days_4_7' => $group4_7,
            'over_7_days' => $groupOver7,
        ];
    }

    /**
     * BÁO CÁO XII: 🔎 ĐỐI SOÁT NGÀY (GIỮ NGUYÊN)
     */
    private function getReconciliationSection(Carbon $startDate, Carbon $endDate): array
    {
        $orders = Order::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->with(['user:id,name,shop_name'])
            ->get();

        $totalOrderAmount = (int) $orders->sum('total_amount');
        $totalPaidAmount = 0;
        foreach ($orders as $o) {
            if ($o->payment_confirmed) {
                $totalPaidAmount += (int) ($o->payment_amount ?: $o->total_amount);
            }
        }

        $totalRemainingAmount = max(0, $totalOrderAmount - $totalPaidAmount);
        $discrepancy = 0;

        $anomalies = [];
        foreach ($orders as $o) {
            if ($o->payment_confirmed && $o->payment_amount !== null && (int) $o->payment_amount !== (int) $o->total_amount) {
                $diff = (int) $o->total_amount - (int) $o->payment_amount;
                $anomalies[] = [
                    'id' => $o->id,
                    'code' => $o->code,
                    'customer_name' => $o->customer_name ?: ($o->user?->name ?? 'Khách'),
                    'total_amount' => (int) $o->total_amount,
                    'payment_amount' => (int) $o->payment_amount,
                    'diff' => $diff,
                    'reason' => 'Đã xác nhận thu '.number_format($o->payment_amount).'đ nhưng giá trị đơn là '.number_format($o->total_amount).'đ',
                ];
            }
        }

        return [
            'summary' => [
                'total_order_amount' => $totalOrderAmount,
                'total_paid_amount' => $totalPaidAmount,
                'total_remaining_amount' => $totalRemainingAmount,
                'discrepancy' => $discrepancy,
                'has_discrepancy' => count($anomalies) > 0,
                'total_orders' => $orders->count(),
            ],
            'anomalies' => $anomalies,
        ];
    }

    /**
     * BÁO CÁO XIII: ❌ ĐƠN HỦY / HOÀN TIỀN (GIỮ NGUYÊN)
     */
    private function getCancellationsAndRefundsSection(Carbon $startDate, Carbon $endDate): array
    {
        $orders = Order::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where('status', Order::STATUS_CANCELLED)
            ->with(['user:id,name,shop_name,phone', 'statusLogs' => function ($q) {
                $q->where('status', 'cancelled')->with('user:id,name');
            }])
            ->orderByDesc('created_at')
            ->get();

        $paidBeforeCancelCount = 0;
        $paidBeforeCancelValue = 0;
        $unpaidCancelCount = 0;

        $items = [];
        foreach ($orders as $o) {
            $isPaid = (bool) $o->payment_confirmed;
            $amount = (int) $o->total_amount;

            if ($isPaid) {
                $paidBeforeCancelCount++;
                $paidBeforeCancelValue += $amount;
            } else {
                $unpaidCancelCount++;
            }

            $cancelLog = $o->statusLogs->first();
            $cancelledByName = $cancelLog?->user?->name ?? 'Khách hủy hoặc Hệ thống';
            $reason = trim((string) ($o->cancel_reason ?: $o->fail_reason ?: ($cancelLog?->note ?? 'Không ghi lý do')));

            $items[] = [
                'id' => $o->id,
                'code' => $o->code,
                'customer_name' => $o->customer_name ?: ($o->user?->name ?? 'Khách'),
                'shop_name' => $o->shop_name ?: ($o->user?->shop_name ?? ''),
                'phone' => $o->customer_phone ?: ($o->user?->phone ?? ''),
                'total_amount' => $amount,
                'is_paid_before' => $isPaid,
                // Refunds are not tracked anywhere (the `refunded` payment status was never written); kept false for the admin type.
                'is_refunded' => false,
                'cancel_reason' => $reason,
                'cancelled_by' => $cancelledByName,
                'created_at' => $o->created_at ? $o->created_at->format('H:i d/m/Y') : '',
                'cancelled_at' => $o->updated_at ? $o->updated_at->format('H:i d/m/Y') : '',
            ];
        }

        return [
            'summary' => [
                'total_cancelled_orders' => $orders->count(),
                'total_cancelled_value' => (int) $orders->sum('total_amount'),
                'paid_before_cancel_count' => $paidBeforeCancelCount,
                'paid_before_cancel_value' => $paidBeforeCancelValue,
                'unpaid_cancel_count' => $unpaidCancelCount,
                'pending_refund_value' => $paidBeforeCancelValue,
            ],
            'items' => $items,
        ];
    }

    /**
     * BÁO CÁO XIV & XV: 📊 BIẾN ĐỘNG GIÁ & ĐƠN SỬA (GIỮ NGUYÊN)
     */
    private function getPriceAdjustmentsSection(Carbon $startDate, Carbon $endDate): array
    {
        $plus20Orders = Order::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->where('price_adjustment_applied', '>', 0)
            ->select('id', 'code', 'customer_name', 'shop_name', 'total_amount', 'price_adjustment_applied', 'created_at')
            ->get();

        $discountItems = OrderItem::query()
            ->whereHas('order', function ($q) use ($startDate, $endDate) {
                $q->whereBetween('created_at', [$startDate, $endDate])
                    ->where('status', '!=', Order::STATUS_CANCELLED);
            })
            ->where('discount_amount', '>', 0)
            ->with(['order:id,code,customer_name,shop_name'])
            ->get();

        $editLogs = OrderStatusLog::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->where(function ($q) {
                $q->where('status', 'item_updated_while_printing')
                    ->orWhere('note', 'LIKE', '%chênh lệch%')
                    ->orWhere('note', 'LIKE', '%Admin sửa%');
            })
            ->with(['order:id,code,customer_name,shop_name,accountant_invoiced_at,total_amount', 'user:id,name'])
            ->orderByDesc('created_at')
            ->get();

        $editLogsList = $editLogs->map(function ($log) {
            $isPostInvoice = $log->order && $log->order->accountant_invoiced_at !== null;

            return [
                'id' => $log->id,
                'order_id' => $log->order_id,
                'order_code' => $log->order?->code ?? '#',
                'customer_name' => $log->order?->customer_name ?: ($log->order?->shop_name ?? 'Khách'),
                'editor_name' => $log->user?->name ?? 'Admin',
                'note' => $log->note,
                'is_post_invoice' => $isPostInvoice,
                'total_amount' => (int) ($log->order?->total_amount ?? 0),
                'created_at' => $log->created_at ? $log->created_at->format('H:i d/m/Y') : '',
            ];
        })->values()->all();

        return [
            'summary' => [
                'plus_20_count' => $plus20Orders->count(),
                'plus_20_total_amount' => (int) $plus20Orders->sum('total_amount'),
                'discount_items_count' => $discountItems->count(),
                'discount_total_amount' => (int) $discountItems->sum('discount_amount'),
                'edit_while_printing_count' => $editLogs->count(),
                'post_invoice_edited_count' => $editLogs->filter(fn ($l) => $l->order && $l->order->accountant_invoiced_at !== null)->count(),
            ],
            'plus_20_orders' => $plus20Orders,
            'edit_logs' => $editLogsList,
        ];
    }

    /**
     * BÁO CÁO XVI: 📅 TUỔI NỢ (GIỮ NGUYÊN)
     */
    private function getDebtAgingSection(?array $accountantBalances = null): array
    {
        if ($accountantBalances === null) {
            return [
                'summary' => null,
                'customers' => [],
                'aging_detail_available' => false,
            ];
        }

        $owners = User::query()
            ->where('is_staff', User::IS_USER)
            ->where('status', '!=', 'banned')
            ->whereNull('parent_user_id')
            ->select('id', 'name', 'shop_name', 'phone', 'customer_code', 'debt_limit', 'allow_debt')
            ->get();

        $customersList = [];
        $totalDebt = 0;
        foreach ($owners as $owner) {
            $partnerCode = trim((string) $owner->customer_code);
            if ($partnerCode === '') {
                $partnerCode = 'KH-'.$owner->id;
            }
            if (! array_key_exists($partnerCode, $accountantBalances)) {
                continue;
            }

            $balance = (int) $accountantBalances[$partnerCode];
            $totalDebt += $balance;
            if ($balance === 0) {
                continue;
            }

            $customersList[] = [
                'user_id' => $owner->id,
                'name' => $owner->name,
                'shop_name' => $owner->shop_name ?: $owner->name,
                'phone' => $owner->phone ?: 'Chưa có SĐT',
                'debt_limit' => (int) $owner->debt_limit,
                'allow_debt' => (bool) $owner->allow_debt,
                'total_debt' => $balance,
                'debt_0_7' => null,
                'debt_8_30' => null,
                'debt_31_60' => null,
                'debt_over_60' => null,
                'orders_count' => null,
            ];
        }

        usort($customersList, fn ($a, $b) => $b['total_debt'] <=> $a['total_debt']);

        return [
            'summary' => [
                'total_debt' => $totalDebt,
                'aging_0_7' => null,
                'aging_8_30' => null,
                'aging_31_60' => null,
                'aging_over_60' => null,
                'total_customers' => count($customersList),
            ],
            'customers' => array_slice($customersList, 0, 50),
            'aging_detail_available' => false,
        ];
    }

    /**
     * Ô 7: 🧾 HÓA ĐƠN / NGÀY — Thống kê đơn hàng trong ngày (00h00 - 24h00)
     * và đối soát trạng thái xuất hóa đơn bán hàng bên Kế toán.
     */
    private function getDailyInvoicesSection(Carbon $startDate, Carbon $endDate): array
    {
        $orders = Order::query()
            ->whereBetween('created_at', [$startDate, $endDate])
            ->with([
                'user:id,name,shop_name,phone',
                'items:id,order_id,status,cnc_confirmed_by',
            ])
            ->orderByDesc('id')
            ->get();

        $totalCount = $orders->count();
        $invoicedCount = 0;
        $missingCount = 0;
        $items = [];

        foreach ($orders as $o) {
            $hasInvoice = ! empty($o->accountant_invoiced_at) || ! empty($o->accountant_covered_by_order_id);
            $hasSo = ! empty($o->accountant_order_id);
            $orderStatus = (string) $o->status;

            if ($hasInvoice) {
                $invoicedCount++;
                $items[] = [
                    'id' => $o->id,
                    'code' => $o->code,
                    'customer_name' => $o->user?->shop_name ?: ($o->user?->name ?: 'Khách lẻ'),
                    'customer_phone' => $o->user?->phone ?: '',
                    'status' => $orderStatus,
                    'status_label' => Order::statusLabel($orderStatus),
                    'total_amount' => (int) $o->total_amount,
                    'created_at' => $o->created_at ? $o->created_at->format('H:i d/m/Y') : '',
                    'has_invoice' => true,
                    'accountant_invoiced_at' => $o->accountant_invoiced_at ? Carbon::parse($o->accountant_invoiced_at)->format('H:i d/m/Y') : null,
                    'accountant_invoice_id' => $o->accountant_invoice_id,
                    'is_error' => false,
                    'reason_code' => 'invoiced',
                    'reason_text' => 'Đã xuất hóa đơn Kế toán',
                    'can_retry' => false,
                ];

                continue;
            }

            $missingCount++;
            $isError = false;
            $canRetry = false;
            $reasonCode = 'pending_workflow';
            $reasonText = '';

            if ($orderStatus === Order::STATUS_CANCELLED) {
                $reasonCode = 'cancelled';
                $reasonText = 'Đơn đã hủy / không hợp lệ (không xuất HĐ)';
            } elseif ($o->isAwaitingPayment()) {
                $reasonCode = 'awaiting_payment';
                $reasonText = 'Khách thanh toán trước mới in — Chưa thanh toán';
            } elseif ($o->hasReachedDelivering() || in_array($orderStatus, ['produced', 'delivering', 'delivered', 'completed'])) {
                $isError = true;
                $canRetry = true;

                $hasCompletedItems = $o->hasCompletedAllProductionItems();

                if (! $hasCompletedItems) {
                    $reasonCode = 'missing_cnc';
                    $reasonText = 'Lỗi: Đơn đã sản xuất nhưng còn sản phẩm con chưa xác nhận CNC';
                } elseif (! $hasSo) {
                    $reasonCode = 'sync_so_failed';
                    $reasonText = 'Lỗi: Chưa đồng bộ được Đơn hàng (SO) sang Kế toán';
                } else {
                    $reasonCode = 'create_invoice_failed';
                    $reasonText = 'Lỗi: Đã có SO nhưng xuất Hóa đơn (HD) sang Kế toán thất bại / bị kẹt';
                }
            } else {
                $reasonCode = 'in_production';
                $stepName = match ($orderStatus) {
                    'created' => 'Mới tạo / Chờ xử lý',
                    'printing' => 'Đang in',
                    'in_production' => 'Đang gia công sản xuất',
                    default => 'Đang xử lý ('.Order::statusLabel($orderStatus).')',
                };
                $reasonText = 'Chưa xuất HĐ do đơn đang ở bước: '.$stepName;
            }

            $items[] = [
                'id' => $o->id,
                'code' => $o->code,
                'customer_name' => $o->user?->shop_name ?: ($o->user?->name ?: 'Khách lẻ'),
                'customer_phone' => $o->user?->phone ?: '',
                'status' => $orderStatus,
                'status_label' => Order::statusLabel($orderStatus),
                'total_amount' => (int) $o->total_amount,
                'created_at' => $o->created_at ? $o->created_at->format('H:i d/m/Y') : '',
                'has_invoice' => false,
                'accountant_invoiced_at' => null,
                'accountant_invoice_id' => null,
                'is_error' => $isError,
                'reason_code' => $reasonCode,
                'reason_text' => $reasonText,
                'can_retry' => $canRetry,
            ];
        }

        $isFullyInvoiced = ($totalCount > 0 && $missingCount === 0);

        return [
            'total_count' => $totalCount,
            'invoiced_count' => $invoicedCount,
            'missing_count' => $missingCount,
            'is_fully_invoiced' => $isFullyInvoiced,
            'status_label' => $isFullyInvoiced ? 'Đủ hóa đơn' : ($missingCount > 0 ? 'Thiếu hóa đơn' : 'Không có đơn'),
            'status_color' => $isFullyInvoiced ? 'green' : ($missingCount > 0 ? 'red' : 'gray'),
            'items' => $items,
        ];
    }

    /**
     * Kích hoạt thử xuất lại Hóa đơn Kế toán 1-chạm cho đơn hàng bị kẹt/lỗi.
     */
    public function retryInvoice(Request $request, int|string $id): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->apiResponse(false, 'Chưa đăng nhập.', null, 401);
        }

        $canAccess = method_exists($user, 'canAccessAccountantDashboard')
            ? $user->canAccessAccountantDashboard()
            : ($user->isAdminOrSuperAdmin() || $user->isAccountant());

        if (! $canAccess) {
            return $this->apiResponse(false, 'Bạn không có quyền thực hiện thao tác này.', null, 403);
        }

        $order = Order::with('items')->find($id);
        if (! $order) {
            return $this->apiResponse(false, 'Không tìm thấy đơn hàng #'.$id, null, 404);
        }

        $orderStatus = (string) $order->status;
        if ($orderStatus === Order::STATUS_CANCELLED) {
            return $this->apiResponse(false, 'Đơn hàng đã hủy hoặc không hợp lệ, không thể xuất hóa đơn.', null, 422);
        }

        if (! empty($order->accountant_invoiced_at) || ! empty($order->accountant_covered_by_order_id)) {
            return $this->apiResponse(true, 'Đơn hàng đã có hóa đơn Kế toán từ trước.', [
                'order_id' => $order->id,
                'accountant_invoiced_at' => $order->accountant_invoiced_at,
                'accountant_invoice_id' => $order->accountant_invoice_id,
            ]);
        }

        $isReady = $order->hasReachedDelivering() || in_array($orderStatus, ['produced', 'delivering', 'delivered', 'completed']);
        if (! $isReady) {
            return $this->apiResponse(false, 'Đơn hàng đang ở trạng thái "'.Order::statusLabel($orderStatus).'", chưa đủ điều kiện xuất hóa đơn (Cần hoàn thành sản xuất trở đi).', null, 422);
        }

        if (method_exists($order, 'hasCompletedAllProductionItems') && ! $order->hasCompletedAllProductionItems()) {
            return $this->apiResponse(false, 'Đơn hàng còn sản phẩm con chưa xác nhận CNC. Vui lòng hoàn thành CNC trước khi xuất hóa đơn.', null, 422);
        }

        // Nếu chưa có SO (accountant_order_id), kích hoạt đồng bộ SO trước
        if (empty($order->accountant_order_id)) {
            SyncOrderToAccountantJob::dispatch($order->id);
            CreateAccountantInvoiceJob::dispatch($order->id)->delay(now()->addSeconds(5));

            return $this->apiResponse(true, 'Đã kích hoạt đồng bộ lại Đơn hàng (SO) và xếp hàng xuất Hóa đơn (HD) sang Kế toán.', [
                'order_id' => $order->id,
                'dispatched_so' => true,
                'dispatched_invoice' => true,
            ]);
        }

        // Đã có SO, kích hoạt tạo HĐ
        CreateAccountantInvoiceJob::dispatch($order->id);

        return $this->apiResponse(true, 'Đã kích hoạt xuất lại Hóa đơn bán hàng (HD) sang Kế toán.', [
            'order_id' => $order->id,
            'dispatched_so' => false,
            'dispatched_invoice' => true,
        ]);
    }
}
