<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Models\Wallet\Transaction;
use App\Models\Wallet\Wallet;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Modules\User\Http\Requests\Overview\OverviewIndexRequest;
use Throwable;

class OverviewController extends Controller
{
    /**
     * Nhãn hiển thị cho từng khoảng thời gian được hỗ trợ.
     *
     * @var array<string, string>
     */
    private const RANGE_LABELS = [
        '7d' => '7 ngày qua',
        '30d' => '30 ngày qua',
        '12m' => '12 tháng qua',
    ];

    /**
     * Tổng quan tài khoản người dùng: số liệu ví/giao dịch (chỉ chủ tài khoản
     * mới xem được) cộng thống kê đơn hàng theo đúng phạm vi mà tài khoản được
     * phép nhìn thấy ở trang Đơn hàng, kèm các chuỗi thời gian cho biểu đồ.
     */
    public function index(OverviewIndexRequest $request): JsonResponse
    {
        try {
            $user = $request->user();
            $range = $this->resolveRange($request->rangeKey());

            $result = array_merge(
                $this->financeStats($user),
                $this->orderStats($user),
                [
                    'range' => [
                        'key' => $range['key'],
                        'label' => $range['label'],
                        'bucket' => $range['bucket'],
                        'start_date' => $range['start']->toDateString(),
                        'end_date' => $range['end']->toDateString(),
                    ],
                    'order_series' => $this->orderSeries($user, $range),
                    'order_status_breakdown' => $this->orderStatusBreakdown($user, $range),
                    'money_series' => $this->moneySeries($user, $range),
                ],
            );

            return $this->apiResponse(true, 'Tải tổng quan thành công', $result);
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi máy chủ: '.$exception->getMessage());
        }
    }

    /**
     * Dựng cửa sổ thời gian theo timezone ứng dụng (Asia/Ho_Chi_Minh) kèm sẵn
     * khung bucket rỗng để lấp đầy khoảng trống.
     *
     * @return array{
     *     key: string,
     *     label: string,
     *     bucket: string,
     *     start: Carbon,
     *     end: Carbon,
     *     buckets: array<int, array{bucket: string, label: string}>
     * }
     */
    private function resolveRange(string $key): array
    {
        $isMonthly = $key === '12m';

        if ($isMonthly) {
            $start = Carbon::now()->startOfMonth()->subMonths(11);
            $end = Carbon::now()->endOfMonth();
            $steps = 12;
        } else {
            $days = $key === '7d' ? 7 : 30;
            $start = Carbon::now()->startOfDay()->subDays($days - 1);
            $end = Carbon::now()->endOfDay();
            $steps = $days;
        }

        $buckets = [];
        $cursor = $start->copy();

        for ($index = 0; $index < $steps; $index++) {
            $buckets[] = [
                'bucket' => $cursor->format($isMonthly ? 'Y-m' : 'Y-m-d'),
                'label' => $cursor->format($isMonthly ? 'm/Y' : 'd/m'),
            ];
            $isMonthly ? $cursor->addMonth() : $cursor->addDay();
        }

        return [
            'key' => $key,
            'label' => self::RANGE_LABELS[$key],
            'bucket' => $isMonthly ? 'month' : 'day',
            'start' => $start,
            'end' => $end,
            'buckets' => $buckets,
        ];
    }

    /**
     * Quy một ngày `Y-m-d` do SQL trả về thành khoá bucket đích.
     *
     * Mọi truy vấn chuỗi thời gian gom theo NGÀY ở SQL (hàm `DATE()` có trên
     * mọi driver) rồi cộng dồn lên tháng tại PHP — cố tình KHÔNG dùng
     * `DATE_FORMAT()` vì hàm này chỉ có ở MySQL/MariaDB, sẽ nổ trên SQLite mà
     * bộ test đang chạy. Một đường code duy nhất, chạy giống nhau ở mọi driver.
     */
    private function bucketKey(string $day, string $bucket): string
    {
        return $bucket === 'month' ? substr($day, 0, 7) : $day;
    }

    /**
     * Số liệu tài chính — chỉ tài khoản chủ (owner) mới được xem. Nhân viên
     * (subaccount) nhận về cờ `can_view_finance=false` và toàn bộ giá trị 0 để
     * giữ nguyên shape phản hồi cho frontend.
     *
     * @return array<string, mixed>
     */
    private function financeStats(User $user): array
    {
        $stats = [
            'can_view_finance' => (bool) $user->can_view_finance,
            'wallet_amount' => 0.0,
            'total_amount_deposited' => 0.0,
            'total_amount_spent' => 0.0,
            'referred_count' => 0,
        ];

        if (! $user->can_view_finance) {
            return $stats;
        }

        $owner = $user->parentAccount ?: $user;

        $stats['wallet_amount'] = (float) (Wallet::where('user_id', $owner->id)->value('balance') ?? 0);
        $stats['total_amount_deposited'] = (float) Transaction::query()
            ->where('user_id', $owner->id)
            ->where('type', 'deposit')
            ->where('status', 'completed')
            ->sum('amount');
        $stats['total_amount_spent'] = (float) Transaction::query()
            ->where('user_id', $owner->id)
            ->where('type', 'withdraw')
            ->where('status', 'completed')
            ->sum('amount');
        $stats['referred_count'] = (int) $owner->referrals()->count();

        return $stats;
    }

    /**
     * Truy vấn đơn hàng đã áp đúng phạm vi mà tài khoản nhìn thấy ở trang Đơn
     * hàng (tái dùng {@see User::visibleOrderUserIds()}). Mọi thống kê/chuỗi
     * đơn hàng PHẢI đi qua đây để logic phân quyền chỉ tồn tại một chỗ.
     */
    private function visibleOrderQuery(User $user): Builder
    {
        $query = Order::query();

        $visibleIds = $user->visibleOrderUserIds();
        if ($visibleIds !== null) {
            $query->whereIn('user_id', $visibleIds);
        }

        return $query;
    }

    /**
     * Thống kê đơn hàng (toàn thời gian) theo phạm vi tài khoản được xem.
     *
     * @return array<string, int>
     */
    private function orderStats(User $user): array
    {
        $query = $this->visibleOrderQuery($user);

        $terminalStatuses = [
            Order::STATUS_DELIVERED,
            Order::STATUS_CANCELLED,
        ];

        return [
            'total_orders' => (int) (clone $query)->count(),
            'processing_orders' => (int) (clone $query)->whereNotIn('status', $terminalStatuses)->count(),
            'delivered_orders' => (int) (clone $query)->where('status', Order::STATUS_DELIVERED)->count(),
        ];
    }

    /**
     * Chuỗi đơn hàng theo bucket thời gian: `total` là số đơn TẠO trong bucket,
     * `delivered` là phần trong số đó hiện đã giao (delivered ⊆ total — cùng một
     * trục thời gian `created_at`). Luôn lấp đầy đủ bucket, bucket rỗng trả 0.
     *
     * @param  array{bucket: string, start: Carbon, end: Carbon, buckets: array<int, array{bucket: string, label: string}>}  $range
     * @return array<int, array{bucket: string, label: string, total: int, delivered: int}>
     */
    private function orderSeries(User $user, array $range): array
    {
        $rows = $this->visibleOrderQuery($user)
            ->whereBetween('created_at', [$range['start'], $range['end']])
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as delivered', [Order::STATUS_DELIVERED])
            ->groupBy('day')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $key = $this->bucketKey((string) $row->day, $range['bucket']);
            $totals[$key]['total'] = ($totals[$key]['total'] ?? 0) + (int) $row->total;
            $totals[$key]['delivered'] = ($totals[$key]['delivered'] ?? 0) + (int) $row->delivered;
        }

        return array_map(static function (array $bucket) use ($totals): array {
            return [
                'bucket' => $bucket['bucket'],
                'label' => $bucket['label'],
                'total' => (int) ($totals[$bucket['bucket']]['total'] ?? 0),
                'delivered' => (int) ($totals[$bucket['bucket']]['delivered'] ?? 0),
            ];
        }, $range['buckets']);
    }

    /**
     * Phân bố trạng thái đơn trong kỳ. Khung trạng thái lấy từ
     * {@see Order::statusMeta()} — nguồn chuẩn duy nhất về nhãn/thứ tự pipeline —
     * nên trạng thái luôn trả đủ kể cả khi không có đơn nào. Trạng thái lạ (giá
     * trị enum cũ còn sót trong DB) vẫn được nối thêm ở cuối để tổng không lệch.
     *
     * @param  array{start: Carbon, end: Carbon}  $range
     * @return array<int, array{status: string, label: string, count: int}>
     */
    private function orderStatusBreakdown(User $user, array $range): array
    {
        $counts = $this->visibleOrderQuery($user)
            ->whereBetween('created_at', [$range['start'], $range['end']])
            ->selectRaw('status, COUNT(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $breakdown = [];

        foreach (array_keys(Order::statusMeta()) as $status) {
            $breakdown[] = [
                'status' => $status,
                'label' => Order::statusLabel($status),
                'count' => (int) ($counts[$status] ?? 0),
            ];
        }

        foreach ($counts as $status => $count) {
            if (! array_key_exists($status, Order::statusMeta())) {
                $breakdown[] = [
                    'status' => (string) $status,
                    'label' => Order::statusLabel((string) $status),
                    'count' => (int) $count,
                ];
            }
        }

        return $breakdown;
    }

    /**
     * Dòng tiền ví theo bucket thời gian, lấy từ giao dịch `completed` của chủ
     * tài khoản. Trả về MẢNG RỖNG khi tài khoản không được xem tài chính — để
     * frontend phân biệt "không có quyền" (`[]`) với "có quyền, chưa phát sinh"
     * (mảng đã lấp đầy 0). Giao dịch `adjustment` bị bỏ qua cho khớp với hai
     * thẻ tổng đã nạp / đã dùng.
     *
     * @param  array{bucket: string, start: Carbon, end: Carbon, buckets: array<int, array{bucket: string, label: string}>}  $range
     * @return array<int, array{bucket: string, label: string, deposit: float, spent: float}>
     */
    private function moneySeries(User $user, array $range): array
    {
        if (! $user->can_view_finance) {
            return [];
        }

        $owner = $user->parentAccount ?: $user;

        $rows = Transaction::query()
            ->where('user_id', $owner->id)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$range['start'], $range['end']])
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw("SUM(CASE WHEN type = 'deposit' THEN amount ELSE 0 END) as deposit")
            ->selectRaw("SUM(CASE WHEN type = 'withdraw' THEN amount ELSE 0 END) as spent")
            ->groupBy('day')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $key = $this->bucketKey((string) $row->day, $range['bucket']);
            $totals[$key]['deposit'] = ($totals[$key]['deposit'] ?? 0) + (float) $row->deposit;
            $totals[$key]['spent'] = ($totals[$key]['spent'] ?? 0) + (float) $row->spent;
        }

        return array_map(static function (array $bucket) use ($totals): array {
            return [
                'bucket' => $bucket['bucket'],
                'label' => $bucket['label'],
                'deposit' => (float) ($totals[$bucket['bucket']]['deposit'] ?? 0),
                'spent' => (float) ($totals[$bucket['bucket']]['spent'] ?? 0),
            ];
        }, $range['buckets']);
    }
}
