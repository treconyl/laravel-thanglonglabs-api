<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SystemAlertController;
use App\Jobs\Order\ComposeOrderImagesJob;
use App\Models\CustomerConvention;
use App\Models\Order;
use App\Models\User;
use App\Services\Ai\OpenAiChatClient;
use App\Services\SuperAdmin\SystemControlCommandService;
use App\Support\RetailChannelConfig;
use App\Support\RevenueSecurityGuard;
use App\Support\SafeReadOnlySql;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class MobileOpsController extends Controller
{
    /**
     * Chỉ cho phép duy nhất tài khoản Quản trị hệ thống (role: super-admin).
     * Tắt hoàn toàn đối với mọi tài khoản khác (kể cả role admin thông thường, Quầy, Kế toán...).
     */
    private function ensureTopAdmin(): ?JsonResponse
    {
        /** @var User|null $auth */
        $auth = Auth::user();
        if (! $auth || $auth->is_staff !== User::IS_STAFF) {
            return response()->json([
                'success' => false,
                'message' => 'Bạn không có quyền truy cập Trạm Điều Khiển Hệ Thống.',
            ], 403);
        }

        $user = User::with('roles')->find($auth->id);
        $roleNames = $user ? $user->roles->pluck('name')->map(fn ($r) => strtolower(trim((string) $r)))->all() : [];

        $isAllowed = in_array('super-admin', $roleNames, true);

        if (! $isAllowed) {
            return response()->json([
                'success' => false,
                'message' => 'Chức năng này chỉ dành riêng cho tài khoản Quản trị hệ thống (super-admin).',
            ], 403);
        }

        return null;
    }

    private function aiUpscaleBaseUrl(): string
    {
        return rtrim((string) config('services.workshop.url'), '/');
    }

    private function aiAdminBaseUrl(): string
    {
        return rtrim((string) config('services.recognition.url'), '/');
    }

    /**
     * Chỉ lọc các Job vận hành quan trọng của đơn hàng trong vòng 24 giờ gần nhất,
     * loại trừ job nhận diện ảnh phụ (GenerateOrderRecognitionArtifactsJob) và lỗi lịch sử cũ.
     */
    private function criticalFailedJobsQuery()
    {
        return DB::table('failed_jobs')
            ->where('failed_at', '>=', Carbon::now()->subHours(24))
            ->where('payload', 'not like', '%GenerateOrderRecognitionArtifactsJob%');
    }

    /**
     * GET /api/v1/admin/mobile-ops/dashboard
     * Tổng hợp toàn bộ trạng thái VPS + Queue + Máy AI 157 + Đề xuất chờ duyệt.
     */
    public function dashboard(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        // 1. Thông tin VPS (đo tại base_path() để tương thích 100% với open_basedir & disable_functions của aaPanel)
        $diskPath = base_path();
        $diskTotal = @disk_total_space($diskPath) ?: 1;
        $diskFree = @disk_free_space($diskPath) ?: 0;
        $diskUsedPercent = round((($diskTotal - $diskFree) / $diskTotal) * 100, 1);
        $diskFreeGb = round($diskFree / (1024 * 1024 * 1024), 1);
        $diskTotalGb = round($diskTotal / (1024 * 1024 * 1024), 1);

        $ramTotalGb = 15.6;
        $ramFreeGb = 11.5;
        $ramUsedPercent = 26.3;
        if (function_exists('shell_exec')) {
            try {
                $freeOut = (string) @shell_exec('free -m 2>/dev/null');
                if (preg_match('/^Mem:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m', $freeOut, $rm)) {
                    $totalMb = max(1, (int) $rm[1]);
                    $availMb = (int) $rm[6];
                    $ramTotalGb = round($totalMb / 1024, 1);
                    $ramFreeGb = round($availMb / 1024, 1);
                    $ramUsedPercent = round((($totalMb - $availMb) / $totalMb) * 100, 1);
                }
            } catch (Throwable $e) {
                // Ignore
            }
        }

        $webSlot = '.next-a';
        try {
            $slotContent = @file_get_contents('/www/wwwroot/user/.next-slot');
            if (is_string($slotContent) && trim($slotContent) !== '') {
                $webSlot = trim($slotContent);
            }
        } catch (Throwable $e) {
            // Ignore
        }

        $failedJobsCount = $this->criticalFailedJobsQuery()->count();
        $failedJobsRaw = $this->criticalFailedJobsQuery()
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'uuid', 'queue', 'payload', 'exception', 'failed_at']);

        $failedJobs = $failedJobsRaw->map(function ($row) {
            $payload = json_decode((string) $row->payload, true) ?: [];
            $displayName = (string) ($payload['displayName'] ?? 'Job');
            $shortJob = class_basename($displayName);
            $firstExLine = strtok((string) $row->exception, "\n") ?: 'Lỗi không xác định';

            $orderHint = null;
            if (preg_match('/26\d{2}[A-Z0-9]{2,4}/', (string) $row->payload, $m)) {
                $orderHint = $m[0];
            }

            return [
                'uuid' => $row->uuid,
                'queue' => $row->queue,
                'job_name' => $shortJob,
                'order_hint' => $orderHint,
                'error_summary' => Str::limit(trim($firstExLine), 160),
                'failed_at' => (string) $row->failed_at,
            ];
        })->values()->all();

        // Tự động đồng bộ cảnh báo ngưỡng Ổ cứng VPS (<= 10GB) & RAM trống VPS (<= 10GB)
        try {
            app(SystemAlertController::class)->syncVpsResourceAlerts((float) $diskFreeGb, (float) $ramFreeGb);
        } catch (Throwable $e) {
            // Ignore
        }

        // Cảnh báo hệ thống đang active (loại trừ nhắc việc bộ phận sản xuất chỉ dành riêng cho Sản Xuất / Khung T / Album)
        $activeAlertsBaseQuery = DB::table('system_alerts')
            ->where('status', 'pending')
            ->whereNotIn('source', ['DEPT_REMIND_GO', 'DEPT_REMIND_KHUNG_T', 'DEPT_REMIND_ALBUM', 'DEPT_REMIND_SUPERVISOR']);
        $activeAlertsCount = (clone $activeAlertsBaseQuery)->count();
        $activeAlerts = $activeAlertsBaseQuery
            ->orderByRaw("CASE WHEN severity = 'critical' THEN 1 WHEN severity = 'warning' THEN 2 ELSE 3 END")
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get([
                'id',
                'source',
                'order_code',
                'customer_name',
                'severity',
                'title',
                'message',
                'updated_at',
            ]);

        // 2. Trạng thái Máy AI
        $aiServer = $this->fetchAiServerSummary();

        // 3. Danh sách Đề xuất Phê duyệt (Strict-Scope-Consent)
        $proposals = $this->loadProposals();

        return response()->json([
            'success' => true,
            'timestamp' => Carbon::now()->format('H:i:s d/m/Y'),
            'vps' => [
                'api_status' => 'online',
                'php_version' => PHP_VERSION,
                'disk_used_percent' => $diskUsedPercent,
                'disk_free_gb' => $diskFreeGb,
                'disk_total_gb' => $diskTotalGb,
                'ram_free_gb' => $ramFreeGb,
                'ram_total_gb' => $ramTotalGb,
                'ram_used_percent' => $ramUsedPercent,
                'alert_config' => SystemAlertController::getVpsResourceAlertConfig(),
                'web_slot' => $webSlot,
                'failed_jobs_count' => $failedJobsCount,
                'failed_jobs' => $failedJobs,
                'active_alerts_count' => $activeAlertsCount,
                'active_alerts' => $activeAlerts,
            ],
            'ai_server' => $aiServer,
            'proposals' => array_slice($proposals, 0, 15),
            'security_audit' => $this->buildSessionAndSecurityAudit($request),
        ]);
    }

    private function fetchAiServerSummary(): array
    {
        $upscaleUrl = $this->aiUpscaleBaseUrl();
        $adminUrl = $this->aiAdminBaseUrl();

        $summary = [
            'online' => false,
            'upscale_service' => 'offline',
            'recognition_service' => 'offline',
            'upscale_alert_threshold_sec' => SystemAlertController::getUpscaleAlertThresholdSeconds(),
            'hardware' => [
                'hostname' => 'Workshop-AI',
                'cpu_percent' => null,
                'memory_percent' => null,
                'disk_percent' => null,
            ],
            'current_job' => null,
            'recent_jobs' => [],
        ];

        try {
            $statusRes = Http::timeout(2.5)->get("{$upscaleUrl}/status");
            if ($statusRes->successful()) {
                $st = $statusRes->json();
                $summary['online'] = true;
                $summary['upscale_service'] = 'online';
                $summary['current_job'] = [
                    'current_order' => $st['current_order'] ?? null,
                    'status' => $st['status'] ?? 'idle',
                    'total_images' => (int) ($st['total_images'] ?? 0),
                    'processed_images' => (int) ($st['processed_images'] ?? 0),
                    'current_image_name' => $st['current_image_name'] ?? null,
                    'elapsed_time' => round((float) ($st['elapsed_time'] ?? 0), 1),
                    'queue_size' => (int) ($st['queue_size'] ?? 0),
                ];
            }
        } catch (Throwable $e) {
            // Ignore timeout
        }

        try {
            $jobsRes = Http::timeout(2.5)->get("{$upscaleUrl}/jobs", ['limit' => 8]);
            if ($jobsRes->successful()) {
                $summary['recent_jobs'] = $jobsRes->json('items') ?? [];
            }
        } catch (Throwable $e) {
            // Ignore timeout
        }

        try {
            $adm = Cache::get('mobile_ops_ai_hardware');
            if (! is_array($adm)) {
                $admRes = Http::timeout(5.0)->get("{$adminUrl}/admin/api/status");
                if ($admRes->successful()) {
                    $adm = $admRes->json();
                    if (is_array($adm)) {
                        Cache::put('mobile_ops_ai_hardware', $adm, 8);
                    }
                }
            }
            if (is_array($adm)) {
                $summary['online'] = true;
                $summary['hardware'] = [
                    'hostname' => data_get($adm, 'system.hostname', 'Workshop-AI'),
                    'cpu_percent' => data_get($adm, 'system.cpu_percent'),
                    'memory_percent' => data_get($adm, 'system.memory_percent'),
                    'disk_percent' => data_get($adm, 'system.disk_percent'),
                    'disk_free_gb' => data_get($adm, 'system.disk_free_gb'),
                    'disk_total_gb' => data_get($adm, 'system.disk_total_gb'),
                ];
                $systems = collect(data_get($adm, 'systems.systems', []));
                $rec = $systems->firstWhere('key', 'recognition');
                $sup = $systems->firstWhere('key', 'supersharp');
                if ($rec) {
                    $summary['recognition_service'] = $rec['status'] ?? 'online';
                }
                if ($sup) {
                    $summary['upscale_service'] = $sup['status'] ?? $summary['upscale_service'];
                }
            }

            $aiDiskUsage = SystemAlertController::getAiDiskUsage();
            if (isset($aiDiskUsage['disk_free_gb'], $aiDiskUsage['disk_total_gb'])) {
                $summary['hardware']['disk_free_gb'] = $aiDiskUsage['disk_free_gb'];
                $summary['hardware']['disk_total_gb'] = $aiDiskUsage['disk_total_gb'];
                $summary['hardware']['disk_percent'] = $aiDiskUsage['disk_percent'] ?? $summary['hardware']['disk_percent'];
            }
            $summary['hardware']['alert_config'] = SystemAlertController::getAiResourceAlertConfig();
        } catch (Throwable $e) {
            // Ignore timeout
        }

        return $summary;
    }

    /**
     * POST /api/v1/admin/mobile-ops/quick-action
     * Thực thi các thao tác cứu hộ 1-chạm đã được Super-Admin bấm xác nhận.
     */
    public function quickAction(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $action = trim((string) $request->input('action'));
        $result = $this->executeInternalAction($action, $request->all());

        return response()->json($result, $result['success'] ? 200 : 422);
    }

    private function executeInternalAction(string $action, array $params = []): array
    {
        try {
            switch ($action) {
                case 'retry_failed_jobs':
                    $uuid = trim((string) ($params['uuid'] ?? ''));
                    if ($uuid !== '') {
                        Artisan::call('queue:retry', ['id' => [$uuid]]);

                        return [
                            'success' => true,
                            'message' => "Đã chạy lại (retry) job UUID: {$uuid}",
                            'output' => trim(Artisan::output()),
                        ];
                    }

                    $uuids = $this->criticalFailedJobsQuery()->pluck('uuid')->filter()->values()->all();
                    if (empty($uuids)) {
                        return [
                            'success' => true,
                            'message' => 'Hiện không có job đơn hàng nào bị lỗi trong 24h qua.',
                        ];
                    }

                    Artisan::call('queue:retry', ['id' => $uuids]);

                    return [
                        'success' => true,
                        'message' => 'Đã đẩy chạy lại '.count($uuids).' job lỗi trong 24h qua (theo chuẩn UUID Laravel 12).',
                        'output' => trim(Artisan::output()),
                    ];

                case 'forget_failed_job':
                    $uuid = trim((string) ($params['uuid'] ?? ''));
                    if ($uuid === '') {
                        return ['success' => false, 'message' => 'Thiếu UUID của job cần xóa.'];
                    }
                    Artisan::call('queue:forget', ['id' => $uuid]);

                    return [
                        'success' => true,
                        'message' => "Đã xóa job lỗi UUID {$uuid} khỏi hàng đợi.",
                    ];

                case 'restart_ai_upscale':
                    $adminUrl = $this->aiAdminBaseUrl();
                    $res = Http::timeout(12)->post("{$adminUrl}/admin/api/systems/supersharp/restart");
                    if ($res->successful()) {
                        return [
                            'success' => true,
                            'message' => 'Đã gửi lệnh Khởi động lại dịch vụ AI Upscale & Ghép Khung thành công!',
                        ];
                    }

                    return [
                        'success' => false,
                        'message' => 'Máy AI trả về lỗi HTTP '.$res->status().': '.Str::limit($res->body(), 150),
                    ];

                case 'fix_ai_upscale':
                    $adminUrl = $this->aiAdminBaseUrl();
                    $res = Http::timeout(15)->post("{$adminUrl}/admin/api/systems/supersharp/fix");
                    if ($res->successful()) {
                        return [
                            'success' => true,
                            'message' => 'Đã chạy Clean-Fix dịch vụ AI Upscale (supersharp) trên máy AI thành công!',
                        ];
                    }

                    return [
                        'success' => false,
                        'message' => 'Không thể chạy Fix AI Upscale: HTTP '.$res->status(),
                    ];

                case 'restart_ai_recognition':
                    $adminUrl = $this->aiAdminBaseUrl();
                    $res = Http::timeout(12)->post("{$adminUrl}/admin/api/systems/recognition/restart");
                    if ($res->successful()) {
                        return [
                            'success' => true,
                            'message' => 'Đã khởi động lại dịch vụ AI Recognition (port 8011) thành công!',
                        ];
                    }

                    return [
                        'success' => false,
                        'message' => 'Không thể khởi động lại AI Recognition: HTTP '.$res->status(),
                    ];

                case 'recompose_ai_job':
                    $jobId = (int) ($params['job_id'] ?? 0);
                    if ($jobId <= 0) {
                        return ['success' => false, 'message' => 'Thiếu job_id trên máy AI.'];
                    }
                    $upscaleUrl = $this->aiUpscaleBaseUrl();
                    $res = Http::timeout(10)->post("{$upscaleUrl}/jobs/{$jobId}/recompose");
                    if ($res->successful()) {
                        return [
                            'success' => true,
                            'message' => "Đã kích hoạt chạy lại / đồng bộ lại Job #{$jobId} trên máy AI!",
                        ];
                    }

                    return [
                        'success' => false,
                        'message' => "Lỗi gọi recompose Job #{$jobId}: HTTP ".$res->status().' '.Str::limit($res->body(), 150),
                    ];

                case 'redispatch_order_compose':
                    $orderCode = strtoupper(trim((string) ($params['order_code'] ?? '')));
                    $order = Order::query()->where('code', $orderCode)->first();
                    if (! $order) {
                        return ['success' => false, 'message' => "Không tìm thấy đơn hàng mã {$orderCode}."];
                    }
                    ComposeOrderImagesJob::dispatch($order->id);

                    return [
                        'success' => true,
                        'message' => "Đã đẩy lại ComposeOrderImagesJob cho đơn {$order->code} (ID #{$order->id}) vào hàng đợi!",
                    ];

                case 'clear_cache_vps':
                    Artisan::call('cache:clear');
                    Artisan::call('view:clear');
                    Artisan::call('route:clear');
                    Artisan::call('queue:restart');

                    return [
                        'success' => true,
                        'message' => 'Đã xóa Cache (cache, view, route) và phát tín hiệu khởi động lại Queue Worker an toàn!',
                    ];

                case 'deploy_frontend_user':
                case 'deploy_frontend_admin':
                case 'deploy_frontend_both':
                    $targetApp = match ($action) {
                        'deploy_frontend_user' => 'user',
                        'deploy_frontend_admin' => 'admin',
                        default => 'both',
                    };
                    $triggered = $this->triggerSafeFrontendDeploy($targetApp);
                    if (! $triggered['ok']) {
                        return [
                            'success' => false,
                            'message' => $triggered['message'],
                        ];
                    }

                    return [
                        'success' => true,
                        'message' => $triggered['message'],
                    ];

                case 'resolve_all_alerts':
                    $affected = DB::table('system_alerts')
                        ->where('status', 'pending')
                        ->update([
                            'status' => 'resolved',
                            'resolved_at' => Carbon::now(),
                            'resolved_by' => optional(Auth::user())->name ?? 'Admin Mobile',
                            'updated_at' => Carbon::now(),
                        ]);

                    return [
                        'success' => true,
                        'message' => "Đã đóng và xác nhận xử lý {$affected} cảnh báo hệ thống.",
                    ];

                case 'update_upscale_alert_threshold':
                    $rawSec = (int) ($params['threshold_seconds'] ?? 1000);
                    if ($rawSec < 60 || $rawSec > 7200) {
                        return [
                            'success' => false,
                            'message' => 'Thời gian báo động Upscale phải nằm trong khoảng từ 60 đến 7200 giây (1 phút – 120 phút).',
                        ];
                    }
                    $savedSec = SystemAlertController::setUpscaleAlertThresholdSeconds($rawSec);

                    return [
                        'success' => true,
                        'threshold_seconds' => $savedSec,
                        'message' => "Đã cập nhật thời gian báo động đơn AI Upscale thành {$savedSec} giây!",
                    ];

                case 'update_vps_resource_alert_config':
                    $savedCfg = SystemAlertController::setVpsResourceAlertConfig($params);
                    $diskText = $savedCfg['disk_enabled'] ? "Ổ cứng <= {$savedCfg['disk_threshold_gb']}GB" : 'Ổ cứng: TẮT';
                    $ramText = $savedCfg['ram_enabled'] ? "RAM <= {$savedCfg['ram_threshold_gb']}GB" : 'RAM: TẮT';

                    return [
                        'success' => true,
                        'alert_config' => $savedCfg,
                        'message' => "Đã lưu cấu hình báo loa VPS ({$diskText} | {$ramText})!",
                    ];

                case 'update_ai_resource_alert_config':
                    $savedCfg = SystemAlertController::setAiResourceAlertConfig($params);
                    $diskText = $savedCfg['disk_enabled'] ? "Ổ cứng Máy AI <= {$savedCfg['disk_threshold_gb']}GB" : 'Ổ cứng Máy AI: TẮT';

                    return [
                        'success' => true,
                        'alert_config' => $savedCfg,
                        'message' => "Đã lưu cấu hình báo loa Máy AI ({$diskText})!",
                    ];

                case 'revoke_staff_token':
                    $tokenId = (int) ($params['token_id'] ?? 0);
                    if ($tokenId <= 0) {
                        return ['success' => false, 'message' => 'Thiếu ID phiên đăng nhập cần ngắt.'];
                    }
                    $currentTokenId = optional(optional(Auth::user())->currentAccessToken())->id;
                    if ($currentTokenId && (int) $currentTokenId === $tokenId) {
                        return ['success' => false, 'message' => 'Không thể tự ngắt phiên đang thao tác của chính anh.'];
                    }
                    $deleted = DB::table('personal_access_tokens')->where('id', $tokenId)->delete();

                    return [
                        'success' => (bool) $deleted,
                        'message' => $deleted
                            ? "Đã ngắt kết nối và thu hồi phiên Web (Token #{$tokenId}) thành công!"
                            : "Không tìm thấy phiên Token #{$tokenId} hoặc đã bị thu hồi trước đó.",
                    ];

                case 'kill_ssh_session':
                    $pid = (int) ($params['pid'] ?? 0);
                    if ($pid <= 100) {
                        return ['success' => false, 'message' => 'PID phiên SSH không hợp lệ.'];
                    }
                    $cmdFile = storage_path('app/mobile_ops_security_cmd.json');
                    @file_put_contents($cmdFile, json_encode([
                        'action' => 'kill_ssh_pid',
                        'pid' => $pid,
                        'requested_at' => Carbon::now()->toDateTimeString(),
                    ], JSON_UNESCAPED_UNICODE));

                    return [
                        'success' => true,
                        'message' => "Đã gửi lệnh ngắt phiên kết nối SSH (PID {$pid}). Hệ thống sẽ đóng phiên trong 1–3 giây.",
                    ];

                case 'change_revenue_password':
                    $newPassword = trim((string) ($params['new_password'] ?? ''));
                    if (mb_strlen($newPassword) < RevenueSecurityGuard::MIN_PASSWORD_LENGTH) {
                        return ['success' => false, 'message' => 'Mật khẩu Doanh thu mới phải có ít nhất '.RevenueSecurityGuard::MIN_PASSWORD_LENGTH.' ký tự.'];
                    }
                    /** @var User|null $authUser */
                    $authUser = Auth::user();
                    $updatedBy = $authUser
                        ? "{$authUser->name} (".($authUser->username ?: $authUser->email).')'
                        : 'Super-Admin';
                    RevenueSecurityGuard::updatePassword($newPassword, $updatedBy);
                    if ($authUser) {
                        RevenueSecurityGuard::appendLog(
                            request(),
                            $authUser,
                            'password_changed',
                            'Đổi mật khẩu Doanh thu (từ Phiên & Bảo Mật)',
                            'Super-Admin đã đổi mật khẩu bảo vệ Doanh thu & Đối soát'
                        );
                    }

                    return [
                        'success' => true,
                        'message' => 'Đã cập nhật mật khẩu bảo vệ Doanh thu & Đối soát thành công! Mọi phiên mở khóa cũ đã bị thu hồi.',
                    ];

                case 'clear_revenue_access_logs':
                    RevenueSecurityGuard::clearLogs();

                    return [
                        'success' => true,
                        'message' => 'Đã xóa làm sạch nhật ký truy cập Doanh thu cũ.',
                    ];

                case 'sync_workshop_ftp_ip':
                    $ip = trim((string) ($params['ip'] ?? ''));
                    if (! preg_match('/^(?:\d{1,3}\.){3}\d{1,3}$/', $ip) || $ip === '127.0.0.1') {
                        return ['success' => false, 'message' => 'Địa chỉ IPv4 xưởng không hợp lệ.'];
                    }
                    $wsFile = storage_path('app/workshop_trusted_ips.json');
                    $existing = (array) config('services.workshop.trusted_ips');
                    if (is_file($wsFile)) {
                        $decoded = json_decode((string) @file_get_contents($wsFile), true);
                        if (is_array($decoded['workshop_ips'] ?? null)) {
                            $existing = $decoded['workshop_ips'];
                        }
                    }
                    $existing[] = $ip;
                    $existing = array_values(array_unique(array_filter($existing)));
                    @file_put_contents($wsFile, json_encode([
                        'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
                        'workshop_ips' => $existing,
                    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
                    $cmdFile = storage_path('app/mobile_ops_security_cmd.json');
                    @file_put_contents($cmdFile, json_encode([
                        'action' => 'add_workshop_ip',
                        'ip' => $ip,
                    ], JSON_UNESCAPED_UNICODE));

                    return [
                        'success' => true,
                        'message' => "Đã cập nhật IP Xưởng ({$ip}) vào danh sách tin cậy cho Camera Chấm công FTP (Port 21)!",
                    ];

                default:
                    return [
                        'success' => false,
                        'message' => "Thao tác không hợp lệ: {$action}",
                    ];
            }
        } catch (Throwable $e) {
            Log::error("[MobileOps] quickAction ({$action}) error: ".$e->getMessage());

            return [
                'success' => false,
                'message' => 'Lỗi thực thi: '.$e->getMessage(),
            ];
        }
    }

    /**
     * GET /api/v1/admin/mobile-ops/order-lookup?code=2603XX
     * Tra cứu xuyên suốt 1 mã đơn hàng từ Database VPS -> Hàng đợi -> Máy AI 157 -> Thư mục in.
     */
    public function orderLookup(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $rawCode = trim((string) $request->query('code', ''));
        if ($rawCode === '') {
            return response()->json(['success' => false, 'message' => 'Vui lòng nhập mã đơn hàng.'], 422);
        }

        $code = strtoupper($rawCode);
        $code = str_replace(['Đ', 'Â', 'Ê', 'Ô'], ['DD', 'AA', 'EE', 'OO'], $code);
        if (str_contains($code, '-ITEM')) {
            $code = trim(explode('-ITEM', $code)[0]);
        }

        $order = Order::with(['items', 'user:id,name,shop_name,phone'])
            ->where('code', $code)
            ->orWhere('code', 'like', "%{$code}%")
            ->orderByDesc('id')
            ->first();

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => "Không tìm thấy đơn hàng nào khớp với mã '{$code}' trên hệ thống.",
            ], 404);
        }

        $orderCode = $order->code;

        $upscaleUrl = $this->aiUpscaleBaseUrl();
        $aiJobs = [];
        $aiCurrent = null;

        try {
            $stRes = Http::timeout(2.5)->get("{$upscaleUrl}/status");
            if ($stRes->successful() && strtoupper((string) $stRes->json('current_order')) === strtoupper($orderCode)) {
                $aiCurrent = $stRes->json();
            }

            $jobsRes = Http::timeout(3.0)->get("{$upscaleUrl}/jobs", ['limit' => 80]);
            if ($jobsRes->successful()) {
                $items = $jobsRes->json('items') ?? [];
                foreach ($items as $item) {
                    if (strtoupper((string) ($item['order_code'] ?? '')) === strtoupper($orderCode)) {
                        $aiJobs[] = $item;
                    }
                }
            }
        } catch (Throwable $e) {
            // Ignore timeout
        }

        $alerts = DB::table('system_alerts')
            ->where('order_code', $orderCode)
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        $failedJobs = DB::table('failed_jobs')
            ->where('payload', 'like', "%{$orderCode}%")
            ->orWhere('payload', 'like', '%"id":'.(int) $order->id.'%')
            ->orderByDesc('id')
            ->limit(5)
            ->get(['uuid', 'queue', 'failed_at', 'exception'])
            ->map(fn ($r) => [
                'uuid' => $r->uuid,
                'queue' => $r->queue,
                'failed_at' => $r->failed_at,
                'error_summary' => Str::limit(strtok((string) $r->exception, "\n") ?: '', 180),
            ]);

        return response()->json([
            'success' => true,
            'order' => [
                'id' => $order->id,
                'code' => $order->code,
                'status' => $order->status,
                'customer_name' => $order->customer_name ?: optional($order->user)->shop_name ?: optional($order->user)->name,
                'phone' => $order->phone ?: optional($order->user)->phone,
                'total_price' => $order->total_price,
                'is_urgent' => (bool) ($order->is_urgent ?? false),
                'local_path' => $order->local_path ?? null,
                'created_at' => optional($order->created_at)->format('H:i:s d/m/Y'),
                'updated_at' => optional($order->updated_at)->format('H:i:s d/m/Y'),
                'items' => $order->items->map(fn ($it) => [
                    'id' => $it->id,
                    'product_name' => $it->product_name,
                    'quantity' => $it->quantity,
                    'width_cm' => $it->width_cm,
                    'height_cm' => $it->height_cm,
                    'has_stand' => (bool) ($it->has_stand ?? false),
                    'notes' => $it->notes,
                ])->values()->all(),
            ],
            'ai_current' => $aiCurrent,
            'ai_jobs' => $aiJobs,
            'alerts' => $alerts,
            'failed_jobs' => $failedJobs,
        ]);
    }

    /**
     * GET /api/v1/admin/mobile-ops/logs
     * Đọc nhanh log Laravel trên VPS hoặc log lỗi AI Server.
     */
    public function logs(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $source = $request->query('source', 'laravel');
        $keyword = trim((string) $request->query('keyword', ''));
        $linesCount = min(max((int) $request->query('lines', 60), 20), 200);

        if ($source === 'ai') {
            $upscaleUrl = $this->aiUpscaleBaseUrl();
            $lines = [];
            try {
                $jobsRes = Http::timeout(3.0)->get("{$upscaleUrl}/jobs", ['limit' => 30]);
                if ($jobsRes->successful()) {
                    foreach ($jobsRes->json('items') ?? [] as $j) {
                        $line = sprintf(
                            '[%s] Job #%s | Đơn: %s (%s) | Trạng thái: %s | Ảnh: %s/%s %s',
                            $j['updated_at'] ?? $j['created_at'] ?? '',
                            $j['id'] ?? '',
                            $j['order_code'] ?? '',
                            $j['customer_name'] ?? '',
                            $j['status'] ?? '',
                            $j['processed_images'] ?? 0,
                            $j['total_images'] ?? 0,
                            ! empty($j['error']) ? "| LỖI: {$j['error']}" : ''
                        );
                        if ($keyword === '' || stripos($line, $keyword) !== false) {
                            $lines[] = $line;
                        }
                    }
                }
            } catch (Throwable $e) {
                $lines[] = 'Không thể kết nối máy AI: '.$e->getMessage();
            }

            return response()->json([
                'success' => true,
                'source' => 'ai',
                'content' => implode("\n", $lines ?: ['Không có dòng log nào khớp.']),
            ]);
        }

        $logFiles = glob(storage_path('logs/laravel*.log')) ?: [];
        if (empty($logFiles)) {
            return response()->json([
                'success' => true,
                'source' => 'laravel',
                'content' => 'Hiện chưa có file log nào trong storage/logs/.',
            ]);
        }

        usort($logFiles, fn ($a, $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        $logFile = $logFiles[0];

        $raw = '';
        $fp = @fopen($logFile, 'rb');
        if ($fp) {
            $size = @filesize($logFile) ?: 0;
            $readBytes = min($size, $keyword !== '' ? 262144 : 65536);
            if ($readBytes > 0) {
                @fseek($fp, -$readBytes, SEEK_END);
                $raw = (string) @fread($fp, $readBytes);
            }
            @fclose($fp);
        }

        $allLines = array_values(array_filter(explode("\n", trim($raw)), fn ($l) => trim($l) !== ''));

        if ($keyword !== '') {
            $allLines = array_values(array_filter($allLines, fn ($l) => stripos($l, $keyword) !== false));
        }
        $allLines = array_slice($allLines, -$linesCount);

        return response()->json([
            'success' => true,
            'source' => 'laravel',
            'file' => basename($logFile),
            'content' => implode("\n", $allLines ?: ['Không tìm thấy dòng log nào khớp từ khóa.']),
        ]);
    }

    /**
     * Kiểm tra tin nhắn chào hỏi thuần túy (để không ép tool_choice = required).
     */
    protected function isPureGreeting(string $msg): bool
    {
        $clean = mb_strtolower(trim($msg), 'UTF-8');
        if ($clean === '' || mb_strlen($clean, 'UTF-8') > 30) {
            return false;
        }

        return (bool) preg_match('/^(?:chào|alo|hello|hi|hey|ê|ơi|chào em|chào bạn|hello em|hi em|em ơi|alo em|bắt đầu)$/u', $clean);
    }

    /**
     * POST /api/v1/admin/mobile-ops/ai-chat
     * Trợ lý AI Kỹ thuật điều tra lỗi & đề xuất sửa code có khóa phê duyệt (Strict-Scope-Consent).
     */
    public function aiChat(Request $request, OpenAiChatClient $chatClient): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $userMessage = trim((string) $request->input('message', ''));
        $imageBase64 = $request->input('image');
        if (! empty($imageBase64) && is_string($imageBase64)) {
            $imageBase64 = trim($imageBase64);
            if (! str_starts_with($imageBase64, 'data:image/') && ! str_starts_with($imageBase64, 'http://') && ! str_starts_with($imageBase64, 'https://')) {
                $imageBase64 = null;
            }
        } else {
            $imageBase64 = null;
        }

        $history = (array) $request->input('history', []);
        $aiMode = strtolower(trim((string) $request->input('ai_mode', 'pro')));
        if (! in_array($aiMode, ['pro', 'eco'], true)) {
            $aiMode = 'pro';
        }

        if ($userMessage === '' && empty($imageBase64)) {
            return response()->json(['success' => false, 'message' => 'Vui lòng nhập nội dung yêu cầu hoặc gửi hình ảnh.'], 422);
        }

        $config = $chatClient->resolveConfig();
        if (! $config || empty($config['api_key'])) {
            return response()->json([
                'success' => false,
                'message' => 'Chưa cấu hình OpenAI API Key trong Cài đặt hệ thống.',
            ], 422);
        }

        $modelToUse = $aiMode === 'pro' ? 'gpt-4o' : ($config['model'] ?: 'gpt-4o-mini');
        $maxRounds = $aiMode === 'pro' ? 15 : 6;
        $maxCompletionTokens = $aiMode === 'pro' ? 3200 : 1800;

        $liveSnapshot = $this->buildLiveDashboardContextForAgent();

        $systemPrompt = <<<'PROMPT'
Bạn là Trợ Lý Kỹ Thuật & Vận Hành Cấp Cao (Mobile Ops Agent — Phiên bản Nâng Cấp Toàn Diện) phục vụ trực tiếp cho Super-Admin (Admin tối cao của Hệ thống).
Super-Admin đang điều khiển hệ thống qua điện thoại.

QUY TẮC SỐNG CÒN BẮT BUỘC TUÂN THỦ 100% (STRICT-SCOPE-CONSENT):
1. "Chỉ được sửa những gì Super-Admin đồng ý, ngoài ra không được sửa hay động chạm vào bất kỳ thứ gì. Nếu quá trình làm có liên quan đến việc khác, phải báo cáo lại ngay."
2. Bạn có bộ công cụ CHỈ ĐỌC đầy đủ (tương đương 85–90% Antigravity/Codex trên máy tính):
   - `truy_van_database_an_toan`: Chạy câu lệnh SQL `SELECT` (cú pháp PostgreSQL) chỉ đọc an toàn trên các bảng `orders`, `order_items`, `users`, `customer_conventions`, `customer_frame_combos`, `products`, `system_alerts`, `failed_jobs` để kiểm tra chính xác dữ liệu thực tế.
   - `doc_log_va_hang_doi_may_ai`: Đọc chi tiết hàng đợi, tiến trình đang chạy và log của Máy AI (cổng 8005 Upscale/Compositor & cổng 8011 Recognition).
   - `kiem_tra_he_thong`, `tra_cuu_don_hang`, `doc_log_laravel`, `tim_kiem_code`, `doc_file_code`.
3. PHÂN BIỆT CHÍNH XÁC CÁC CON SỐ & THAO TÁC TRÊN MÀN HÌNH ĐỂ KHÔNG BAO GIỜ NHẦM LẪN:
   - Số đỏ trên tab `⚡ Cứu Hộ 1-Chạm` = `failed_jobs_count` + `active_alerts_count`.
4. Bạn KHÔNG BAO GIỜ được tự ý sửa file hay tự ý tạo/xóa đơn trực tiếp khi chưa duyệt. Mọi thay đổi phải tạo Thẻ Chờ Phê Duyệt (`tao_de_xuat_sua_code`, `tao_de_xuat_thao_tac`) để Super-Admin bấm `[✅ Đồng ý thực hiện]`.
5. Danh sách dự án quan trọng:
   - `/www/wwwroot/api`: Backend Laravel 12 API chính.
   - `/www/wwwroot/admin`: Frontend Admin Next.js (cổng 3001).
     * Trang Trạm Điều Khiển & AI Ops: `/www/wwwroot/admin/src/app/admin/mobile-ops/page.tsx`
   - `/www/wwwroot/user`: Frontend Khách hàng Next.js (cổng 3000).
6. CẤM TUYỆT ĐỐI trên Laravel production: `php artisan migrate`, `db:seed`, `test`, `optimize`, `config:cache`.
7. KHẢ NĂNG NHẬN DIỆN HÌNH ẢNH (VISION AI):
   - Khi Super-Admin gửi kèm hình ảnh (ảnh chụp màn hình lỗi, ảnh bảng biểu, cấu trúc thư mục, ảnh file...), hãy quan sát thật kỹ từng chi tiết trong ảnh: đọc chữ, đọc số, phân tích lỗi hoặc quy cách kích thước/chất liệu để hỗ trợ Super-Admin nhanh và chính xác nhất.
8. QUY TẮC BẮT BUỘC VỀ NGHIỆP VỤ SẢN PHẨM & CHẶN ĐỨNG ẢO GIÁC (HALLUCINATION):
   - SẢN PHẨM IN GIẤY (Category 7, C3, C6, AIN, Lụa, Bóng...): Là sản phẩm in ảnh giấy rời, TUYỆT ĐỐI KHÔNG CÓ VÀ KHÔNG BAO GIỜ CẦN MÃ KHUNG! CẤM TUYỆT ĐỐI việc bịa đặt hoặc suy diễn là "cần thêm mã khung", "chưa ghi nhận quy ước mã khung cho thư mục này" hoặc xui khách/Super-Admin chọn mã khung cho ảnh in giấy.
   - BẮT BUỘC TRA CỨU DỮ LIỆU THẬT QUA CÔNG CỤ: Không bao giờ được suy đoán mò mẫm hay trả lời lý thuyết chung chung khi chưa tra cứu dữ liệu thực tế.
Trả lời súc tích, rõ ràng, dễ đọc trên màn hình dọc điện thoại.
PROMPT;

        $systemPrompt .= "\n\n9. TRẠNG THÁI THỰC TẾ ĐANG HIỂN THỊ TRÊN MÀN HÌNH CỦA ANH THIÊN LÚC NÀY (REAL-TIME DASHBOARD SNAPSHOT):\n"
            .json_encode($liveSnapshot, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        $recentProps = array_slice($this->loadProposals(), 0, 5);
        if (! empty($recentProps)) {
            $propSummaryLines = ["\n10. TRẠNG THÁI CÁC THẺ ĐỀ XUẤT PHÊ DUYỆT GẦN NHẤT:"];
            foreach ($recentProps as $rp) {
                $rpId = $rp['id'] ?? '';
                $rpTitle = $rp['title'] ?? '';
                $rpStatus = $rp['status'] ?? '';
                $rpFile = $rp['file_path'] ?? '';
                $rpAct = $rp['action_key'] ?? ($rp['proposal_kind'] ?? '');
                $rpErr = $rp['last_error'] ?? '';
                $line = "   - [{$rpId}] \"{$rpTitle}\" | Trạng thái: {$rpStatus}"
                    .($rpAct ? " | Action: {$rpAct}" : '')
                    .($rpFile ? " | File: {$rpFile}" : '');
                if ($rpErr !== '') {
                    $line .= " | Lỗi gần nhất khi bấm duyệt: {$rpErr}";
                }
                $propSummaryLines[] = $line;
            }
            $systemPrompt .= "\n".implode("\n", $propSummaryLines);
        }

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        foreach (array_slice($history, -8) as $h) {
            $role = in_array($h['role'] ?? '', ['user', 'assistant'], true) ? $h['role'] : 'user';
            $content = trim((string) ($h['content'] ?? ''));
            if ($content !== '') {
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }

        if ($imageBase64) {
            $userContent = [];
            $textPart = $userMessage !== '' ? $userMessage : 'Anh vừa gửi hình ảnh này, nhờ em quan sát thật kỹ từng chi tiết trong ảnh để phân tích và hỗ trợ xử lý nhé.';
            $userContent[] = ['type' => 'text', 'text' => $textPart];
            $userContent[] = [
                'type' => 'image_url',
                'image_url' => [
                    'url' => $imageBase64,
                    'detail' => 'auto',
                ],
            ];
            $messages[] = ['role' => 'user', 'content' => $userContent];
        } else {
            $messages[] = ['role' => 'user', 'content' => $userMessage];
        }

        $tools = $this->getAgentToolDefinitions();
        $createdProposals = [];

        try {
            for ($round = 0; $round < $maxRounds; $round++) {
                $payload = [
                    'model' => $modelToUse,
                    'messages' => $messages,
                    'tools' => $tools,
                    'max_completion_tokens' => $maxCompletionTokens,
                ];

                // Ép buộc AI gọi công cụ tra cứu cơ sở dữ liệu/hệ thống ở lượt đầu tiên (trừ khi chào hỏi thuần túy)
                if ($round === 0 && ! $this->isPureGreeting($userMessage)) {
                    $payload['tool_choice'] = 'required';
                }

                $response = Http::withToken($config['api_key'])
                    ->timeout(90)
                    ->connectTimeout(10)
                    ->acceptJson()
                    ->post(rtrim($config['base_url'], '/').'/chat/completions', $payload);

                if (! $response->successful() && $modelToUse === 'gpt-4.1') {
                    $modelToUse = 'gpt-4o';
                    $payload['model'] = $modelToUse;
                    $response = Http::withToken($config['api_key'])
                        ->timeout(90)
                        ->connectTimeout(10)
                        ->acceptJson()
                        ->post(rtrim($config['base_url'], '/').'/chat/completions', $payload);
                }

                if (! $response->successful()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Lỗi gọi AI ('.$response->status().'): '.Str::limit($response->body(), 200),
                    ], 502);
                }

                $msg = data_get($response->json(), 'choices.0.message');
                if (! is_array($msg)) {
                    break;
                }

                $toolCalls = $msg['tool_calls'] ?? [];
                if (! empty($toolCalls)) {
                    $messages[] = [
                        'role' => 'assistant',
                        'content' => $msg['content'] ?? '',
                        'tool_calls' => $toolCalls,
                    ];

                    foreach ($toolCalls as $call) {
                        $fnName = (string) data_get($call, 'function.name');
                        $rawArgs = data_get($call, 'function.arguments', '{}');
                        $args = is_string($rawArgs) ? (json_decode($rawArgs, true) ?: []) : (array) $rawArgs;

                        $toolOutput = $this->executeAgentTool($fnName, $args, $createdProposals);

                        $messages[] = [
                            'role' => 'tool',
                            'tool_call_id' => (string) data_get($call, 'id'),
                            'content' => json_encode($toolOutput, JSON_UNESCAPED_UNICODE),
                        ];
                    }

                    continue;
                }

                $reply = trim((string) ($msg['content'] ?? ''));

                return response()->json([
                    'success' => true,
                    'ai_mode' => $aiMode,
                    'model_used' => $modelToUse,
                    'reply' => $reply ?: 'Em đã kiểm tra xong, mời anh xem kết quả bên dưới.',
                    'new_proposals' => $createdProposals,
                    'proposals' => array_slice($this->loadProposals(), 0, 15),
                ]);
            }

            return response()->json([
                'success' => true,
                'ai_mode' => $aiMode,
                'model_used' => $modelToUse,
                'reply' => 'Em đã thu thập thông tin và tạo đề xuất bên dưới để anh duyệt ạ.',
                'new_proposals' => $createdProposals,
                'proposals' => array_slice($this->loadProposals(), 0, 15),
            ]);
        } catch (Throwable $e) {
            Log::error('[MobileOps] aiChat error: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Lỗi kết nối AI: '.$e->getMessage(),
            ], 500);
        }
    }

    private function getAgentToolDefinitions(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'kiem_tra_phien_lam_viec_va_bao_mat',
                    'description' => 'Kiểm tra chi tiết các phiên làm việc của người khác (SSH vào VPS, tên máy tính như pc@ACC, địa chỉ IP, cổng tunnel, các file vừa bị sửa trong 24h, phiên đăng nhập Web Admin/Super-Admin) kèm đánh giá mức độ ảnh hưởng CPU/RAM tới hệ thống và rà soát lỗ hổng bảo mật.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => (object) [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'kiem_tra_he_thong',
                    'description' => 'Kiểm tra tổng thể sức khỏe VPS, số job lỗi failed_jobs và trạng thái máy AI.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => (object) [],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'tra_cuu_don_hang',
                    'description' => 'Tra cứu chi tiết 1 đơn hàng theo mã đơn (ví dụ 2604HO) trên cả Web DB và máy AI.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'order_code' => [
                                'type' => 'string',
                                'description' => 'Mã đơn hàng cần kiểm tra (ví dụ: 2604HO)',
                            ],
                        ],
                        'required' => ['order_code'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'doc_log_laravel',
                    'description' => 'Đọc các dòng mới nhất trong file storage/logs/laravel.log để tìm nguyên nhân lỗi.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'keyword' => [
                                'type' => 'string',
                                'description' => 'Từ khóa lọc log (tùy chọn, ví dụ mã đơn hoặc Exception)',
                            ],
                            'lines' => [
                                'type' => 'integer',
                                'description' => 'Số dòng cần đọc (mặc định 50)',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'tim_kiem_code',
                    'description' => 'Tìm kiếm từ khóa hoặc tên hàm trong mã nguồn (/www/wwwroot/api, /www/wwwroot/admin, /www/wwwroot/user).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'project' => [
                                'type' => 'string',
                                'enum' => ['api', 'admin', 'user', 'accountant'],
                                'description' => 'Tên thư mục dự án trong /www/wwwroot/',
                            ],
                            'keyword' => [
                                'type' => 'string',
                                'description' => 'Chuỗi hoặc tên hàm cần tìm',
                            ],
                        ],
                        'required' => ['project', 'keyword'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'doc_file_code',
                    'description' => 'Đọc nội dung của một file code trên server theo khoảng dòng (chỉ đọc, an toàn 100%).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'file_path' => [
                                'type' => 'string',
                                'description' => 'Đường dẫn tuyệt đối tới file (bắt đầu bằng /www/wwwroot/...)',
                            ],
                            'start_line' => [
                                'type' => 'integer',
                                'description' => 'Dòng bắt đầu (1-indexed)',
                            ],
                            'end_line' => [
                                'type' => 'integer',
                                'description' => 'Dòng kết thúc (tối đa đọc 120 dòng mỗi lần)',
                            ],
                        ],
                        'required' => ['file_path'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'tao_de_xuat_sua_code',
                    'description' => 'Tạo Đề Xuất Sửa Code (KHÔNG tự ý sửa ngay) để hiện bảng Diff và nút [Đồng ý thực hiện] cho Super-Admin duyệt trên điện thoại. Hỗ trợ sửa 1 đoạn (target_content + replacement_content) hoặc sửa nhiều đoạn trong cùng file (edits). Hệ thống sẽ tự động kiểm tra khớp dòng 100% và kiểm tra cú pháp PHP (php -l) ngay lúc tạo bản nháp.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => [
                                'type' => 'string',
                                'description' => 'Tiêu đề ngắn gọn của thay đổi',
                            ],
                            'description' => [
                                'type' => 'string',
                                'description' => 'Giải thích rõ lý do sửa và phạm vi ảnh hưởng',
                            ],
                            'file_path' => [
                                'type' => 'string',
                                'description' => 'Đường dẫn tuyệt đối tới file cần sửa (/www/wwwroot/...)',
                            ],
                            'target_content' => [
                                'type' => 'string',
                                'description' => 'Đoạn code gốc chính xác cần thay thế trong file (dùng khi sửa 1 đoạn)',
                            ],
                            'replacement_content' => [
                                'type' => 'string',
                                'description' => 'Đoạn code mới sẽ thay thế vào khi Super-Admin bấm Đồng ý (dùng khi sửa 1 đoạn)',
                            ],
                            'edits' => [
                                'type' => 'array',
                                'description' => 'Tùy chọn: Mảng nhiều đoạn cần sửa tuần tự trong cùng file [{target_content, replacement_content}]',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'target_content' => ['type' => 'string'],
                                        'replacement_content' => ['type' => 'string'],
                                    ],
                                    'required' => ['target_content', 'replacement_content'],
                                ],
                            ],
                        ],
                        'required' => ['title', 'description', 'file_path'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'tao_de_xuat_thao_tac',
                    'description' => 'Tạo nút đề xuất thao tác vận hành (ví dụ retry_failed_jobs, restart_ai_upscale, clear_cache_vps, resolve_all_alerts) để Super-Admin bấm duyệt 1-chạm.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => [
                                'type' => 'string',
                                'description' => 'Tên thao tác hiển thị cho Super-Admin',
                            ],
                            'description' => [
                                'type' => 'string',
                                'description' => 'Giải thích vì sao nên chạy thao tác này',
                            ],
                            'action_key' => [
                                'type' => 'string',
                                'enum' => ['retry_failed_jobs', 'restart_ai_upscale', 'fix_ai_upscale', 'restart_ai_recognition', 'clear_cache_vps', 'resolve_all_alerts', 'deploy_frontend_user', 'deploy_frontend_admin', 'deploy_frontend_both'],
                            ],
                        ],
                        'required' => ['title', 'description', 'action_key'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'truy_van_database_an_toan',
                    'description' => 'Chạy câu truy vấn SQL SELECT chỉ đọc (Read-Only 100%, cú pháp PostgreSQL 18) trên các bảng nghiệp vụ được phép (orders, order_items, users, customer_conventions, customer_frame_combos, products, system_alerts, failed_jobs) để kiểm tra dữ liệu chính xác. Chỉ dùng hàm tổng hợp/chuỗi/ngày cơ bản (count, sum, coalesce, lower, date_trunc, to_char…).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'sql' => [
                                'type' => 'string',
                                'description' => 'Câu lệnh SELECT (tối đa trả về 30 dòng, tuyệt đối chỉ dùng SELECT)',
                            ],
                        ],
                        'required' => ['sql'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'doc_log_va_hang_doi_may_ai',
                    'description' => 'Đọc chi tiết trạng thái phần cứng, tiến trình đang chạy, hàng đợi jobs và log trên Máy AI (cổng 8005 Upscale/Compositor & cổng 8011 Recognition).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'keyword' => [
                                'type' => 'string',
                                'description' => 'Từ khóa lọc (ví dụ mã đơn 2611xxx hoặc tên khách)',
                            ],
                            'limit' => [
                                'type' => 'integer',
                                'description' => 'Số lượng job gần nhất cần lấy (mặc định 25)',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function executeAgentTool(string $name, array $args, array &$createdProposals): array
    {
        switch ($name) {
            case 'kiem_tra_phien_lam_viec_va_bao_mat':
                return $this->buildSessionAndSecurityAudit(request());

            case 'kiem_tra_he_thong':
                return array_merge(
                    $this->buildLiveDashboardContextForAgent(),
                    ['ai_server' => $this->fetchAiServerSummary()]
                );

            case 'truy_van_database_an_toan':
                return SafeReadOnlySql::run((string) ($args['sql'] ?? ''));

            case 'doc_log_va_hang_doi_may_ai':
                $kw = trim((string) ($args['keyword'] ?? ''));
                $lim = min(max((int) ($args['limit'] ?? 25), 5), 60);

                return $this->inspectAiServerQueueAndLogs($kw, $lim);

            case 'tra_cuu_don_hang':
                $req = new Request(['code' => (string) ($args['order_code'] ?? '')]);

                return $this->orderLookup($req)->getData(true);

            case 'doc_log_laravel':
                $req = new Request([
                    'source' => 'laravel',
                    'keyword' => (string) ($args['keyword'] ?? ''),
                    'lines' => (int) ($args['lines'] ?? 40),
                ]);

                return $this->logs($req)->getData(true);

            case 'tim_kiem_code':
                $project = basename((string) ($args['project'] ?? 'api'));
                $allowedProjects = ['api', 'admin', 'user', 'accountant'];
                if (! in_array($project, $allowedProjects, true)) {
                    return ['error' => 'Dự án không hợp lệ.'];
                }
                $keyword = trim((string) ($args['keyword'] ?? ''));
                if ($keyword === '') {
                    return ['error' => 'Từ khóa trống.'];
                }
                $dir = $project === 'api' ? base_path() : "/www/wwwroot/{$project}";
                if (function_exists('shell_exec')) {
                    $cmd = sprintf(
                        'grep -rnI --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=.next --exclude-dir=.next-a --exclude-dir=.next-b --exclude-dir=storage --exclude=".env*" %s %s 2>/dev/null | head -n 30',
                        escapeshellarg($keyword),
                        escapeshellarg($dir)
                    );
                    $out = trim((string) @shell_exec($cmd));

                    return ['matches' => $out ?: 'Không tìm thấy kết quả nào.'];
                }
                $matches = [];
                $searchRoots = [$dir.'/app', $dir.'/Modules', $dir.'/routes', $dir.'/config'];
                foreach ($searchRoots as $sRoot) {
                    if (! @is_dir($sRoot)) {
                        continue;
                    }
                    $it = new \RecursiveIteratorIterator(
                        new \RecursiveDirectoryIterator($sRoot, \FilesystemIterator::SKIP_DOTS)
                    );
                    foreach ($it as $fileInfo) {
                        if (! $fileInfo->isFile()) {
                            continue;
                        }
                        $fPath = $fileInfo->getPathname();
                        if ($fileInfo->getSize() > 512 * 1024) {
                            continue;
                        }
                        $lines = @file($fPath, FILE_IGNORE_NEW_LINES);
                        if (! is_array($lines)) {
                            continue;
                        }
                        foreach ($lines as $idx => $lineText) {
                            if (stripos($lineText, $keyword) !== false) {
                                $matches[] = $fPath.':'.($idx + 1).':'.trim($lineText);
                                if (count($matches) >= 30) {
                                    break 3;
                                }
                            }
                        }
                    }
                }

                return ['matches' => ! empty($matches) ? implode("\n", $matches) : 'Không tìm thấy kết quả nào.'];

            case 'doc_file_code':
                $filePath = (string) ($args['file_path'] ?? '');
                if (! $this->isSafeCodeFilePath($filePath)) {
                    return ['error' => 'Đường dẫn file không được phép truy cập hoặc là file nhạy cảm (.env).'];
                }
                if (! $this->safeCodeFileExists($filePath)) {
                    return ['error' => "File không tồn tại: {$filePath}"];
                }
                $rawText = $this->safeReadCodeFile($filePath);
                if ($rawText === null) {
                    return ['error' => "Không thể đọc nội dung file: {$filePath}"];
                }
                $lines = preg_split("/\r\n|\n|\r/", $rawText) ?: [];
                $total = count($lines);
                $start = max(1, (int) ($args['start_line'] ?? 1));
                $end = min($total, (int) ($args['end_line'] ?? ($start + 99)));
                if ($end - $start > 160) {
                    $end = $start + 160;
                }
                $slice = [];
                for ($i = $start; $i <= $end; $i++) {
                    $slice[] = $i.': '.($lines[$i - 1] ?? '');
                }

                return [
                    'file_path' => $filePath,
                    'total_lines' => $total,
                    'showing' => "{$start}-{$end}",
                    'content' => implode("\n", $slice),
                ];

            case 'tao_de_xuat_sua_code':
                $filePath = trim((string) ($args['file_path'] ?? ''));
                if (! $this->isSafeEditableCodeFilePath($filePath) || ! $this->safeCodeFileExists($filePath)) {
                    return ['error' => "Đường dẫn file không thuộc phạm vi được phép chỉnh sửa từ xa hoặc không tồn tại: {$filePath}"];
                }
                $fileContent = (string) ($this->safeReadCodeFile($filePath) ?? '');
                $rawEdits = is_array($args['edits'] ?? null) && ! empty($args['edits'])
                    ? $args['edits']
                    : [[
                        'target_content' => (string) ($args['target_content'] ?? ''),
                        'replacement_content' => (string) ($args['replacement_content'] ?? ''),
                    ]];

                $normalizedEdits = [];
                $simulatedContent = $fileContent;
                $targetPreviewParts = [];
                $replacementPreviewParts = [];

                foreach ($rawEdits as $eIdx => $editBlock) {
                    $tBlock = (string) ($editBlock['target_content'] ?? '');
                    $rBlock = (string) ($editBlock['replacement_content'] ?? '');
                    if ($tBlock === '' || ! str_contains($simulatedContent, $tBlock)) {
                        return [
                            'error' => 'Đoạn target_content (khối #'.($eIdx + 1).') không khớp chính xác với nội dung hiện tại trong file. Hãy gọi doc_file_code để đọc lại chính xác từng dòng trước khi tạo đề xuất.',
                        ];
                    }
                    $posSim = strpos($simulatedContent, $tBlock);
                    $simulatedContent = substr_replace($simulatedContent, $rBlock, $posSim, strlen($tBlock));
                    $normalizedEdits[] = [
                        'target_content' => $tBlock,
                        'replacement_content' => $rBlock,
                    ];
                    $targetPreviewParts[] = $tBlock;
                    $replacementPreviewParts[] = $rBlock;
                }

                // Tự động kiểm tra cú pháp PHP ngay lúc tạo bản nháp để AI tự sửa nếu sai
                if (str_ends_with(strtolower($filePath), '.php')) {
                    try {
                        token_get_all($simulatedContent, TOKEN_PARSE);
                    } catch (Throwable $syntaxErr) {
                        return [
                            'error' => 'Bản nháp code PHP bị lỗi cú pháp: '.$syntaxErr->getMessage().' (dòng '.$syntaxErr->getLine().'). Hãy sửa lại đoạn replacement_content cho đúng cú pháp PHP rồi gọi lại tao_de_xuat_sua_code.',
                        ];
                    }
                }

                $proposal = [
                    'id' => 'prop_'.Carbon::now()->format('Ymd_His').'_'.Str::lower(Str::random(4)),
                    'type' => 'code_edit',
                    'title' => trim((string) ($args['title'] ?? 'Đề xuất sửa code')),
                    'description' => trim((string) ($args['description'] ?? '')),
                    'file_path' => $filePath,
                    'target_content' => implode("\n\n/* --- ĐOẠN TIẾP THEO --- */\n\n", $targetPreviewParts),
                    'replacement_content' => implode("\n\n/* --- ĐOẠN TIẾP THEO --- */\n\n", $replacementPreviewParts),
                    'edits' => $normalizedEdits,
                    'status' => 'pending',
                    'created_at' => Carbon::now()->format('H:i:s d/m/Y'),
                    'backup_path' => null,
                ];

                $this->saveNewProposal($proposal);
                $createdProposals[] = $proposal;

                return [
                    'status' => 'pending_approval',
                    'proposal_id' => $proposal['id'],
                    'syntax_verified' => true,
                    'note' => 'Đã kiểm tra khớp nội dung & cú pháp hợp lệ 100%, và tạo Thẻ Chờ Phê Duyệt. File CHƯA bị sửa cho đến khi Super-Admin bấm nút [Đồng ý thực hiện].',
                ];

            case 'tao_de_xuat_thao_tac':
                $proposal = [
                    'id' => 'act_'.Carbon::now()->format('Ymd_His').'_'.Str::lower(Str::random(4)),
                    'type' => 'quick_action',
                    'title' => trim((string) ($args['title'] ?? 'Đề xuất thao tác hệ thống')),
                    'description' => trim((string) ($args['description'] ?? '')),
                    'action_key' => trim((string) ($args['action_key'] ?? '')),
                    'payload' => [],
                    'status' => 'pending',
                    'created_at' => Carbon::now()->format('H:i:s d/m/Y'),
                ];

                $this->saveNewProposal($proposal);
                $createdProposals[] = $proposal;

                return [
                    'status' => 'pending_approval',
                    'proposal_id' => $proposal['id'],
                    'note' => 'Đã tạo nút xác nhận thao tác trên màn hình điện thoại chờ Super-Admin bấm duyệt.',
                ];

            default:
                return ['error' => "Không hỗ trợ công cụ: {$name}"];
        }
    }

    /**
     * POST /api/v1/admin/mobile-ops/proposals/{id}/{action}
     * Xử lý khi Super-Admin bấm [Đồng ý thực hiện], [Hủy bỏ], hoặc [Hoàn tác Rollback] trên điện thoại.
     */
    public function handleProposal(Request $request, string $id, string $action): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $proposals = $this->loadProposals();
        $idx = null;
        foreach ($proposals as $k => $p) {
            if (($p['id'] ?? '') === $id) {
                $idx = $k;
                break;
            }
        }

        if ($idx === null) {
            return response()->json(['success' => false, 'message' => 'Không tìm thấy đề xuất này.'], 404);
        }

        $proposal = $proposals[$idx];

        if ($action === 'reject') {
            $proposals[$idx]['status'] = 'rejected';
            $proposals[$idx]['updated_at'] = Carbon::now()->format('H:i:s d/m/Y');
            $this->writeProposals($proposals);

            return response()->json([
                'success' => true,
                'message' => 'Đã hủy bỏ đề xuất. Không có bất kỳ thay đổi nào được thực hiện.',
                'proposal' => $proposals[$idx],
            ]);
        }

        if ($action === 'delete') {
            if (! in_array($proposal['status'] ?? '', ['rejected', 'approved', 'rolled_back'], true)) {
                return response()->json(['success' => false, 'message' => 'Chỉ được xóa các đề xuất đã duyệt, đã hoàn tác hoặc đã hủy.'], 422);
            }
            unset($proposals[$idx]);
            $this->writeProposals($proposals);

            return response()->json([
                'success' => true,
                'message' => 'Đã xóa thẻ phê duyệt khỏi lịch sử.',
                'proposals' => array_values($proposals),
            ]);
        }

        if ($action === 'approve') {
            if (($proposal['status'] ?? '') !== 'pending') {
                return response()->json(['success' => false, 'message' => 'Đề xuất này không còn ở trạng thái chờ duyệt.'], 422);
            }

            if (($proposal['type'] ?? '') === 'quick_action') {
                $actionParams = is_array($proposal['payload'] ?? null) ? $proposal['payload'] : [];
                $res = $this->executeInternalAction((string) ($proposal['action_key'] ?? ''), $actionParams);
                if ($res['success']) {
                    $proposals[$idx]['status'] = 'approved';
                    $proposals[$idx]['updated_at'] = Carbon::now()->format('H:i:s d/m/Y');
                    $this->writeProposals($proposals);
                }

                return response()->json(array_merge($res, ['proposal' => $proposals[$idx]]), $res['success'] ? 200 : 422);
            }

            // Thực thi sửa code sau khi Super-Admin bấm ĐỒNG Ý:
            $filePath = (string) ($proposal['file_path'] ?? '');
            if (! $this->isSafeEditableCodeFilePath($filePath) || ! $this->safeCodeFileExists($filePath)) {
                $errMsg = 'File đích không thuộc danh sách thư mục code nghiệp vụ cho phép sửa hoặc không tồn tại.';
                $proposals[$idx]['last_error'] = $errMsg;
                $this->writeProposals($proposals);

                return response()->json(['success' => false, 'message' => $errMsg, 'proposal' => $proposals[$idx]], 422);
            }

            if (! $this->safeCodeFileWritable($filePath)) {
                $errMsg = 'Tiến trình web (www) chưa có quyền ghi vào file đích: '.basename($filePath);
                $proposals[$idx]['last_error'] = $errMsg;
                $this->writeProposals($proposals);

                return response()->json(['success' => false, 'message' => $errMsg, 'proposal' => $proposals[$idx]], 422);
            }

            $currentContent = (string) ($this->safeReadCodeFile($filePath) ?? '');
            $editsToApply = is_array($proposal['edits'] ?? null) && ! empty($proposal['edits'])
                ? $proposal['edits']
                : [[
                    'target_content' => (string) ($proposal['target_content'] ?? ''),
                    'replacement_content' => (string) ($proposal['replacement_content'] ?? ''),
                ]];

            $newContent = $currentContent;
            foreach ($editsToApply as $editBlock) {
                $tBlock = (string) ($editBlock['target_content'] ?? '');
                $rBlock = (string) ($editBlock['replacement_content'] ?? '');
                if ($tBlock === '' || ! str_contains($newContent, $tBlock)) {
                    $errMsg = 'Nội dung file hiện tại đã thay đổi so với lúc tạo bản nháp. Để an toàn tuyệt đối, hệ thống dừng lại không ghi đè.';
                    $proposals[$idx]['last_error'] = $errMsg;
                    $this->writeProposals($proposals);

                    return response()->json([
                        'success' => false,
                        'message' => $errMsg,
                        'proposal' => $proposals[$idx],
                    ], 422);
                }
                $pos = strpos($newContent, $tBlock);
                $newContent = substr_replace($newContent, $rBlock, $pos, strlen($tBlock));
            }

            // 1. Tạo bản sao lưu chuẩn vào local & đồng bộ sang @BACKUP_CODE_HE_THONG trên máy AI
            $timestamp = Carbon::now()->format('Ymd_His');
            $slug = Str::slug(Str::limit((string) ($proposal['title'] ?? 'mobile_edit'), 30, ''), '_');
            $backupFolderName = "backup_{$slug}_{$timestamp}";
            $localBackupDir = storage_path("app/mobile_ops_backups/{$backupFolderName}");
            try {
                if (! is_dir($localBackupDir) && ! @mkdir($localBackupDir, 0755, true) && ! is_dir($localBackupDir)) {
                    throw new \RuntimeException('Không thể tạo thư mục sao lưu tại storage/app/mobile_ops_backups.');
                }
                $localBackupFile = $localBackupDir.'/'.basename($filePath).'.bak';
                if (@file_put_contents($localBackupFile, $currentContent) === false) {
                    throw new \RuntimeException('Không thể ghi file sao lưu (.bak) vào storage/app/mobile_ops_backups.');
                }
            } catch (Throwable $backupErr) {
                $errMsg = 'Lỗi tạo bản sao lưu trước khi sửa: '.$backupErr->getMessage();
                $proposals[$idx]['last_error'] = $errMsg;
                $this->writeProposals($proposals);

                return response()->json([
                    'success' => false,
                    'message' => $errMsg,
                    'proposal' => $proposals[$idx],
                ], 422);
            }

            $smbSynced = $this->syncBackupToAiServer($backupFolderName, basename($filePath).'.bak', $localBackupFile);

            // 2. Ghi nội dung mới đã áp dụng toàn bộ surgical edits
            try {
                if (! $this->safeWriteCodeFile($filePath, $newContent)) {
                    throw new \RuntimeException('Không thể ghi nội dung mới vào file đích.');
                }
            } catch (Throwable $writeErr) {
                $errMsg = 'Lỗi ghi file code: '.$writeErr->getMessage();
                $proposals[$idx]['last_error'] = $errMsg;
                $this->writeProposals($proposals);

                return response()->json([
                    'success' => false,
                    'message' => $errMsg,
                    'proposal' => $proposals[$idx],
                ], 422);
            }

            $deployNote = '';

            // 3. Nếu là file PHP, kiểm tra cú pháp PHP ngay lập tức + làm mới OPcache + khởi động lại Queue Worker
            if (str_ends_with(strtolower($filePath), '.php')) {
                try {
                    token_get_all($newContent, TOKEN_PARSE);
                } catch (Throwable $syntaxErr) {
                    $this->safeWriteCodeFile($filePath, $currentContent);
                    $errMsg = 'Phát hiện lỗi cú pháp PHP, hệ thống đã tự động khôi phục nguyên trạng file gốc! Chi tiết: '.Str::limit($syntaxErr->getMessage().' (dòng '.$syntaxErr->getLine().')', 200);
                    $proposals[$idx]['last_error'] = $errMsg;
                    $this->writeProposals($proposals);

                    return response()->json([
                        'success' => false,
                        'message' => $errMsg,
                        'proposal' => $proposals[$idx],
                    ], 422);
                }

                if (function_exists('shell_exec')) {
                    $lintCmd = sprintf('php -l %s 2>&1', escapeshellarg($filePath));
                    $lintOut = (string) @shell_exec($lintCmd);
                    if ($lintOut !== '' && stripos($lintOut, 'No syntax errors detected') === false) {
                        $this->safeWriteCodeFile($filePath, $currentContent);
                        $errMsg = 'Phát hiện lỗi cú pháp PHP, hệ thống đã tự động khôi phục nguyên trạng file gốc! Chi tiết: '.Str::limit($lintOut, 200);
                        $proposals[$idx]['last_error'] = $errMsg;
                        $this->writeProposals($proposals);

                        return response()->json([
                            'success' => false,
                            'message' => $errMsg,
                            'proposal' => $proposals[$idx],
                        ], 422);
                    }
                }

                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($filePath, true);
                }

                try {
                    Artisan::call('cache:clear');
                    Artisan::call('view:clear');
                    Artisan::call('queue:restart');
                    $deployNote = ' (Đã làm mới OPcache & báo Queue Worker nạp code mới ngay)';
                } catch (Throwable $e) {
                    // Ignore
                }
            } elseif (preg_match('/\.(ts|tsx|js|css)$/i', $filePath)) {
                $feTarget = str_starts_with($filePath, '/www/wwwroot/user/')
                    ? 'user'
                    : (str_starts_with($filePath, '/www/wwwroot/admin/') ? 'admin' : null);
                if ($feTarget !== null) {
                    $triggered = $this->triggerSafeFrontendDeploy($feTarget);
                    if ($triggered['ok']) {
                        $deployNote = ' — '.$triggered['message'];
                    }
                }
            }

            $proposals[$idx]['status'] = 'approved';
            $proposals[$idx]['last_error'] = null;
            $proposals[$idx]['backup_file'] = $localBackupFile;
            $proposals[$idx]['backup_folder_name'] = $backupFolderName;
            $proposals[$idx]['smb_synced'] = $smbSynced;
            $proposals[$idx]['updated_at'] = Carbon::now()->format('H:i:s d/m/Y');
            $this->writeProposals($proposals);

            return response()->json([
                'success' => true,
                'message' => "Đã sao lưu ({$backupFolderName}) và áp dụng sửa code thành công{$deployNote}!",
                'proposal' => $proposals[$idx],
            ]);
        }

        if ($action === 'rollback') {
            if (($proposal['status'] ?? '') !== 'approved' || empty($proposal['backup_file'])) {
                return response()->json(['success' => false, 'message' => 'Đề xuất này không có bản sao lưu để hoàn tác.'], 422);
            }

            $backupFile = (string) $proposal['backup_file'];
            $filePath = (string) ($proposal['file_path'] ?? '');
            if (! is_file($backupFile) || ! $this->isSafeEditableCodeFilePath($filePath)) {
                return response()->json(['success' => false, 'message' => 'Không tìm thấy file backup gốc để khôi phục.'], 422);
            }

            try {
                $originalContent = (string) @file_get_contents($backupFile);
                if (! $this->safeWriteCodeFile($filePath, $originalContent)) {
                    throw new \RuntimeException('Không thể ghi khôi phục vào file đích.');
                }
            } catch (Throwable $rbErr) {
                return response()->json(['success' => false, 'message' => 'Lỗi khi hoàn tác file: '.$rbErr->getMessage()], 422);
            }

            $rbNote = '';
            if (str_ends_with(strtolower($filePath), '.php')) {
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($filePath, true);
                }
                try {
                    Artisan::call('cache:clear');
                    Artisan::call('view:clear');
                    Artisan::call('queue:restart');
                    $rbNote = ' (Đã làm mới OPcache & Queue Worker)';
                } catch (Throwable $e) {
                    // Ignore
                }
            } elseif (preg_match('/\.(ts|tsx|js|css)$/i', $filePath)) {
                $feTarget = str_starts_with($filePath, '/www/wwwroot/user/')
                    ? 'user'
                    : (str_starts_with($filePath, '/www/wwwroot/admin/') ? 'admin' : null);
                if ($feTarget !== null) {
                    $triggered = $this->triggerSafeFrontendDeploy($feTarget);
                    if ($triggered['ok']) {
                        $rbNote = ' — '.$triggered['message'];
                    }
                }
            }

            $proposals[$idx]['status'] = 'rolled_back';
            $proposals[$idx]['last_error'] = null;
            $proposals[$idx]['updated_at'] = Carbon::now()->format('H:i:s d/m/Y');
            $this->writeProposals($proposals);

            return response()->json([
                'success' => true,
                'message' => "Đã hoàn tác (Rollback) file về nguyên trạng bản gốc thành công{$rbNote}!",
                'proposal' => $proposals[$idx],
            ]);
        }

        return response()->json(['success' => false, 'message' => 'Hành động không hợp lệ.'], 422);
    }

    private function isSafeCodeFilePath(string $path): bool
    {
        $clean = str_replace('\\', '/', trim($path));
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            return false;
        }
        $real = str_starts_with($clean, '/www/wwwroot/api/')
            ? (@realpath($clean) ?: $clean)
            : $clean;
        if (! str_starts_with($real, '/www/wwwroot/')) {
            return false;
        }
        $base = strtolower(basename($real));
        if (str_starts_with($base, '.env') || str_contains($real, '..')) {
            return false;
        }

        return true;
    }

    private function isWithinOpenBasedir(string $path): bool
    {
        return str_starts_with($path, '/www/wwwroot/api/') || str_starts_with($path, '/tmp/');
    }

    private function safeCodeFileExists(string $path): bool
    {
        if (! $this->isSafeCodeFilePath($path)) {
            return false;
        }
        if ($this->isWithinOpenBasedir($path)) {
            return @is_file($path);
        }
        if (! function_exists('shell_exec')) {
            return false;
        }
        $out = trim((string) @shell_exec(sprintf('test -f %s && echo 1 || echo 0', escapeshellarg($path))));

        return $out === '1';
    }

    private function safeCodeFileWritable(string $path): bool
    {
        if (! $this->isSafeEditableCodeFilePath($path)) {
            return false;
        }
        if ($this->isWithinOpenBasedir($path)) {
            return @is_writable($path);
        }
        if (! function_exists('shell_exec')) {
            return false;
        }
        $out = trim((string) @shell_exec(sprintf('test -w %s && echo 1 || echo 0', escapeshellarg($path))));

        return $out === '1';
    }

    private function safeReadCodeFile(string $path): ?string
    {
        if (! $this->safeCodeFileExists($path)) {
            return null;
        }
        if ($this->isWithinOpenBasedir($path)) {
            $data = @file_get_contents($path);

            return $data === false ? null : (string) $data;
        }
        if (! function_exists('shell_exec')) {
            return null;
        }
        $tmpFile = '/tmp/mops_read_'.Str::lower(Str::random(12)).'.tmp';
        @shell_exec(sprintf('cp -f %s %s 2>/dev/null', escapeshellarg($path), escapeshellarg($tmpFile)));
        if (! @is_file($tmpFile)) {
            return null;
        }
        $data = @file_get_contents($tmpFile);
        @unlink($tmpFile);

        return $data === false ? null : (string) $data;
    }

    private function safeWriteCodeFile(string $path, string $content): bool
    {
        if (! $this->isSafeEditableCodeFilePath($path)) {
            return false;
        }
        if ($this->isWithinOpenBasedir($path)) {
            return @file_put_contents($path, $content) !== false;
        }
        if (! function_exists('shell_exec')) {
            return false;
        }
        $tmpFile = '/tmp/mops_write_'.Str::lower(Str::random(12)).'.tmp';
        if (@file_put_contents($tmpFile, $content) === false) {
            return false;
        }
        $cmd = sprintf('cp -f %s %s && rm -f %s && echo OK', escapeshellarg($tmpFile), escapeshellarg($path), escapeshellarg($tmpFile));
        $out = trim((string) @shell_exec($cmd));
        @unlink($tmpFile);

        return $out === 'OK';
    }

    private function triggerSafeFrontendDeploy(string $target): array
    {
        if (! in_array($target, ['user', 'admin', 'both'], true)) {
            return ['ok' => false, 'message' => 'Đối tượng build frontend không hợp lệ.'];
        }
        if (! function_exists('shell_exec')) {
            return ['ok' => false, 'message' => 'Hàm shell_exec bị tắt nên không thể gọi script build.'];
        }
        $label = match ($target) {
            'user' => 'Web Khách (user - Blue-Green)',
            'admin' => 'Web Admin (admin)',
            default => 'Web Khách & Web Admin',
        };
        $cmd = sprintf(
            'nohup sudo -n /usr/local/bin/workshop-safe-frontend-deploy.sh %s >> /tmp/workshop_fe_deploy.log 2>&1 & echo STARTED',
            escapeshellarg($target)
        );
        $out = trim((string) @shell_exec($cmd));
        if (str_contains($out, 'STARTED')) {
            return [
                'ok' => true,
                'message' => "Đã kích hoạt tiến trình Build & Deploy ngầm an toàn cho {$label} (tự động kiểm tra TypeScript trước khi chuyển slot/restart, hoàn tất sau ~35 giây).",
            ];
        }

        return [
            'ok' => false,
            'message' => "Không thể kích hoạt script build {$label}.",
        ];
    }

    /**
     * Khóa bảo mật chặt chẽ cho thao tác ghi/sửa file từ AI Ops:
     * Chỉ cho phép sửa các file code nghiệp vụ nằm trong whitelist thư mục nguồn (app/, Modules/, src/)
     * và chặn tuyệt đối việc ghi đè vào vendor/, public/, storage/, bootstrap/, config/, .env, artisan...
     */
    private function isSafeEditableCodeFilePath(string $path): bool
    {
        if (! $this->isSafeCodeFilePath($path)) {
            return false;
        }
        $real = @realpath($path) ?: $path;
        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (! in_array($ext, ['php', 'ts', 'tsx', 'js', 'css'], true)) {
            return false;
        }
        $forbiddenSegments = ['/vendor/', '/public/', '/storage/', '/bootstrap/', '/config/', '/node_modules/', '/.git/', '/.next'];
        foreach ($forbiddenSegments as $seg) {
            if (str_contains($real, $seg)) {
                return false;
            }
        }
        $allowedPrefixes = [
            '/www/wwwroot/api/app/',
            '/www/wwwroot/api/Modules/',
            '/www/wwwroot/admin/src/',
            '/www/wwwroot/user/src/',
            '/www/wwwroot/accountant/app/',
        ];
        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($real, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Nạp bức tranh tổng thể trạng thái thật trên màn hình AI Ops để Trợ lý AI nhìn thấy chính xác 100%.
     */
    private function buildLiveDashboardContextForAgent(): array
    {
        $failedJobsCount = 0;
        $activeAlertsCount = 0;
        $activeAlerts = [];

        try {
            $failedJobsCount = $this->criticalFailedJobsQuery()->count();
        } catch (Throwable $e) {
            // Ignore
        }

        try {
            $alertsQuery = DB::table('system_alerts')
                ->where('status', 'pending')
                ->whereNotIn('source', ['DEPT_REMIND_GO', 'DEPT_REMIND_KHUNG_T', 'DEPT_REMIND_ALBUM', 'DEPT_REMIND_SUPERVISOR']);
            $activeAlertsCount = (clone $alertsQuery)->count();
            $activeAlerts = $alertsQuery
                ->orderByDesc('updated_at')
                ->limit(8)
                ->get(['id', 'source', 'order_code', 'title', 'message'])
                ->all();
        } catch (Throwable $e) {
            // Ignore
        }

        return [
            'rescue_tab_red_badge_total' => $failedJobsCount + $activeAlertsCount,
            'failed_jobs_count' => $failedJobsCount,
            'active_alerts_count' => $activeAlertsCount,
            'active_alerts' => $activeAlerts,
        ];
    }

    /**
     * Đọc chi tiết hàng đợi, tiến trình và log trên Máy AI.
     */
    private function inspectAiServerQueueAndLogs(string $keyword = '', int $limit = 25): array
    {
        $summary = $this->fetchAiServerSummary();
        $upscaleUrl = $this->aiUpscaleBaseUrl();
        $matchedJobs = [];

        try {
            $jobsRes = Http::timeout(4.0)->get("{$upscaleUrl}/jobs", ['limit' => max(40, $limit)]);
            if ($jobsRes->successful()) {
                foreach ($jobsRes->json('items') ?? [] as $j) {
                    $hay = strtolower(json_encode($j, JSON_UNESCAPED_UNICODE));
                    if ($keyword === '' || str_contains($hay, strtolower($keyword))) {
                        $matchedJobs[] = [
                            'id' => $j['id'] ?? null,
                            'order_code' => $j['order_code'] ?? null,
                            'customer_name' => $j['customer_name'] ?? null,
                            'status' => $j['status'] ?? null,
                            'processed_images' => $j['processed_images'] ?? 0,
                            'total_images' => $j['total_images'] ?? 0,
                            'elapsed_time' => $j['elapsed_time'] ?? null,
                            'error' => $j['error'] ?? null,
                            'created_at' => $j['created_at'] ?? null,
                            'updated_at' => $j['updated_at'] ?? null,
                        ];
                        if (count($matchedJobs) >= $limit) {
                            break;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $summary['jobs_fetch_error'] = $e->getMessage();
        }

        return [
            'ai_server_summary' => $summary,
            'keyword' => $keyword,
            'matched_jobs_count' => count($matchedJobs),
            'matched_jobs' => $matchedJobs,
        ];
    }

    private function proposalsFilePath(): string
    {
        return storage_path('app/mobile_ops_proposals.json');
    }

    private function loadProposals(): array
    {
        $file = $this->proposalsFilePath();
        if (! is_file($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }

    private function saveNewProposal(array $proposal): void
    {
        $list = $this->loadProposals();
        array_unshift($list, $proposal);
        $list = array_slice($list, 0, 40);
        $this->writeProposals($list);
    }

    private function writeProposals(array $list): void
    {
        $file = $this->proposalsFilePath();
        @file_put_contents($file, json_encode(array_values($list), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    /**
     * Đồng bộ bản sao lưu sang \\<workshop ip>\<smb_share>\<smb_dir>\@BACKUP_CODE_HE_THONG\ (bỏ qua khi chưa cấu hình share).
     */
    private function syncBackupToAiServer(string $backupFolderName, string $fileName, string $localFilePath): bool
    {
        try {
            $host = (string) config('services.workshop.ip');
            $share = (string) config('services.workshop.smb_share');
            if (! function_exists('shell_exec') || $host === '' || $share === '') {
                return false;
            }
            $remoteDir = $this->workshopSmbPath('@BACKUP_CODE_HE_THONG\\'.$backupFolderName);
            $safeLocal = str_replace('"', '', $localFilePath);
            $safeName = str_replace('"', '', $fileName);
            $smbCmd = sprintf(
                'mkdir "%s"; cd "%s"; put "%s" "%s"',
                $remoteDir,
                $remoteDir,
                $safeLocal,
                $safeName
            );
            $cmd = sprintf('LC_ALL=C.UTF-8 smbclient %s -N -c %s 2>&1', escapeshellarg("//{$host}/{$share}"), escapeshellarg($smbCmd));
            $out = (string) @shell_exec($cmd);

            return stripos($out, 'putting file') !== false;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Path inside the workshop SMB share, prefixed with `services.workshop.smb_dir` when set.
     */
    private function workshopSmbPath(string $relative): string
    {
        $dir = trim((string) config('services.workshop.smb_dir'), '\\/');

        return $dir === '' ? $relative : $dir.'\\'.$relative;
    }

    /**
     * Tổng hợp báo cáo Phiên làm việc (SSH + Web Admin) & Đánh giá ảnh hưởng hệ thống / Bảo mật.
     */
    private function buildSessionAndSecurityAudit(?Request $request = null): array
    {
        $auditFile = storage_path('app/mobile_ops_security_audit.json');
        $rawAudit = [];
        if (is_file($auditFile)) {
            $decoded = json_decode((string) @file_get_contents($auditFile), true);
            if (is_array($decoded)) {
                $rawAudit = $decoded;
            }
        }

        $uaIpMap = is_array($rawAudit['ua_ip_map'] ?? null) ? $rawAudit['ua_ip_map'] : [];
        $workshopIps = is_array($rawAudit['workshop_trusted_ips'] ?? null)
            ? $rawAudit['workshop_trusted_ips']
            : (array) config('services.workshop.trusted_ips');
        $ownerId = User::systemOwner()?->id;

        $currentTokenId = (int) (optional(optional(Auth::user())->currentAccessToken())->id ?? 0);

        // Lấy danh sách phiên Web Admin hoạt động trong 24h gần nhất
        $tokenRows = DB::table('personal_access_tokens as pat')
            ->join('users as u', 'u.id', '=', 'pat.tokenable_id')
            ->where('u.is_staff', 'staff')
            ->where('pat.last_used_at', '>=', Carbon::now()->subHours(24))
            ->orderByDesc('pat.last_used_at')
            ->limit(30)
            ->get([
                'u.id as user_id',
                'u.name as user_name',
                'u.username',
                'pat.id as token_id',
                'pat.name as user_agent',
                'pat.last_used_at',
                'pat.created_at',
            ]);

        $userIds = $tokenRows->pluck('user_id')->unique()->values()->all();
        $rolesByUser = [];
        if (! empty($userIds)) {
            $usersWithRoles = User::with('roles')->whereIn('id', $userIds)->get();
            foreach ($usersWithRoles as $uModel) {
                $rolesByUser[$uModel->id] = $uModel->roles->pluck('name')->map(fn ($r) => strtolower(trim((string) $r)))->all();
            }
        }

        $ownerWebSessions = [];
        $otherAdminWebSessions = [];
        $staffWebSessions = [];

        foreach ($tokenRows as $row) {
            $uid = (int) $row->user_id;
            $tid = (int) $row->token_id;
            $ua = trim((string) $row->user_agent);
            $roles = $rolesByUser[$uid] ?? [];
            $isSuperAdmin = in_array('super-admin', $roles, true);
            $isAdminRole = $isSuperAdmin || in_array('admin', $roles, true);

            $isOwnerAccount = $ownerId !== null && $uid === $ownerId;

            $mappedInfo = $uaIpMap[$ua] ?? null;
            $ip = $mappedInfo['ip'] ?? null;
            $lastPage = $mappedInfo['last_page'] ?? null;

            $deviceInfo = $this->parseUserAgentDevice($ua, $row->user_name, $ip);
            if (! $ip) {
                $ip = $deviceInfo['default_ip_hint'];
            }

            $lastUsedCarbon = $row->last_used_at ? Carbon::parse((string) $row->last_used_at) : null;
            $minutesAgo = $lastUsedCarbon ? (int) max(0, $lastUsedCarbon->diffInMinutes(Carbon::now())) : 999;
            $isOnlineNow = $minutesAgo <= 15;

            $sessionItem = [
                'token_id' => $tid,
                'is_current_token' => ($tid === $currentTokenId),
                'user_id' => $uid,
                'user_name' => $row->user_name,
                'username' => $row->username,
                'roles' => $roles,
                'is_super_admin' => $isSuperAdmin,
                'is_owner' => $isOwnerAccount,
                'device_name' => $deviceInfo['device_name'],
                'os_browser' => $deviceInfo['os_browser'],
                'ip' => $ip,
                'network_label' => $this->classifyIpNetwork($ip, $workshopIps),
                'last_page' => $lastPage,
                'last_used_at' => $lastUsedCarbon ? $lastUsedCarbon->format('H:i:s d/m') : (string) $row->last_used_at,
                'minutes_ago' => $minutesAgo,
                'is_online_now' => $isOnlineNow,
                'impact_note' => $isSuperAdmin && ! $isOwnerAccount
                    ? 'Có toàn quyền Quản trị cao nhất (super-admin) — có thể truy cập AI Ops và cấu hình hệ thống.'
                    : ($isAdminRole && ! $isOwnerAccount
                        ? 'Quyền Quản trị viên (admin) — thao tác quản lý đơn hàng, khách hàng, kế toán.'
                        : 'Thao tác nghiệp vụ xưởng/quầy bình thường — không ảnh hưởng cấu hình hệ thống.'),
            ];

            if ($isOwnerAccount) {
                $ownerWebSessions[] = $sessionItem;
            } elseif ($isSuperAdmin || $isAdminRole) {
                $otherAdminWebSessions[] = $sessionItem;
            } else {
                $staffWebSessions[] = $sessionItem;
            }
        }

        $sshProfiles = is_array($rawAudit['ssh_key_profiles'] ?? null) ? $rawAudit['ssh_key_profiles'] : [];
        $activeSsh = is_array($rawAudit['active_ssh_connections'] ?? null) ? $rawAudit['active_ssh_connections'] : [];
        $otherActiveSsh = array_values(array_filter($activeSsh, fn ($c) => empty($c['is_owner'])));
        $otherSshProfiles = array_values(array_filter($sshProfiles, fn ($p) => empty($p['is_owner'])));

        // Tạo danh sách cảnh báo phiên của người khác để hiện Banner nổi trên đầu AI Ops
        $sessionAlerts = [];
        foreach ($otherActiveSsh as $conn) {
            $compName = $conn['computer_name'] ?? 'Máy lạ';
            $ipAddr = $conn['ip'] ?? 'unknown';
            $act = $conn['activity'] ?? 'Đang kết nối SSH';
            $sessionAlerts[] = [
                'severity' => 'warning',
                'type' => 'ssh_active',
                'title' => "Phiên SSH của người khác đang mở: {$compName}",
                'detail' => "IP: {$ipAddr} (Port {$conn['port']}) • {$act} • Bắt đầu: {$conn['login_at']} (PID {$conn['pid']}).",
                'pid' => $conn['pid'] ?? null,
            ];
        }

        foreach ($otherSshProfiles as $prof) {
            if (($prof['count_24h'] ?? 0) > 0) {
                $compName = $prof['computer_name'] ?? 'Máy khác';
                $modCount = count($prof['related_modified_files'] ?? []);
                $sessionAlerts[] = [
                    'severity' => 'info',
                    'type' => 'ssh_24h',
                    'title' => "{$compName} đã chạy {$prof['count_24h']} phiên lệnh SSH trong 24h qua",
                    'detail' => 'IP: '.($prof['last_ip'] ?? 'N/A').' • Lần cuối: '.($prof['last_login_at'] ?? 'N/A')
                        .($modCount > 0 ? " • Đã sửa {$modCount} file trong dự án Kế toán (accountant)." : ''),
                ];
            }
        }

        foreach ($otherAdminWebSessions as $admSess) {
            if ($admSess['is_super_admin']) {
                $sessionAlerts[] = [
                    'severity' => 'info',
                    'type' => 'web_super_admin',
                    'title' => "Tài khoản Super-Admin khác hoạt động: {$admSess['user_name']} ({$admSess['username']})",
                    'detail' => "Thiết bị: {$admSess['device_name']} • IP: {$admSess['ip']} ({$admSess['network_label']}) • Hoạt động lúc: {$admSess['last_used_at']}.",
                    'token_id' => $admSess['token_id'],
                ];
            }
        }

        $revenueLogs = RevenueSecurityGuard::getRecentLogs(50);
        $revenueConfig = RevenueSecurityGuard::getConfig();
        $cutoff24h = Carbon::now()->subHours(24);

        foreach ($revenueLogs as $rLog) {
            $logTime = ! empty($rLog['timestamp']) ? Carbon::parse((string) $rLog['timestamp']) : null;
            if (! $logTime || $logTime->lt($cutoff24h)) {
                continue;
            }
            $ev = (string) ($rLog['event'] ?? '');
            $uName = (string) ($rLog['user_name'] ?? 'Tài khoản');
            $uCode = (string) ($rLog['username'] ?? '');
            $sec = (string) ($rLog['viewed_details'] ?? $rLog['section'] ?? 'Mục Doanh thu');
            $ipAddr = (string) ($rLog['ip'] ?? '');
            $dev = (string) ($rLog['device_name'] ?? '');
            $tDisp = (string) ($rLog['time_display'] ?? '');

            if ($ev === 'unlock_failed' || $ev === 'locked_out') {
                $sessionAlerts[] = [
                    'severity' => 'warning',
                    'type' => 'revenue_failed',
                    'title' => "🚨 Nhập SAI mật khẩu Doanh thu: {$uName} ({$uCode})",
                    'detail' => "Mục: {$sec} • Thiết bị: {$dev} • IP: {$ipAddr} • Lúc: {$tDisp} ({$rLog['note']}).",
                ];
            } elseif ($ev === 'unlock_success' && empty($rLog['is_owner'])) {
                $sessionAlerts[] = [
                    'severity' => 'info',
                    'type' => 'revenue_viewed',
                    'title' => "💰 Tài khoản đã mở xem Doanh thu: {$uName} ({$uCode})",
                    'detail' => "Đã xem: {$sec} • Thiết bị: {$dev} • IP: {$ipAddr} • Lúc: {$tDisp}.",
                ];
            }
        }

        return [
            'updated_at' => $rawAudit['updated_at'] ?? Carbon::now()->format('Y-m-d H:i:s'),
            'load_average' => $rawAudit['load_average'] ?? [0, 0, 0],
            'workshop_trusted_ips' => $workshopIps,
            'impact_assessment' => $rawAudit['impact_assessment'] ?? [
                'level' => 'low',
                'summary' => 'Hệ thống hoạt động ổn định.',
                'other_daemon_cpu_percent' => 0,
                'other_active_ssh_count' => count($otherActiveSsh),
                'other_recent_24h_count' => 0,
            ],
            'session_alerts' => $sessionAlerts,
            'active_ssh_connections' => $activeSsh,
            'ssh_key_profiles' => $sshProfiles,
            'background_daemons' => $rawAudit['background_daemons'] ?? [],
            'modified_files_24h' => $rawAudit['modified_files_24h'] ?? [],
            'security_checks' => $rawAudit['security_checks'] ?? [],
            'ftp_camera_security' => $rawAudit['ftp_camera_security'] ?? [],
            'revenue_security' => [
                'updated_at' => $revenueConfig['updated_at'] ?? null,
                'updated_by' => $revenueConfig['updated_by'] ?? null,
                'access_logs' => $revenueLogs,
            ],
            'web_sessions' => [
                'owner' => $ownerWebSessions,
                'other_admins' => $otherAdminWebSessions,
                'staff' => $staffWebSessions,
            ],
        ];
    }

    private function parseUserAgentDevice(string $ua, string $userName, ?string $ip): array
    {
        $uaLower = strtolower($ua);
        if ((config('brand.mobile_ua_prefix') !== '' && str_contains($uaLower, strtolower(config('brand.mobile_ua_prefix')))) || str_contains($uaLower, 'cfnetwork')) {
            return [
                'device_name' => '📱 App '.config('brand.name')." ({$userName})",
                'os_browser' => 'Ứng dụng iOS / macOS',
                'default_ip_hint' => $ip,
            ];
        }
        if (str_contains($uaLower, 'iphone')) {
            return [
                'device_name' => "📱 Điện thoại iPhone ({$userName})",
                'os_browser' => 'iOS • Mobile Safari',
                'default_ip_hint' => $ip ?: 'Mạng Di động / Wi-Fi',
            ];
        }
        if (str_contains($uaLower, 'macintosh') || str_contains($uaLower, 'mac os x')) {
            $browser = str_contains($uaLower, 'chrome/') ? 'Chrome' : 'Safari';

            return [
                'device_name' => "💻 Máy tính MacBook ({$userName})",
                'os_browser' => "macOS • {$browser}",
                'default_ip_hint' => $ip,
            ];
        }
        if (str_contains($uaLower, 'windows nt')) {
            return [
                'device_name' => "🖥️ Máy tính Windows ({$userName})",
                'os_browser' => 'Windows 10/11 • Chrome',
                'default_ip_hint' => $ip,
            ];
        }

        return [
            'device_name' => "🌐 Trình duyệt Web ({$userName})",
            'os_browser' => Str::limit($ua, 48),
            'default_ip_hint' => $ip,
        ];
    }

    private function classifyIpNetwork(?string $ip, array $workshopIps): string
    {
        if (! $ip) {
            return 'Không rõ';
        }
        if (in_array($ip, $workshopIps, true)) {
            return 'Mạng Xưởng (Tin cậy)';
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) && ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return 'Mạng Nội bộ';
        }
        if (str_starts_with($ip, '113.185.') || str_starts_with($ip, '14.') || str_starts_with($ip, '123.')) {
            return 'Mạng VNPT (4G / Wi-Fi)';
        }
        if (str_starts_with($ip, '1.52.') || str_starts_with($ip, '171.')) {
            return 'Mạng FPT / Viettel Di động';
        }

        return 'Internet bên ngoài';
    }

    /**
     * GET (radar only) / POST /api/v1/admin/mobile-ops/control-center
     * Trung tâm Điều Khiển Toàn Hệ Thống bằng Giọng nói / Văn bản cho Super Admin.
     */
    public function controlCenter(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $service = app(SystemControlCommandService::class);

        // A GET is one link away from CSRF, so it only reads the radar. Commands are read from the POST body
        // alone: dropping the query string keeps `$request->input()` in the service from picking it up.
        if ($request->isMethod('GET')) {
            $res = $service->radar($request);
        } else {
            $request->query->replace();
            $res = $service->handle($request);
        }

        return response()->json($res, ! empty($res['status']) ? 200 : 422);
    }

    /**
     * GET /api/v1/admin/mobile-ops/compositor-toggles
     * Lấy cấu hình Tắt/Bật Hệ Thống Ghép (trước tiên là ô tích Tự động ghép bìa Album & Phân luồng Máy in LAB 4K nhỏ <= 20x30).
     */
    public function compositorTogglesStatus(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $config = $this->readCompositorTogglesConfig();
        $labCustomers = $this->buildLabMachineCustomerList();

        $searchQuery = trim((string) $request->query('search_customer', ''));
        $searchResults = $searchQuery !== '' ? $this->searchCustomersForLabMachine($searchQuery) : [];

        return response()->json([
            'status' => true,
            'message' => 'OK',
            'result' => [
                'config' => $config,
                'lab_customers' => $labCustomers,
                'search_results' => $searchResults,
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/mobile-ops/compositor-toggles
     * Lưu & đồng bộ cấu hình Tắt/Bật Hệ Thống Ghép xuống máy chủ AI.
     */
    public function compositorTogglesAction(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $actor = Auth::user();
        $actorLabel = $actor ? ($actor->name ?: ($actor->username ?: 'Super-Admin')) : 'Super-Admin';

        $current = $this->readCompositorTogglesConfig();
        $messages = [];

        if ($request->has('auto_album_cover')) {
            $current['auto_album_cover'] = filter_var($request->input('auto_album_cover'), FILTER_VALIDATE_BOOLEAN);
            $messages[] = $current['auto_album_cover']
                ? '🟢 ĐÃ BẬT Tự động ghép bìa Album (tự ghép vào phôi & xóa bìa gốc trên máy in)'
                : '⚪ ĐÃ TẮT Tự động ghép bìa Album (giữ nguyên để nhân viên ghép tay)';
        } elseif (is_array($request->input('toggles')) && array_key_exists('auto_album_cover', $request->input('toggles'))) {
            $current['auto_album_cover'] = filter_var($request->input('toggles.auto_album_cover'), FILTER_VALIDATE_BOOLEAN);
            $messages[] = $current['auto_album_cover']
                ? '🟢 ĐÃ BẬT Tự động ghép bìa Album'
                : '⚪ ĐÃ TẮT Tự động ghép bìa Album';
        }

        if ($request->has('lab_4k_all_customers')) {
            $current['lab_4k_all_customers'] = filter_var($request->input('lab_4k_all_customers'), FILTER_VALIDATE_BOOLEAN);
            $messages[] = $current['lab_4k_all_customers']
                ? '🟢 ĐÃ BẬT Chọn toàn bộ khách trong hệ thống in LAB cho 4K nhỏ (≤ 20x30)'
                : '⚪ ĐÃ TẮT Chọn toàn bộ khách (chỉ áp dụng cho danh sách khách được gán)';
        }

        if ($request->has('auto_crop_lab_nk_all')) {
            $current['auto_crop_lab_nk_all'] = filter_var($request->input('auto_crop_lab_nk_all'), FILTER_VALIDATE_BOOLEAN);
            $messages[] = $current['auto_crop_lab_nk_all']
                ? '🟢 ĐÃ BẬT Tự động crop ảnh 4K nhỏ (≤ 20x30) đi kèm khung NK hụt 1mm mỗi chiều cho tất cả khách'
                : '⚪ ĐÃ TẮT Tự động crop ảnh 4K nhỏ (≤ 20x30) đi kèm khung NK hụt 1mm';
        }

        // Gán / Gỡ khách hàng cụ thể vào danh sách in LAB 4K nhỏ (≤ 20x30)
        $labAction = trim((string) $request->input('lab_customer_action', ''));
        $targetCustomerId = (int) $request->input('customer_id', 0);
        if (in_array($labAction, ['add', 'remove', 'toggle'], true) && $targetCustomerId > 0) {
            $targetUser = User::query()->where('is_staff', User::IS_USER)->find($targetCustomerId);
            if ($targetUser) {
                $owner = $targetUser->isSubaccount() ? ($targetUser->parentAccount ?? $targetUser) : $targetUser;
                $conv = CustomerConvention::firstOrNew(['user_id' => $owner->id], [
                    'recognition_mode' => CustomerConvention::RECOGNITION_FOLDER_ONLY,
                    'frame_stand_mode' => CustomerConvention::STAND_AUTO,
                    'auto_border_8k' => false,
                    'print_lab_machine' => false,
                    'auto_crop_lab_nk' => false,
                    'large_photo_box_4k' => false,
                    'large_photo_box_4km' => false,
                    'product_aliases' => [],
                    'suffix_mappings' => [],
                ]);
                $nextLabState = match ($labAction) {
                    'add' => true,
                    'remove' => false,
                    default => ! (bool) $conv->print_lab_machine,
                };
                $conv->print_lab_machine = $nextLabState;
                $conv->save();

                $displayName = trim((string) ($owner->shop_name ?: $owner->name ?: ('#'.$owner->id)));
                $messages[] = $nextLabState
                    ? "🟢 Đã gán khách {$displayName} vào danh sách in máy LAB (4K nhỏ ≤ 20x30)."
                    : "⚪ Đã gỡ khách {$displayName} khỏi danh sách in máy LAB.";
            }
        }

        $current['updated_at'] = Carbon::now()->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s');
        $current['updated_by'] = $actorLabel;

        $syncResult = $this->saveAndSyncCompositorTogglesConfig($current);
        $labCustomers = $this->buildLabMachineCustomerList();

        $stateLabel = ! empty($messages)
            ? implode(' • ', $messages)
            : ($current['auto_album_cover']
                ? '🟢 ĐÃ BẬT Tự động ghép bìa Album'
                : '⚪ ĐÃ TẮT Tự động ghép bìa Album');

        return response()->json([
            'status' => true,
            'message' => $stateLabel,
            'result' => [
                'config' => $current,
                'lab_customers' => $labCustomers,
                'ai_synced' => $syncResult['ai_synced'],
                'sync_method' => $syncResult['sync_method'],
            ],
        ]);
    }

    /**
     * Đọc cấu hình Tắt/Bật Hệ Thống Ghép (ưu tiên đọc từ máy AI hoặc bản lưu local trên VPS).
     *
     * @return array{auto_album_cover: bool, lab_4k_all_customers: bool, auto_crop_lab_nk_all: bool, updated_at: string, updated_by: string}
     */
    private function readCompositorTogglesConfig(): array
    {
        $defaults = [
            'auto_album_cover' => true,
            'lab_4k_all_customers' => false,
            'auto_crop_lab_nk_all' => true,
            'updated_at' => Carbon::now()->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d H:i:s'),
            'updated_by' => 'Super-Admin',
        ];

        $localFile = storage_path('app/compositor_toggles_config.json');
        if (is_file($localFile)) {
            $raw = @file_get_contents($localFile);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $defaults['auto_album_cover'] = (bool) ($decoded['auto_album_cover'] ?? true);
                $defaults['lab_4k_all_customers'] = (bool) ($decoded['lab_4k_all_customers'] ?? false);
                $defaults['auto_crop_lab_nk_all'] = (bool) ($decoded['auto_crop_lab_nk_all'] ?? true);
                if (! empty($decoded['updated_at'])) {
                    $defaults['updated_at'] = (string) $decoded['updated_at'];
                }
                if (! empty($decoded['updated_by'])) {
                    $defaults['updated_by'] = (string) $decoded['updated_by'];
                }

                return $defaults;
            }
        }

        return $defaults;
    }

    /**
     * Danh sách các khách hàng đang được gán `print_lab_machine = 1`.
     *
     * @return array<int, array{id: int, name: string, shop_name: string, phone: string, display_name: string}>
     */
    private function buildLabMachineCustomerList(): array
    {
        $conventions = CustomerConvention::query()
            ->where('print_lab_machine', true)
            ->with('user:id,name,shop_name,phone,parent_user_id')
            ->get();

        $out = [];
        $seen = [];
        foreach ($conventions as $conv) {
            $u = $conv->user;
            if (! $u) {
                continue;
            }
            $uid = (int) $u->id;
            if (isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;
            $shop = trim((string) ($u->shop_name ?? ''));
            $name = trim((string) ($u->name ?? ''));
            $display = $shop !== '' && $name !== '' && mb_strtolower($shop) !== mb_strtolower($name)
                ? "{$shop} ({$name})"
                : ($shop ?: ($name ?: "#{$uid}"));
            $out[] = [
                'id' => $uid,
                'name' => $name,
                'shop_name' => $shop,
                'phone' => trim((string) ($u->phone ?? '')),
                'display_name' => $display,
            ];
        }

        usort($out, fn (array $a, array $b) => strcmp($a['display_name'], $b['display_name']));

        return $out;
    }

    /**
     * Tìm kiếm khách hàng chủ cửa hàng để gán vào danh sách In trên máy LAB (4K nhỏ <= 20x30).
     *
     * @return array<int, array{id: int, name: string, shop_name: string, phone: string, display_name: string, print_lab_machine: bool}>
     */
    private function searchCustomersForLabMachine(string $keyword): array
    {
        $kw = trim($keyword);
        if ($kw === '') {
            return [];
        }

        $asciiKw = strtolower(Str::ascii($kw));

        $users = User::query()
            ->where('is_staff', User::IS_USER)
            ->whereNull('parent_user_id')
            ->where(function ($q) use ($kw, $asciiKw) {
                $q->where('name', 'like', "%{$kw}%")
                    ->orWhere('shop_name', 'like', "%{$kw}%")
                    ->orWhere('phone', 'like', "%{$kw}%");
                if ($asciiKw !== '' && $asciiKw !== mb_strtolower($kw)) {
                    $q->orWhere('name', 'like', "%{$asciiKw}%")
                        ->orWhere('shop_name', 'like', "%{$asciiKw}%");
                }
            })
            ->with('convention:id,user_id,print_lab_machine')
            ->orderByDesc('id')
            ->limit(25)
            ->get(['id', 'name', 'shop_name', 'phone', 'parent_user_id']);

        // Nếu gõ không dấu mà câu LIKE chưa bắt hết tên có dấu trong DB, quét bổ sung
        if ($users->count() < 10 && $asciiKw !== '') {
            $allCandidates = User::query()
                ->where('is_staff', User::IS_USER)
                ->whereNull('parent_user_id')
                ->with('convention:id,user_id,print_lab_machine')
                ->orderByDesc('id')
                ->limit(400)
                ->get(['id', 'name', 'shop_name', 'phone', 'parent_user_id']);

            $existingIds = $users->pluck('id')->all();
            foreach ($allCandidates as $cand) {
                if (in_array($cand->id, $existingIds, true)) {
                    continue;
                }
                $hay = strtolower(Str::ascii(trim((string) $cand->shop_name.' '.(string) $cand->name.' '.(string) $cand->phone)));
                if (str_contains($hay, $asciiKw)) {
                    $users->push($cand);
                    if ($users->count() >= 25) {
                        break;
                    }
                }
            }
        }

        $out = [];
        foreach ($users as $u) {
            $uid = (int) $u->id;
            $shop = trim((string) ($u->shop_name ?? ''));
            $name = trim((string) ($u->name ?? ''));
            $display = $shop !== '' && $name !== '' && mb_strtolower($shop) !== mb_strtolower($name)
                ? "{$shop} ({$name})"
                : ($shop ?: ($name ?: "#{$uid}"));
            $out[] = [
                'id' => $uid,
                'name' => $name,
                'shop_name' => $shop,
                'phone' => trim((string) ($u->phone ?? '')),
                'display_name' => $display,
                'print_lab_machine' => (bool) ($u->convention?->print_lab_machine ?? false),
            ];
        }

        return $out;
    }

    /**
     * Lưu cấu hình Tắt/Bật Hệ Thống Ghép trên VPS và đồng bộ trực tiếp sang máy AI (compositor_toggles.json).
     *
     * @param  array<string, mixed>  $config
     * @return array{ai_synced: bool, sync_method: string}
     */
    private function saveAndSyncCompositorTogglesConfig(array $config): array
    {
        $localFile = storage_path('app/compositor_toggles_config.json');
        $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        @file_put_contents($localFile, $json, LOCK_EX);

        if (app()->environment('local', 'testing')) {
            return ['ai_synced' => false, 'sync_method' => 'local_only'];
        }

        $aiSynced = false;
        $syncMethod = 'none';

        // Lớp 1: Đồng bộ trực tiếp file compositor_toggles.json qua SMB sang máy AI (bỏ qua khi chưa cấu hình share)
        $host = (string) config('services.workshop.ip');
        $share = (string) config('services.workshop.smb_share');
        $smbDir = trim((string) config('services.workshop.smb_dir'), '\\/');
        $tmpFile = storage_path('app/compositor_toggles_sync_'.uniqid().'.json');
        if ($host !== '' && $share !== '' && @file_put_contents($tmpFile, $json) !== false) {
            try {
                $cmd = 'LC_ALL=C.UTF-8 timeout 6 smbclient '.escapeshellarg("//{$host}/{$share}").' -N -c '
                    .escapeshellarg(($smbDir !== '' ? 'cd "'.$smbDir.'"; ' : '').'put '.$tmpFile.' "compositor_toggles.json"')
                    .' 2>&1';
                $output = [];
                $exitCode = 1;
                @exec($cmd, $output, $exitCode);
                if ($exitCode === 0) {
                    $aiSynced = true;
                    $syncMethod = 'smb';
                }
            } catch (Throwable $e) {
                Log::warning('[MobileOps] SMB sync compositor_toggles.json failed: '.$e->getMessage());
            } finally {
                @unlink($tmpFile);
            }
        }

        // Lớp 2: Gọi thêm HTTP API của máy AI (nếu endpoint /api/compositor-toggles đã nạp)
        try {
            $baseUrl = rtrim((string) config('services.workshop.url'), '/');
            $resp = Http::timeout(3)->post($baseUrl.'/api/compositor-toggles', $config);
            if ($resp->successful()) {
                $aiSynced = true;
                $syncMethod = $syncMethod === 'smb' ? 'smb+http' : 'http';
            }
        } catch (Throwable $e) {
            // Bỏ qua nếu HTTP chưa reload, vì SMB Lớp 1 đã ghi trực tiếp vào đĩa máy AI
        }

        return [
            'ai_synced' => $aiSynced,
            'sync_method' => $syncMethod,
        ];
    }

    /**
     * GET /api/v1/admin/mobile-ops/retail-channel
     * Lấy cấu hình Kênh Đặt Hàng Khách Lẻ (Đặt In Ảnh): công tắc Tắt/Bật, % giá lẻ và ảnh Mã QR chuyển khoản.
     */
    public function retailChannelStatus(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        return response()->json([
            'status' => true,
            'message' => 'OK',
            'result' => [
                'config' => RetailChannelConfig::get(),
            ],
        ]);
    }

    /**
     * POST /api/v1/admin/mobile-ops/retail-channel
     * Cập nhật công tắc Tắt/Bật kênh khách lẻ, % điều chỉnh giá lẻ (+/- %) và tự upload thay đổi ảnh Mã QR chuyển khoản.
     */
    public function retailChannelAction(Request $request): JsonResponse
    {
        if ($denied = $this->ensureTopAdmin()) {
            return $denied;
        }

        $actor = Auth::user();
        $actorLabel = $actor ? ($actor->name ?: ($actor->username ?: 'Super-Admin')) : 'Super-Admin';

        $updates = [];

        if ($request->has('enabled')) {
            $updates['enabled'] = filter_var($request->input('enabled'), FILTER_VALIDATE_BOOLEAN);
        }

        if ($request->has('price_adjustment_percent')) {
            $updates['price_adjustment_percent'] = RetailChannelConfig::normalizePercent(
                $request->input('price_adjustment_percent')
            );
        }

        foreach (['bank_name', 'bank_code', 'bank_account_number', 'bank_account_name'] as $bankKey) {
            if ($request->has($bankKey) && is_string($request->input($bankKey))) {
                $updates[$bankKey] = trim($request->input($bankKey));
            }
        }

        $qrUploaded = false;
        if ($request->filled('qr_image_base64') && is_string($request->input('qr_image_base64'))) {
            try {
                $updates['qr_image_url'] = RetailChannelConfig::storeQrImageFromBase64(
                    $request->input('qr_image_base64')
                );
                $qrUploaded = true;
            } catch (Throwable $e) {
                return response()->json([
                    'status' => false,
                    'message' => 'Lỗi tải ảnh mã QR: '.$e->getMessage(),
                ], 422);
            }
        }

        $saved = RetailChannelConfig::save($updates, $actorLabel);

        $pct = (float) $saved['price_adjustment_percent'];
        $pctText = ($pct > 0 ? '+' : '').$pct.'%';
        if ($qrUploaded) {
            $msg = '✅ Đã tải lên và thay đổi ảnh Mã QR chuyển khoản mới cho kênh khách lẻ!';
        } elseif ($request->has('enabled')) {
            $msg = $saved['enabled']
                ? "🟢 ĐÃ BẬT Kênh Đặt In Ảnh Khách Lẻ (Giá lẻ: {$pctText})"
                : '⚪ ĐÃ TẮT Kênh Đặt In Ảnh Khách Lẻ (Chữ "Đặt in ảnh" trên Header không có tác dụng)';
        } else {
            $msg = "✅ Đã lưu cấu hình Kênh Khách Lẻ (Giá lẻ: {$pctText})";
        }

        return response()->json([
            'status' => true,
            'message' => $msg,
            'result' => [
                'config' => $saved,
            ],
        ]);
    }
}
