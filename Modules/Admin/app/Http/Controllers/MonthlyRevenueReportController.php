<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Order\MonthlyCustomerRevenueReportService;
use App\Support\RevenueSecurityGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class MonthlyRevenueReportController extends Controller
{
    public function __construct(
        private MonthlyCustomerRevenueReportService $reportService
    ) {}

    /**
     * Kiểm tra quyền truy cập Admin (chỉ cho phép super-admin và admin).
     */
    private function ensureAdminAccess(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (! $user || ! in_array($user->role, ['super-admin', 'admin'], true)) {
            return $this->apiResponse(false, 'Chỉ tài khoản Super-Admin / Admin mới có quyền quản lý Báo cáo Doanh thu Tháng.', null, 403);
        }

        return null;
    }

    /**
     * GET /api/v1/admin/monthly-revenue-report
     * Lấy cấu hình, danh sách khách hàng để tích chọn, và dữ liệu báo cáo tháng.
     */
    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->ensureAdminAccess($request)) {
            return $denied;
        }

        $now = Carbon::now('Asia/Ho_Chi_Minh');
        $year = max(2024, min(2100, (int) $request->input('year', $now->year)));
        $month = max(1, min(12, (int) $request->input('month', $now->month)));

        $config = $this->reportService->getConfig();
        $selectedSet = array_flip($config['selected_customer_ids'] ?? []);

        // Danh sách toàn bộ khách hàng (chủ shop) để tích chọn hoặc bỏ qua
        $customers = User::query()
            ->where('is_staff', User::IS_USER)
            ->whereNull('parent_user_id')
            ->orderBy('shop_name')
            ->orderBy('name')
            ->get(['id', 'name', 'shop_name', 'customer_code', 'phone', 'status'])
            ->map(function (User $u) use ($selectedSet) {
                $id = (int) $u->id;

                return [
                    'id' => $id,
                    'name' => $u->name,
                    'shop_name' => $u->shop_name ?: $u->name,
                    'customer_code' => $u->customer_code,
                    'phone' => $u->phone,
                    'status' => $u->status,
                    'is_selected' => isset($selectedSet[$id]),
                ];
            })
            ->sortByDesc('is_selected')
            ->values()
            ->all();

        $report = $this->reportService->buildMonthlyReport($year, $month);
        $token = $this->reportService->generateReportToken($year, $month);
        $shareUrl = config('brand.admin_url')."/bao-cao-thang/{$token}";

        return $this->apiResponse(true, 'OK', [
            'config' => $config,
            'customers' => $customers,
            'report' => $report,
            'token' => $token,
            'share_url' => $shareUrl,
        ]);
    }

    /**
     * POST /api/v1/admin/monthly-revenue-report
     * Xử lý các thao tác:
     * - toggle_customer: Bật/tắt tích chọn 1 khách hàng
     * - save_customers: Lưu danh sách khách hàng được tích chọn (hoặc chọn tất cả / bỏ chọn tất cả)
     * - save_schedule: Thay đổi lựa chọn thời gian và ngày gửi tự động cuối tháng
     * - add_recipient: Thêm người nhận (số điện thoại của một tài khoản nhân viên)
     * - update_recipient: Sửa thông tin người nhận báo cáo
     * - delete_recipient: Xoá người nhận khỏi danh sách nhận
     * - send_now: Gửi ngay báo cáo tháng về Quả chuông thông báo của Sếp
     */
    public function handlePost(Request $request): JsonResponse
    {
        if ($denied = $this->ensureAdminAccess($request)) {
            return $denied;
        }

        $actor = $request->user();
        $actorLabel = $actor ? ($actor->name.' ('.($actor->username ?: $actor->email).')') : 'Admin';
        $action = trim((string) $request->input('action', ''));
        $config = $this->reportService->getConfig();

        if ($action === 'toggle_customer') {
            $customerId = (int) $request->input('customer_id', 0);
            if ($customerId <= 0) {
                return $this->apiResponse(false, 'Khách hàng không hợp lệ.');
            }

            $currentIds = $config['selected_customer_ids'] ?? [];
            $exists = in_array($customerId, $currentIds, true);
            $nextSelected = $request->has('is_selected')
                ? $request->boolean('is_selected')
                : ! $exists;

            if ($nextSelected && ! $exists) {
                $currentIds[] = $customerId;
            } elseif (! $nextSelected && $exists) {
                $currentIds = array_values(array_filter($currentIds, fn (int $id) => $id !== $customerId));
            }

            $config['selected_customer_ids'] = array_values(array_unique($currentIds));
            $this->reportService->saveConfig($config, $actorLabel);

            return $this->apiResponse(true, $nextSelected ? 'Đã thêm khách hàng vào báo cáo tháng.' : 'Đã bỏ khách hàng khỏi báo cáo tháng.', [
                'selected_customer_ids' => $config['selected_customer_ids'],
                'customer_id' => $customerId,
                'is_selected' => $nextSelected,
            ]);
        }

        if ($action === 'save_customers') {
            $rawIds = $request->input('selected_customer_ids', []);
            $cleanIds = is_array($rawIds)
                ? array_values(array_unique(array_filter(array_map('intval', $rawIds), fn (int $id) => $id > 0)))
                : [];

            $config['selected_customer_ids'] = $cleanIds;
            $this->reportService->saveConfig($config, $actorLabel);

            return $this->apiResponse(true, 'Đã cập nhật danh sách '.count($cleanIds).' khách hàng nhận báo cáo doanh thu cuối tháng.', [
                'selected_customer_ids' => $cleanIds,
            ]);
        }

        if ($action === 'save_schedule') {
            $enabled = $request->boolean('enabled', true);
            $dayMode = in_array($request->input('day_mode'), ['last_day', 'specific_day'], true)
                ? (string) $request->input('day_mode')
                : 'last_day';
            $dayOfMonth = max(1, min(31, (int) $request->input('day_of_month', 30)));
            $sendTime = trim((string) $request->input('send_time', '21:00'));

            if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $sendTime)) {
                return $this->apiResponse(false, 'Giờ gửi không hợp lệ (định dạng HH:MM, ví dụ 21:00).');
            }

            $config['schedule']['enabled'] = $enabled;
            $config['schedule']['day_mode'] = $dayMode;
            $config['schedule']['day_of_month'] = $dayOfMonth;
            $config['schedule']['send_time'] = $sendTime;
            // Reset cờ last_sent_period nếu người dùng đổi lịch để cho phép chạy theo giờ mới trong tháng
            if ($request->boolean('reset_sent_flag', false)) {
                $config['schedule']['last_sent_period'] = null;
            }

            $this->reportService->saveConfig($config, $actorLabel);

            $dayText = $dayMode === 'last_day' ? 'Ngày cuối tháng (28/29/30/31)' : "Ngày {$dayOfMonth} hàng tháng";

            return $this->apiResponse(true, "Đã lưu lịch gửi tự động: {$dayText} lúc {$sendTime}.", [
                'schedule' => $config['schedule'],
            ]);
        }

        if ($action === 'add_recipient') {
            $name = trim((string) $request->input('name', ''));
            $phone = trim((string) $request->input('phone', ''));

            // Báo cáo chỉ còn đi qua quả chuông của tài khoản nhân viên, nên người nhận phải khớp một staff.
            $cleanPhone = preg_replace('/[^0-9]/', '', $phone) ?: '';
            $staff = $cleanPhone !== ''
                ? User::query()->where('is_staff', User::IS_STAFF)->where('phone', $cleanPhone)->first()
                : null;

            if (! $staff) {
                return $this->apiResponse(false, 'Không tìm thấy tài khoản nhân viên có số điện thoại này để nhận báo cáo.');
            }

            $newRecipient = [
                'id' => 'rec_'.Carbon::now()->format('YmdHis').'_'.Str::lower(Str::random(4)),
                'admin_user_id' => (int) $staff->id,
                'name' => $name !== '' ? $name : $staff->name,
                'phone' => $cleanPhone,
                'is_active' => true,
            ];

            $config['recipients'][] = $newRecipient;
            $this->reportService->saveConfig($config, $actorLabel);

            return $this->apiResponse(true, "Đã thêm người nhận: {$newRecipient['name']}".($newRecipient['phone'] ? " ({$newRecipient['phone']})" : '').'.', [
                'recipients' => $config['recipients'],
                'added' => $newRecipient,
            ]);
        }

        if ($action === 'update_recipient') {
            $recId = trim((string) $request->input('id', ''));
            if ($recId === '') {
                return $this->apiResponse(false, 'Thiếu mã người nhận cần cập nhật.');
            }

            $found = false;
            foreach ($config['recipients'] as &$rec) {
                if (($rec['id'] ?? '') === $recId) {
                    $found = true;
                    $name = $request->has('name') ? trim((string) $request->input('name')) : ($rec['name'] ?? '');
                    $phone = $request->has('phone') ? trim((string) $request->input('phone')) : ($rec['phone'] ?? '');

                    $cleanPhone = preg_replace('/[^0-9]/', '', (string) $phone) ?: '';
                    $defaultAdmin = MonthlyCustomerRevenueReportService::defaultRecipientUser();
                    if ($defaultAdmin && (int) ($rec['admin_user_id'] ?? 0) === (int) $defaultAdmin->id && $cleanPhone !== '') {
                        User::query()->whereKey($defaultAdmin->id)->update(['phone' => $cleanPhone]);
                    }

                    $rec['name'] = $name !== '' ? $name : 'Sếp';
                    $rec['phone'] = $phone !== '' ? $phone : null;
                    if ($request->has('is_active')) {
                        $rec['is_active'] = $request->boolean('is_active');
                    }
                    break;
                }
            }
            unset($rec);

            if (! $found) {
                return $this->apiResponse(false, 'Không tìm thấy người nhận cần sửa.');
            }

            $this->reportService->saveConfig($config, $actorLabel);

            return $this->apiResponse(true, 'Đã cập nhật thông tin người nhận.', [
                'recipients' => $config['recipients'],
            ]);
        }

        if ($action === 'delete_recipient') {
            $recId = trim((string) $request->input('id', ''));
            $beforeCount = count($config['recipients'] ?? []);
            $config['recipients'] = array_values(array_filter(
                $config['recipients'] ?? [],
                fn (array $r) => ($r['id'] ?? '') !== $recId
            ));

            if (count($config['recipients']) === $beforeCount) {
                return $this->apiResponse(false, 'Không tìm thấy người nhận để xóa.');
            }

            $this->reportService->saveConfig($config, $actorLabel);

            return $this->apiResponse(true, 'Đã xóa người nhận khỏi danh sách gửi báo cáo.', [
                'recipients' => $config['recipients'],
            ]);
        }

        if ($action === 'send_now') {
            $now = Carbon::now('Asia/Ho_Chi_Minh');
            $year = max(2024, min(2100, (int) $request->input('year', $now->year)));
            $month = max(1, min(12, (int) $request->input('month', $now->month)));

            $result = $this->reportService->sendReport($year, $month, false);

            return $this->apiResponse((bool) ($result['status'] ?? false), (string) ($result['message'] ?? ''), $result);
        }

        return $this->apiResponse(false, 'Hành động không hợp lệ.');
    }

    /**
     * GET /api/v1/public/monthly-revenue-report/{token}
     * Xem báo cáo từ link trong thông báo gửi cho Sếp (yêu cầu chữ ký Token hợp lệ + đã mở khóa Mật khẩu Doanh thu).
     */
    public function showByToken(Request $request, string $token): JsonResponse
    {
        $verified = $this->reportService->verifyReportToken($token);
        if (! $verified) {
            return response()->json([
                'status' => false,
                'message' => 'Đường dẫn báo cáo không hợp lệ hoặc sai chữ ký bảo mật.',
            ], 403);
        }

        $year = $request->filled('year')
            ? max(2024, min(2100, (int) $request->input('year')))
            : $verified['year'];
        $month = $request->filled('month')
            ? max(1, min(12, (int) $request->input('month')))
            : $verified['month'];

        $periodLabel = sprintf('Tháng %02d/%04d', $month, $year);

        $viewerToken = trim((string) ($request->header('X-Report-Viewer-Token') ?: $request->input('viewer_token', '')));
        $version = (int) (RevenueSecurityGuard::getConfig()['version'] ?? 1);
        $cacheKey = "monthly_rev_viewer_v{$version}_{$viewerToken}";

        if ($viewerToken === '' || strlen($viewerToken) < 24 || ! Cache::has($cacheKey)) {
            return response()->json([
                'status' => false,
                'locked' => true,
                'code' => 'REVENUE_LOCKED',
                'period_label' => $periodLabel,
                'year' => $year,
                'month' => $month,
                'message' => 'Vui lòng nhập Mật khẩu Doanh thu để mở xem Báo cáo Doanh thu Tháng.',
            ], 403);
        }

        $report = $this->reportService->buildMonthlyReport($year, $month);

        return $this->apiResponse(true, 'OK', [
            'report' => $report,
            'year' => $year,
            'month' => $month,
        ]);
    }

    /**
     * POST /api/v1/public/monthly-revenue-report/{token}
     * Xác thực Mật khẩu Doanh thu (`RevenueSecurityGuard`) khi Sếp bấm vào link báo cáo.
     */
    public function unlockByToken(Request $request, string $token): JsonResponse
    {
        $verified = $this->reportService->verifyReportToken($token);
        if (! $verified) {
            return response()->json([
                'status' => false,
                'message' => 'Đường dẫn báo cáo không hợp lệ.',
            ], 403);
        }

        $periodLabel = sprintf('Tháng %02d/%04d', $verified['month'], $verified['year']);
        $sectionLabel = "Báo cáo Doanh thu Khách chọn lọc ({$periodLabel} - Link báo cáo)";

        $ip = (string) ($request->header('CF-Connecting-IP') ?: $request->header('X-Forwarded-For') ?: $request->ip());
        $lockoutKey = 'monthly_rev_link_lockout_'.md5($ip);
        $attempts = (int) Cache::get($lockoutKey, 0);

        // Link visits are logged as the system owner (unknown visitor when none is configured).
        $bossActor = User::systemOwner() ?? new User(['name' => 'Link báo cáo']);

        if ($attempts >= 5) {
            RevenueSecurityGuard::appendLog($request, $bossActor, 'locked_out', $sectionLabel, 'Bị tạm khóa 15 phút do nhập sai mật khẩu quá 5 lần trên link báo cáo');

            return response()->json([
                'status' => false,
                'message' => 'Bạn đã nhập sai mật khẩu quá 5 lần. Vui lòng thử lại sau 15 phút.',
            ], 429);
        }

        $password = (string) $request->input('password', '');
        if (! RevenueSecurityGuard::verifyPassword($password)) {
            $newAttempts = $attempts + 1;
            Cache::put($lockoutKey, $newAttempts, now()->addMinutes(15));
            RevenueSecurityGuard::appendLog($request, $bossActor, 'unlock_failed', $sectionLabel, "Nhập sai mật khẩu Doanh thu trên link báo cáo (lần {$newAttempts}/5)");

            $remaining = max(0, 5 - $newAttempts);

            return response()->json([
                'status' => false,
                'message' => $remaining > 0
                    ? "Mật khẩu Doanh thu không đúng! Còn {$remaining} lần thử."
                    : 'Nhập sai quá 5 lần. Đã khóa tạm thời 15 phút.',
            ], 403);
        }

        Cache::forget($lockoutKey);

        $viewerToken = Str::random(48);
        $version = (int) (RevenueSecurityGuard::getConfig()['version'] ?? 1);
        $cacheKey = "monthly_rev_viewer_v{$version}_{$viewerToken}";

        Cache::put($cacheKey, [
            'token' => $token,
            'unlocked_at' => Carbon::now('Asia/Ho_Chi_Minh')->toDateTimeString(),
            'ip' => $ip,
        ], now()->addMinutes(30));

        RevenueSecurityGuard::appendLog($request, $bossActor, 'unlock_success', $sectionLabel, 'Đã mở xem Báo cáo Doanh thu Tháng từ link báo cáo');

        return response()->json([
            'status' => true,
            'message' => 'Đã mở khóa Báo cáo Doanh thu Tháng.',
            'viewer_token' => $viewerToken,
            'expires_in' => 1800,
        ]);
    }
}
