<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusLog;
use App\Models\User;
use App\Support\RevenueSecurityGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class OverviewController extends Controller
{
    public function handlePost(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->apiResponse(false, 'Chưa đăng nhập.', null, 401);
        }

        $action = trim((string) $request->input('action', 'unlock'));
        if ($action === 'lock') {
            RevenueSecurityGuard::lock($request);

            return response()->json([
                'status' => true,
                'message' => 'Đã khóa bảo mật mục Doanh thu.',
            ]);
        }

        $isSuperAdmin = fn (): bool => $user->role === 'super-admin'
            || $user->roles()->pluck('name')->map(fn ($r) => strtolower(trim((string) $r)))->contains('super-admin');

        if ($action === 'setup') {
            if (! $isSuperAdmin()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Chỉ tài khoản Super-Admin mới được đặt mật khẩu Doanh thu.',
                ], 403);
            }

            $validated = $request->validate([
                'password' => ['required', 'string', 'min:'.RevenueSecurityGuard::MIN_PASSWORD_LENGTH, 'max:128', 'confirmed'],
            ]);

            if (! RevenueSecurityGuard::setInitialPassword($validated['password'], "{$user->name} (".($user->username ?: $user->email).')')) {
                return response()->json([
                    'status' => false,
                    'code' => 'REVENUE_PASSWORD_ALREADY_SET',
                    'message' => 'Mật khẩu Doanh thu đã được đặt. Dùng chức năng đổi mật khẩu.',
                ], 409);
            }

            RevenueSecurityGuard::appendLog($request, $user, 'password_changed', 'Đặt mật khẩu Doanh thu', 'Đặt mật khẩu bảo vệ Doanh thu lần đầu');
            $unlockRes = RevenueSecurityGuard::attemptUnlock($request, $validated['password'], 'Mục Doanh thu');

            return response()->json([
                'status' => true,
                'message' => 'Đã đặt mật khẩu Doanh thu.',
                'revenue_token' => $unlockRes['revenue_token'] ?? null,
                'expires_in' => $unlockRes['expires_in'] ?? null,
            ]);
        }

        if ($action === 'change_password') {
            if (! $isSuperAdmin()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Chỉ tài khoản Super-Admin mới có quyền đổi mật khẩu Doanh thu.',
                ], 403);
            }

            $currentPassword = (string) $request->input('current_password', '');
            $newPassword = trim((string) $request->input('new_password', ''));

            if (! RevenueSecurityGuard::verifyPassword($currentPassword)) {
                RevenueSecurityGuard::appendLog(
                    $request,
                    $user,
                    'unlock_failed',
                    'Đổi mật khẩu Doanh thu',
                    'Nhập sai mật khẩu hiện tại khi yêu cầu đổi mật khẩu'
                );

                return response()->json([
                    'status' => false,
                    'message' => 'Mật khẩu hiện tại không chính xác.',
                ], 403);
            }

            if (mb_strlen($newPassword) < RevenueSecurityGuard::MIN_PASSWORD_LENGTH) {
                return response()->json([
                    'status' => false,
                    'message' => 'Mật khẩu mới phải có ít nhất '.RevenueSecurityGuard::MIN_PASSWORD_LENGTH.' ký tự.',
                ], 422);
            }

            RevenueSecurityGuard::updatePassword($newPassword, "{$user->name} (".($user->username ?: $user->email).')');
            RevenueSecurityGuard::appendLog(
                $request,
                $user,
                'password_changed',
                'Đổi mật khẩu Doanh thu',
                'Đã cập nhật mật khẩu bảo vệ Doanh thu mới'
            );

            $unlockRes = RevenueSecurityGuard::attemptUnlock($request, $newPassword, 'Mục Doanh thu');

            return response()->json([
                'status' => true,
                'message' => 'Đã đổi mật khẩu bảo vệ Doanh thu thành công!',
                'revenue_token' => $unlockRes['revenue_token'] ?? null,
            ]);
        }

        $password = (string) $request->input('password', '');
        $section = trim((string) $request->input('section', 'Mục Doanh thu')) ?: 'Mục Doanh thu';
        $result = RevenueSecurityGuard::attemptUnlock($request, $password, $section);

        return response()->json($result, (int) ($result['http_code'] ?? 200));
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || ! in_array($user->role, ['super-admin', 'admin'])) {
            return $this->apiResponse(false, 'Bạn không có quyền truy cập dữ liệu Doanh thu.');
        }

        $range = (string) $request->input('range', 'daily');
        $rangeLabels = [
            'daily' => 'Doanh thu: Ngày hôm nay',
            'yesterday' => 'Doanh thu: Ngày hôm qua',
            'weekly' => 'Doanh thu: Tuần này',
            'monthly' => 'Doanh thu: Tháng này',
            'year' => 'Doanh thu: Năm nay',
            'custom' => 'Doanh thu: Tùy chỉnh',
        ];
        $sectionLabel = $rangeLabels[$range] ?? 'Doanh thu';

        if (! RevenueSecurityGuard::isUnlocked($request, $sectionLabel)) {
            return response()->json([
                'status' => false,
                'locked' => true,
                'code' => 'REVENUE_LOCKED',
                'password_set' => RevenueSecurityGuard::isConfigured(),
                'message' => 'Vui lòng nhập mật khẩu bảo mật để xem mục Doanh thu.',
            ], 403);
        }

        try {
            $range = (string) $request->input('range', 'daily');
            $startDateParam = $request->input('start_date');
            $endDateParam = $request->input('end_date');

            [$startDate, $endDate] = $this->resolveDateRange(
                $range,
                $startDateParam,
                $endDateParam
            );

            $version = (int) cache()->get('admin_overview_stats_version', 1);
            $cacheKey = 'admin_overview_stats_'.$version.'_'.$range.'_'.
                        ($startDate ? $startDate->toDateString() : '').'_'.
                        ($endDate ? $endDate->toDateString() : '');

            $stats = cache()->remember($cacheKey, now()->addMinutes(15), function () use ($startDate, $endDate, $range) {
                $inhouseUserId = User::inhouseUserId() ?? 0;

                $baseQuery = Order::query()
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->where(function ($q) use ($inhouseUserId) {
                        $q->where('user_id', '!=', $inhouseUserId)
                            ->orWhereNull('user_id');
                    });

                $totalOrders = (clone $baseQuery)->count();
                $totalRevenue = (int) (clone $baseQuery)->sum('total_amount');
                $paidOrders = (clone $baseQuery)->where('payment_confirmed', true)->count();
                $unpaidOrders = (clone $baseQuery)->where('payment_confirmed', false)->count();
                $paidAmount = (int) (clone $baseQuery)->where('payment_confirmed', true)->sum('total_amount');
                $unpaidAmount = (int) (clone $baseQuery)->where('payment_confirmed', false)->sum('total_amount');
                if ($paidAmount + $unpaidAmount < $totalRevenue && $unpaidAmount === 0) {
                    $unpaidAmount = max(0, $totalRevenue - $paidAmount);
                }
                $pendingOrders = (clone $baseQuery)
                    ->where('status', Order::STATUS_CREATED)
                    ->count();
                $customers = (clone $baseQuery)->distinct('user_id')->count('user_id');

                $registeredCustomers = User::where('is_staff', User::IS_USER)
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->count();
                $pendingApprovals = User::where('is_staff', User::IS_USER)
                    ->where('status', 'pending')
                    ->count();

                // Nhãn lấy từ nguồn chuẩn Order::statusMeta() để không lệch khi pipeline
                // đổi. Bỏ `delivered`/`cancelled` khỏi ô đếm này vì khối "Vận hành"
                // chỉ quan tâm đơn còn nằm trong xưởng + đơn lỗi.
                $statusMap = collect(Order::statusMeta())
                    ->except([Order::STATUS_DELIVERED, Order::STATUS_CANCELLED])
                    ->map(fn (array $meta) => $meta['label'])
                    ->all();

                $statusCounts = (clone $baseQuery)
                    ->selectRaw('status, COUNT(*) as total')
                    ->groupBy('status')
                    ->pluck('total', 'status');

                $recentOrders = (clone $baseQuery)
                    ->with('user:id,name,email')
                    ->latest()
                    ->limit(6)
                    ->get()
                    ->map(function (Order $order) {
                        $customer = $order->user?->name ?? $order->user?->email ?? 'Khách hàng';

                        return [
                            'code' => $order->code,
                            'customer' => $customer,
                            'status' => $order->status,
                            'total_amount' => (int) $order->total_amount,
                            'created_at' => optional($order->created_at)->format('d-m H:i'),
                        ];
                    })->values();

                $missingAssetsCount = Order::query()
                    ->where('status', Order::STATUS_CREATED)
                    ->where('created_at', '<', now()->subDay())
                    ->count();

                $overdueCount = Order::query()
                    ->whereNotIn('status', [
                        Order::STATUS_DELIVERED,
                        Order::STATUS_CANCELLED,
                    ])
                    ->whereNotNull('expected_delivery_at')
                    ->where('expected_delivery_at', '<', now())
                    ->count();

                $topCustomers = Order::query()
                    ->selectRaw('user_id, COUNT(*) as total_orders, SUM(total_amount) as total_spend')
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->where(function ($q) use ($inhouseUserId) {
                        $q->where('user_id', '!=', $inhouseUserId)
                            ->orWhereNull('user_id');
                    })
                    ->groupBy('user_id')
                    ->orderByDesc('total_spend')
                    ->with('user:id,name,email')
                    ->limit(5)
                    ->get()
                    ->map(function (Order $order) {
                        $customer = $order->user?->name ?? $order->user?->email ?? 'Khách hàng';

                        return [
                            'name' => $customer,
                            'total_orders' => (int) $order->total_orders,
                            'total_spend' => (int) $order->total_spend,
                        ];
                    })->values();

                $popularFrames = OrderItem::query()
                    ->selectRaw('product_name, width_cm, height_cm, frame_type_name, face_type_name, COUNT(*) as total')
                    ->whereBetween('created_at', [$startDate, $endDate])
                    ->groupBy('product_name', 'width_cm', 'height_cm', 'frame_type_name', 'face_type_name')
                    ->orderByDesc('total')
                    ->limit(6)
                    ->get()
                    ->map(function ($row) {
                        $dimension = ($row->width_cm && $row->height_cm)
                            ? $row->width_cm.'x'.$row->height_cm
                            : null;
                        $labelParts = array_filter([
                            (string) $row->product_name,
                            $dimension,
                            (string) $row->frame_type_name,
                            (string) $row->face_type_name,
                        ]);
                        $label = trim(implode(' ', $labelParts));

                        return [
                            'label' => $label !== '' ? $label : 'Khác',
                            'orders' => (int) $row->total,
                        ];
                    })->values();

                $isYearlyOrLong = $range === 'year' || ($startDate && $endDate && $startDate->diffInDays($endDate) > 60);

                // One portable daily query (DATE() works on Postgres and sqlite); long ranges are
                // bucketed by month in PHP, like the user OverviewController.
                $chartItems = (clone $baseQuery)
                    ->selectRaw('DATE(created_at) as date, SUM(total_amount) as value')
                    ->groupBy('date')
                    ->orderBy('date')
                    ->get()
                    ->groupBy(fn ($row) => $isYearlyOrLong ? substr((string) $row->date, 0, 7) : (string) $row->date)
                    ->map(fn ($rows, $date) => [
                        'date' => (string) $date,
                        'value' => (int) $rows->sum('value'),
                    ])->values();

                // 1. Vận hành & Sản xuất
                $totalPrintedSqm = (float) OrderItem::query()
                    ->whereIn('order_id', (clone $baseQuery)->pluck('id'))
                    ->where('width_cm', '>', 0)
                    ->where('height_cm', '>', 0)
                    ->selectRaw('SUM(width_cm * height_cm * quantity) / 10000.0 as sqm')
                    ->value('sqm') ?? 0.0;

                // Mỗi khâu trong luồng chạy (trừ bước cuối `delivered` — không có
                // khâu nào sau nó để tính khoảng cách thời gian).
                $leadTimeStatuses = array_slice(Order::statusSequence(), 0, -1);
                $avgLeadTimes = array_fill_keys($leadTimeStatuses, 0);

                $orderIds = (clone $baseQuery)->pluck('id')->toArray();
                if (! empty($orderIds)) {
                    $statusLogs = OrderStatusLog::whereIn('order_id', $orderIds)
                        ->orderBy('order_id')
                        ->orderBy('created_at')
                        ->get()
                        ->groupBy('order_id');

                    $durations = [];
                    foreach ($statusLogs as $orderId => $logs) {
                        for ($i = 0; $i < count($logs) - 1; $i++) {
                            $curr = $logs[$i];
                            $next = $logs[$i + 1];
                            if (in_array($curr->status, $leadTimeStatuses, true)) {
                                $diffHours = Carbon::parse($curr->created_at)->diffInMinutes(Carbon::parse($next->created_at)) / 60.0;
                                $durations[$curr->status][] = $diffHours;
                            }
                        }
                    }

                    foreach ($durations as $status => $vals) {
                        if (count($vals) > 0) {
                            $avgLeadTimes[$status] = round(array_sum($vals) / count($vals), 1);
                        }
                    }
                }

                $reprintOrdersCount = (clone $baseQuery)->whereNotNull('parent_order_id')->count();
                $reprintRate = $totalOrders > 0 ? round(($reprintOrdersCount / $totalOrders) * 100, 2) : 0;

                // 2. Tài chính & Công nợ
                $extraSheetRevenue = (int) OrderItem::query()
                    ->whereIn('order_id', (clone $baseQuery)->pluck('id'))
                    ->selectRaw('SUM(extra_quantity * extra_image_price) as total')
                    ->value('total') ?? 0;

                $extraSheetPercentage = $totalRevenue > 0 ? round(($extraSheetRevenue / $totalRevenue) * 100, 2) : 0;

                $debtOrders = Order::query()
                    ->where('payment_confirmed', false)
                    ->where('status', '!=', Order::STATUS_CANCELLED)
                    ->where(function ($q) use ($inhouseUserId) {
                        $q->where('user_id', '!=', $inhouseUserId)
                            ->orWhereNull('user_id');
                    })
                    ->get(['total_amount', 'created_at']);

                $debtAging = [
                    'under_7_days' => 0,
                    'under_15_days' => 0,
                    'under_30_days' => 0,
                    'over_30_days' => 0,
                ];

                foreach ($debtOrders as $order) {
                    $days = Carbon::parse($order->created_at)->diffInDays(now());
                    $amount = (int) $order->total_amount;
                    if ($days < 7) {
                        $debtAging['under_7_days'] += $amount;
                    } elseif ($days < 15) {
                        $debtAging['under_15_days'] += $amount;
                    } elseif ($days < 30) {
                        $debtAging['under_30_days'] += $amount;
                    } else {
                        $debtAging['over_30_days'] += $amount;
                    }
                }

                // 3. Cohort
                $cohorts = [];
                for ($i = 5; $i >= 0; $i--) {
                    $targetMonth = now()->subMonths($i);
                    $monthStart = $targetMonth->copy()->startOfMonth();
                    $monthEnd = $targetMonth->copy()->endOfMonth();
                    $cohortLabel = $targetMonth->format('Y-m');

                    $cohortUserIds = User::query()
                        ->where('is_staff', User::IS_USER)
                        ->whereBetween('created_at', [$monthStart, $monthEnd])
                        ->pluck('id')
                        ->toArray();

                    $cohortSize = count($cohortUserIds);

                    if ($cohortSize === 0) {
                        $cohorts[] = [
                            'cohort_month' => $cohortLabel,
                            'size' => 0,
                            'retention' => [],
                        ];

                        continue;
                    }

                    $retentionPercentages = [];
                    for ($j = 0; $j <= $i; $j++) {
                        $checkMonth = $targetMonth->copy()->addMonths($j);
                        $checkStart = $checkMonth->copy()->startOfMonth();
                        $checkEnd = $checkMonth->copy()->endOfMonth();

                        $activeCount = Order::query()
                            ->whereIn('user_id', $cohortUserIds)
                            ->whereBetween('created_at', [$checkStart, $checkEnd])
                            ->where('status', '!=', Order::STATUS_CANCELLED)
                            ->distinct('user_id')
                            ->count('user_id');

                        $retentionPercentages[] = round(($activeCount / $cohortSize) * 100, 1);
                    }

                    $cohorts[] = [
                        'cohort_month' => $cohortLabel,
                        'size' => $cohortSize,
                        'retention' => $retentionPercentages,
                    ];
                }

                return [
                    'range' => [
                        'start_date' => $startDate->toDateString(),
                        'end_date' => $endDate->toDateString(),
                    ],
                    'kpis' => [
                        'total_orders' => $totalOrders,
                        'total_revenue' => $totalRevenue,
                        'paid_orders' => $paidOrders,
                        'unpaid_orders' => $unpaidOrders,
                        'paid_amount' => $paidAmount,
                        'unpaid_amount' => $unpaidAmount,
                        'pending_orders' => $pendingOrders,
                        'customers' => $customers,
                        'registered_customers' => $registeredCustomers,
                        'pending_approvals' => $pendingApprovals,
                    ],
                    'status_counts' => collect($statusMap)->map(fn ($label, $key) => [
                        'key' => $key,
                        'label' => $label,
                        'count' => (int) ($statusCounts[$key] ?? 0),
                    ])->values()->toArray(),
                    'recent_orders' => $recentOrders->toArray(),
                    'alerts' => [
                        [
                            'key' => 'ai_processing',
                            'title' => 'Xử lý ảnh quá 24h',
                            'detail' => 'Đơn đang chờ nhận và xử lý ảnh.',
                            'tone' => 'amber',
                            'count' => $missingAssetsCount,
                        ],
                        [
                            'key' => 'overdue',
                            'title' => 'Đơn quá hạn giao',
                            'detail' => 'Cần kiểm tra sản xuất/giao hàng.',
                            'tone' => 'red',
                            'count' => $overdueCount,
                        ],
                    ],
                    'top_customers' => $topCustomers->toArray(),
                    'popular_frames' => $popularFrames->toArray(),
                    'chart' => [
                        'series' => [
                            'label' => 'Doanh thu',
                            'unit' => 'đ',
                            'items' => $chartItems->toArray(),
                        ],
                    ],
                    'operations' => [
                        'total_printed_sqm' => round($totalPrintedSqm, 2),
                        'reprint_orders_count' => $reprintOrdersCount,
                        'reprint_rate' => $reprintRate,
                        'avg_lead_times' => $avgLeadTimes,
                    ],
                    'finance' => [
                        'extra_sheet_revenue' => $extraSheetRevenue,
                        'extra_sheet_percentage' => $extraSheetPercentage,
                        'debt_aging' => $debtAging,
                    ],
                    'retention' => [
                        'cohorts' => $cohorts,
                    ],
                ];
            });

            return $this->apiResponse(true, 'Tải tổng quan thành công', $stats);
        } catch (\Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi máy chủ: '.$exception->getMessage().' tại '.$exception->getFile().':'.$exception->getLine());
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveDateRange(string $range, ?string $startDate, ?string $endDate): array
    {
        $now = Carbon::now('Asia/Ho_Chi_Minh');

        if ($range === 'yesterday') {
            $yesterday = $now->copy()->subDay();

            return [$yesterday->copy()->startOfDay(), $yesterday->copy()->endOfDay()];
        }

        if ($range === 'weekly') {
            return [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()];
        }

        if ($range === 'monthly') {
            return [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()];
        }

        if ($range === 'year') {
            return [$now->copy()->startOfYear(), $now->copy()->endOfYear()];
        }

        if ($range === 'custom') {
            $start = $this->parseDate($startDate) ?? $now->copy()->subDays(7)->startOfDay();
            $end = $this->parseDate($endDate) ?? $now->copy()->endOfDay();

            return [$start->startOfDay(), $end->endOfDay()];
        }

        return [$now->copy()->startOfDay(), $now->copy()->endOfDay()];
    }

    private function parseDate(?string $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
