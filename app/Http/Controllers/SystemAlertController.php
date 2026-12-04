<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Order\PriorityCustomerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class SystemAlertController extends Controller
{
    /**
     * Lấy danh sách cảnh báo sự cố đang mở (pending) cho Web Admin.
     */
    private function isAuthorizedAdminOrInternal(Request $request): bool
    {
        // No IP allowlist: machines authenticate with the workshop token, people with a staff login.
        $expected = (string) config('services.workshop.callback_token');
        $token = (string) $request->header('X-WORKSHOP-TOKEN', $request->input('token', ''));
        if ($expected !== '' && hash_equals($expected, $token)) {
            return true;
        }

        $user = $request->user('sanctum');
        if ($user instanceof User && $user->is_staff === User::IS_STAFF) {
            return true;
        }

        return false;
    }

    /**
     * Department key ('go' | 'khung_t' | 'album' | 'print_trung') whose speaker reminders this
     * account owns, from `brand.department_reminder_emails`. Null when unconfigured or no match.
     */
    private function reminderDepartmentForEmail(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));
        if ($email === '') {
            return null;
        }
        foreach ((array) config('brand.department_reminder_emails') as $dept => $deptEmail) {
            if (strtolower(trim((string) $deptEmail)) === $email) {
                return (string) $dept;
            }
        }

        return null;
    }

    public function indexActive(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedAdminOrInternal($request)) {
            return response()->json(['success' => false, 'message' => 'Không có quyền truy cập'], 401);
        }
        // Tự động rà soát máy AI: nếu có đơn upscale chạy quá 1000 giây thì tạo cảnh báo ngay
        $this->checkLongRunningUpscale();

        // Tự động rà soát ngưỡng Ổ cứng VPS (<= 10GB) & RAM trống VPS (<= 10GB)
        $this->checkVpsResourceThresholds();

        // Tự động kích hoạt nhắc loa lúc 09:30 và 10:00 sáng cho đơn Gấp / Ưu tiên / Quầy tích gấp từ hôm trước
        $this->checkAndRunMorningPriorityReminders();

        // Đồng bộ trạng thái nhắc việc bộ phận; tự đóng theo xác nhận đúng công đoạn
        $this->syncDepartmentRemindAlerts();

        // Chỉ tài khoản super-admin (truyền super_admin=1 từ giao diện) mới nhận cảnh báo VPS_RESOURCE và AI_UPSCALE
        $includeSuperAdminAlerts = $request->boolean('super_admin');
        $user = $request->user('sanctum');
        if ($user instanceof User && method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            $includeSuperAdminAlerts = true;
        }

        // Định tuyến nhắc việc theo email đã xác thực ở server; không tin tham số dept từ trình duyệt.
        $ownDept = $this->reminderDepartmentForEmail($user?->email);
        $allowedDeptSources = $ownDept ? ['DEPT_REMIND_'.strtoupper($ownDept)] : [];
        $allDeptSources = ['DEPT_REMIND_GO', 'DEPT_REMIND_KHUNG_T', 'DEPT_REMIND_ALBUM', 'DEPT_REMIND_PRINT_TRUNG', 'DEPT_REMIND_SUPERVISOR'];
        $excludedDeptSources = array_values(array_diff($allDeptSources, $allowedDeptSources));

        $alertsQuery = DB::table('system_alerts')
            ->where('status', 'pending');

        if (! $includeSuperAdminAlerts) {
            $alertsQuery->whereNotIn('source', ['VPS_RESOURCE', 'AI_UPSCALE']);
        }

        if (! empty($excludedDeptSources)) {
            $alertsQuery->whereNotIn('source', $excludedDeptSources);
        }

        $alerts = $alertsQuery
            ->orderByRaw("CASE WHEN source = 'ORDER_CANCEL' THEN 0 WHEN source IN ('DEPT_REMIND_GO', 'DEPT_REMIND_KHUNG_T', 'DEPT_REMIND_ALBUM', 'DEPT_REMIND_PRINT_TRUNG', 'DEPT_REMIND_SUPERVISOR') THEN 2 WHEN source = 'VPS_RESOURCE' THEN 4 WHEN severity = 'critical' THEN 5 WHEN severity = 'warning' THEN 6 ELSE 7 END")
            ->orderBy('created_at', 'desc')
            ->limit(50)
            ->get();

        $criticalCount = $alerts->where('severity', 'critical')->count();
        $warningCount = $alerts->where('severity', 'warning')->count();

        return response()->json([
            'success' => true,
            'count' => $alerts->count(),
            'critical_count' => $criticalCount,
            'warning_count' => $warningCount,
            'alerts' => $alerts,
        ]);
    }

    /**
     * Nhận báo cáo sự cố từ Máy AI hoặc Service nội bộ.
     */
    public function report(Request $request): JsonResponse
    {
        $expected = (string) config('services.workshop.callback_token');
        $token = (string) $request->header('X-WORKSHOP-TOKEN', $request->input('token'));

        if ($expected === '' || ! hash_equals($expected, $token)) {
            return response()->json([
                'success' => false,
                'message' => 'Không có quyền truy cập',
            ], 401);
        }

        $source = trim((string) $request->input('source', 'SYSTEM'));
        $orderCode = trim((string) $request->input('order_code')) ?: null;
        $customerName = trim((string) $request->input('customer_name')) ?: null;
        $severity = in_array($request->input('severity'), ['critical', 'warning', 'info'])
            ? $request->input('severity')
            : 'warning';
        $title = trim((string) $request->input('title', 'Sự cố hệ thống'));
        $message = trim((string) $request->input('message', ''));
        $errorDetail = trim((string) $request->input('error_detail')) ?: null;

        // Cơ chế chống bắn phá (Anti-Spam / De-duplication):
        // Nếu đã có cảnh báo đang pending cho cùng order_code & source (hoặc cùng title & source nếu không có order_code)
        // thì chỉ cập nhật thời gian và nội dung mới nhất, không tạo bản ghi rác trùng lặp.
        $existing = DB::table('system_alerts')
            ->where('status', 'pending')
            ->where('source', $source)
            ->when($orderCode, function ($q) use ($orderCode) {
                return $q->where('order_code', $orderCode);
            }, function ($q) use ($title) {
                return $q->where('title', $title);
            })
            ->first();

        if ($existing) {
            DB::table('system_alerts')
                ->where('id', $existing->id)
                ->update([
                    'severity' => $severity,
                    'customer_name' => $customerName ?: $existing->customer_name,
                    'title' => $title,
                    'message' => $message,
                    'error_detail' => $errorDetail ?: $existing->error_detail,
                    'updated_at' => Carbon::now(),
                ]);

            \Log::info("[SystemAlert] Đã cập nhật cảnh báo sự cố #{$existing->id}: {$title} [{$orderCode}]");

            return response()->json([
                'success' => true,
                'action' => 'updated',
                'alert_id' => $existing->id,
            ]);
        }

        $id = DB::table('system_alerts')->insertGetId([
            'source' => $source,
            'order_code' => $orderCode,
            'customer_name' => $customerName,
            'severity' => $severity,
            'title' => $title,
            'message' => $message,
            'error_detail' => $errorDetail,
            'status' => 'pending',
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        \Log::warning("[SystemAlert] TẠO CẢNH BÁO MỚI #{$id}: {$title} [{$orderCode}] ({$severity})");

        return response()->json([
            'success' => true,
            'action' => 'created',
            'alert_id' => $id,
        ]);
    }

    /**
     * Thợ/Admin ấn nút "Đã xử lý" để tắt chuông và đóng cảnh báo.
     */
    public function resolve($id, Request $request): JsonResponse
    {
        if (! $this->isAuthorizedAdminOrInternal($request)) {
            return response()->json(['success' => false, 'message' => 'Không có quyền truy cập'], 401);
        }
        $alert = DB::table('system_alerts')->where('id', $id)->first(['source']);
        $deptSources = ['DEPT_REMIND_GO', 'DEPT_REMIND_KHUNG_T', 'DEPT_REMIND_ALBUM', 'DEPT_REMIND_PRINT_TRUNG'];
        if ($alert && in_array($alert->source, $deptSources, true)) {
            $ownDept = $this->reminderDepartmentForEmail($request->user('sanctum')?->email);
            if ($ownDept === null || 'DEPT_REMIND_'.strtoupper($ownDept) !== $alert->source) {
                return response()->json(['success' => false, 'message' => 'Tài khoản này không thể xác nhận nhắc việc của bộ phận khác.'], 403);
            }
        }
        $userName = optional($request->user())->name ?? 'Thợ xưởng';

        $affected = DB::table('system_alerts')
            ->where('id', $id)
            ->where('status', '!=', 'resolved')
            ->update([
                'status' => 'resolved',
                'resolved_at' => Carbon::now(),
                'resolved_by' => $userName,
                'updated_at' => Carbon::now(),
            ]);

        \Log::info("[SystemAlert] Cảnh báo #{$id} đã được đánh dấu giải quyết bởi {$userName}");

        return response()->json([
            'success' => $affected > 0,
            'message' => $affected > 0 ? 'Đã tắt cảnh báo thành công' : 'Cảnh báo không tồn tại hoặc đã được tắt trước đó',
        ]);
    }

    /**
     * Tắt chuông tất cả cảnh báo đang mở (Mute All).
     */
    public function muteAll(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedAdminOrInternal($request)) {
            return response()->json(['success' => false, 'message' => 'Không có quyền truy cập'], 401);
        }
        $affected = DB::table('system_alerts')
            ->where('status', 'pending')
            ->update([
                'status' => 'acknowledged',
                'updated_at' => Carbon::now(),
            ]);

        return response()->json([
            'success' => true,
            'affected' => $affected,
            'message' => "Đã tắt chuông {$affected} cảnh báo.",
        ]);
    }

    /**
     * Kiểm tra ngưỡng Ổ cứng trống VPS (<= 10GB) và RAM trống khả dụng VPS (<= 10GB).
     * Tự động tạo cảnh báo VPS_RESOURCE (chỉ hiển thị & đọc loa cho super-admin) và tự đóng khi hồi phục (> 10.2GB).
     */
    protected function checkVpsResourceThresholds(): void
    {
        try {
            $cacheKey = 'app_vps_resource_10gb_check_lock';
            if (Cache::has($cacheKey)) {
                return;
            }
            Cache::put($cacheKey, 1, 12);

            $diskPath = base_path();
            $diskFree = @disk_free_space($diskPath) ?: 0;
            $diskFreeGb = round($diskFree / (1024 * 1024 * 1024), 1);

            $ramFreeGb = null;
            if (function_exists('shell_exec')) {
                $freeOut = (string) @shell_exec('free -m 2>/dev/null');
                if (preg_match('/^Mem:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/m', $freeOut, $rm)) {
                    $availMb = (int) $rm[6];
                    $ramFreeGb = round($availMb / 1024, 1);
                }
            }

            $this->syncVpsResourceAlerts($diskFreeGb, $ramFreeGb);

            // Đồng bộ cảnh báo dung lượng Ổ cứng Máy AI
            $aiDiskUsage = self::getAiDiskUsage();
            $this->syncAiResourceAlerts($aiDiskUsage['disk_free_gb'] ?? null);
        } catch (\Throwable $e) {
            \Log::debug('[SystemAlert] checkVpsResourceThresholds error: '.$e->getMessage());
        }
    }

    public static function getVpsResourceAlertConfig(): array
    {
        $default = [
            'disk_enabled' => true,
            'disk_threshold_gb' => 10.0,
            'ram_enabled' => true,
            'ram_threshold_gb' => 10.0,
        ];
        try {
            $path = storage_path('app/vps_resource_alert_config.json');
            if (is_file($path)) {
                $raw = json_decode((string) @file_get_contents($path), true);
                if (is_array($raw)) {
                    $diskEnabled = isset($raw['disk_enabled']) ? (bool) $raw['disk_enabled'] : true;
                    $ramEnabled = isset($raw['ram_enabled']) ? (bool) $raw['ram_enabled'] : true;
                    $diskThreshold = isset($raw['disk_threshold_gb']) ? round((float) $raw['disk_threshold_gb'], 1) : 10.0;
                    $ramThreshold = isset($raw['ram_threshold_gb']) ? round((float) $raw['ram_threshold_gb'], 1) : 10.0;

                    $diskThreshold = max(1.0, min(115.0, $diskThreshold));
                    $ramThreshold = max(0.5, min(15.5, $ramThreshold));

                    return [
                        'disk_enabled' => $diskEnabled,
                        'disk_threshold_gb' => $diskThreshold,
                        'ram_enabled' => $ramEnabled,
                        'ram_threshold_gb' => $ramThreshold,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }

        return $default;
    }

    public static function setVpsResourceAlertConfig(array $input): array
    {
        $current = self::getVpsResourceAlertConfig();
        $diskEnabled = array_key_exists('disk_enabled', $input)
            ? filter_var($input['disk_enabled'], FILTER_VALIDATE_BOOLEAN)
            : $current['disk_enabled'];
        $ramEnabled = array_key_exists('ram_enabled', $input)
            ? filter_var($input['ram_enabled'], FILTER_VALIDATE_BOOLEAN)
            : $current['ram_enabled'];

        $diskThreshold = isset($input['disk_threshold_gb'])
            ? round((float) $input['disk_threshold_gb'], 1)
            : $current['disk_threshold_gb'];
        $ramThreshold = isset($input['ram_threshold_gb'])
            ? round((float) $input['ram_threshold_gb'], 1)
            : $current['ram_threshold_gb'];

        $diskThreshold = max(1.0, min(115.0, $diskThreshold));
        $ramThreshold = max(0.5, min(15.5, $ramThreshold));

        $saved = [
            'disk_enabled' => $diskEnabled,
            'disk_threshold_gb' => $diskThreshold,
            'ram_enabled' => $ramEnabled,
            'ram_threshold_gb' => $ramThreshold,
            'updated_at' => Carbon::now()->toDateTimeString(),
        ];

        $path = storage_path('app/vps_resource_alert_config.json');
        @file_put_contents($path, json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        try {
            Cache::forget('app_vps_resource_10gb_check_lock');
            $instance = app(self::class);
            $instance->checkVpsResourceThresholds();
        } catch (\Throwable $e) {
            // Ignore
        }

        return [
            'disk_enabled' => $diskEnabled,
            'disk_threshold_gb' => $diskThreshold,
            'ram_enabled' => $ramEnabled,
            'ram_threshold_gb' => $ramThreshold,
        ];
    }

    public static function getAiResourceAlertConfig(): array
    {
        $default = [
            'disk_enabled' => true,
            'disk_threshold_gb' => 20.0,
        ];
        try {
            $path = storage_path('app/ai_resource_alert_config.json');
            if (is_file($path)) {
                $raw = json_decode((string) @file_get_contents($path), true);
                if (is_array($raw)) {
                    $diskEnabled = isset($raw['disk_enabled']) ? (bool) $raw['disk_enabled'] : true;
                    $diskThreshold = isset($raw['disk_threshold_gb']) ? round((float) $raw['disk_threshold_gb'], 1) : 20.0;
                    $diskThreshold = max(1.0, min(500.0, $diskThreshold));

                    return [
                        'disk_enabled' => $diskEnabled,
                        'disk_threshold_gb' => $diskThreshold,
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }

        return $default;
    }

    public static function setAiResourceAlertConfig(array $input): array
    {
        $current = self::getAiResourceAlertConfig();
        $diskEnabled = array_key_exists('disk_enabled', $input)
            ? filter_var($input['disk_enabled'], FILTER_VALIDATE_BOOLEAN)
            : $current['disk_enabled'];

        $diskThreshold = isset($input['disk_threshold_gb'])
            ? round((float) $input['disk_threshold_gb'], 1)
            : $current['disk_threshold_gb'];

        $diskThreshold = max(1.0, min(500.0, $diskThreshold));

        $saved = [
            'disk_enabled' => $diskEnabled,
            'disk_threshold_gb' => $diskThreshold,
            'updated_at' => Carbon::now()->toDateTimeString(),
        ];

        $path = storage_path('app/ai_resource_alert_config.json');
        @file_put_contents($path, json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        try {
            Cache::forget('app_vps_resource_10gb_check_lock');
            $instance = app(self::class);
            $instance->checkVpsResourceThresholds();
        } catch (\Throwable $e) {
            // Ignore
        }

        return [
            'disk_enabled' => $diskEnabled,
            'disk_threshold_gb' => $diskThreshold,
        ];
    }

    public static function getAiDiskUsage(): array
    {
        return Cache::remember('app_ai157_disk_usage', 10, function () {
            // 1. Đọc dung lượng ổ cứng Máy AI qua SMB du (share dữ liệu ảnh `services.workshop.smb_share`)
            $host = (string) config('services.workshop.ip');
            $share = (string) config('services.workshop.smb_share');
            if (function_exists('shell_exec') && $host !== '' && $share !== '') {
                $cmd = sprintf('LC_ALL=C.UTF-8 timeout 3 smbclient %s -N -c "du" 2>&1', escapeshellarg("//{$host}/{$share}"));
                $out = (string) @shell_exec($cmd);
                if (preg_match('/(\d+)\s+blocks\s+of\s+size\s+(\d+)\.\s+(\d+)\s+blocks\s+available/i', $out, $m)) {
                    $totalGb = round(((float) $m[1] * (float) $m[2]) / (1024 * 1024 * 1024), 1);
                    $freeGb = round(((float) $m[3] * (float) $m[2]) / (1024 * 1024 * 1024), 1);
                    $usedPercent = $totalGb > 0 ? round((($totalGb - $freeGb) / $totalGb) * 100, 1) : 0;

                    return [
                        'disk_free_gb' => $freeGb,
                        'disk_total_gb' => $totalGb,
                        'disk_percent' => $usedPercent,
                    ];
                }
            }

            // 2. Thử lấy từ cache mobile_ops_ai_hardware do API 8011 trả về
            $adm = Cache::get('mobile_ops_ai_hardware');
            if (is_array($adm)) {
                $free = data_get($adm, 'system.disk_free_gb');
                $total = data_get($adm, 'system.disk_total_gb');
                $percent = data_get($adm, 'system.disk_percent');
                if (is_numeric($free) && is_numeric($total)) {
                    return [
                        'disk_free_gb' => round((float) $free, 1),
                        'disk_total_gb' => round((float) $total, 1),
                        'disk_percent' => is_numeric($percent) ? round((float) $percent, 1) : null,
                    ];
                }
            }

            // 3. Unknown: report nothing rather than invented numbers.
            $admPercent = is_array($adm) ? data_get($adm, 'system.disk_percent') : null;

            return [
                'disk_free_gb' => null,
                'disk_total_gb' => null,
                'disk_percent' => is_numeric($admPercent) ? (float) $admPercent : null,
            ];
        });
    }

    public function syncVpsResourceAlerts(?float $diskFreeGb, ?float $ramFreeGb): void
    {
        try {
            $cfg = self::getVpsResourceAlertConfig();
            $diskEnabled = (bool) ($cfg['disk_enabled'] ?? true);
            $diskThreshold = (float) ($cfg['disk_threshold_gb'] ?? 10.0);
            $ramEnabled = (bool) ($cfg['ram_enabled'] ?? true);
            $ramThreshold = (float) ($cfg['ram_threshold_gb'] ?? 10.0);

            $diskThreshStr = rtrim(rtrim(number_format($diskThreshold, 1, '.', ''), '0'), '.');
            $ramThreshStr = rtrim(rtrim(number_format($ramThreshold, 1, '.', ''), '0'), '.');

            // 1. Kiểm tra Ổ cứng trống theo cấu hình đã tích chọn
            if (! $diskEnabled) {
                DB::table('system_alerts')
                    ->whereIn('status', ['pending', 'acknowledged'])
                    ->where('source', 'VPS_RESOURCE')
                    ->where('order_code', 'VPS-DISK')
                    ->update([
                        'status' => 'resolved',
                        'resolved_at' => Carbon::now(),
                        'resolved_by' => 'Super-Admin (Bỏ tích báo loa Ổ cứng)',
                        'updated_at' => Carbon::now(),
                    ]);
            } elseif ($diskFreeGb !== null && $diskFreeGb > 0) {
                if ($diskFreeGb <= $diskThreshold) {
                    $title = "Ổ cứng VPS dưới {$diskThreshStr} ghigabyte (còn {$diskFreeGb} GB)";
                    $message = "Ổ cứng VPS dưới {$diskThreshStr} ghigabyte";

                    $existingDisk = DB::table('system_alerts')
                        ->where('status', 'pending')
                        ->where('source', 'VPS_RESOURCE')
                        ->where('order_code', 'VPS-DISK')
                        ->first();

                    if ($existingDisk) {
                        DB::table('system_alerts')
                            ->where('id', $existingDisk->id)
                            ->update([
                                'severity' => 'critical',
                                'title' => $title,
                                'message' => $message,
                                'updated_at' => Carbon::now(),
                            ]);
                    } else {
                        DB::table('system_alerts')->insert([
                            'source' => 'VPS_RESOURCE',
                            'order_code' => 'VPS-DISK',
                            'customer_name' => 'VPS Cloud',
                            'severity' => 'critical',
                            'title' => $title,
                            'message' => $message,
                            'status' => 'pending',
                            'created_at' => Carbon::now(),
                            'updated_at' => Carbon::now(),
                        ]);
                        \Log::warning("[SystemAlert] CẢNH BÁO Ổ CỨNG VPS: còn {$diskFreeGb} GB (<= {$diskThreshStr} GB)!");
                    }
                } elseif ($diskFreeGb > $diskThreshold + 0.2) {
                    DB::table('system_alerts')
                        ->whereIn('status', ['pending', 'acknowledged'])
                        ->where('source', 'VPS_RESOURCE')
                        ->where('order_code', 'VPS-DISK')
                        ->update([
                            'status' => 'resolved',
                            'resolved_at' => Carbon::now(),
                            'resolved_by' => "Auto-Recovery (>{$diskThreshStr}GB)",
                            'updated_at' => Carbon::now(),
                        ]);
                }
            }

            // 2. Kiểm tra RAM trống khả dụng theo cấu hình đã tích chọn
            if (! $ramEnabled) {
                DB::table('system_alerts')
                    ->whereIn('status', ['pending', 'acknowledged'])
                    ->where('source', 'VPS_RESOURCE')
                    ->where('order_code', 'VPS-RAM')
                    ->update([
                        'status' => 'resolved',
                        'resolved_at' => Carbon::now(),
                        'resolved_by' => 'Super-Admin (Bỏ tích báo loa RAM)',
                        'updated_at' => Carbon::now(),
                    ]);
            } elseif ($ramFreeGb !== null && $ramFreeGb > 0) {
                if ($ramFreeGb <= $ramThreshold) {
                    $title = "RAM VPS dưới {$ramThreshStr} ghigabyte (còn {$ramFreeGb} GB)";
                    $message = "RAM VPS dưới {$ramThreshStr} ghigabyte";

                    $existingRam = DB::table('system_alerts')
                        ->where('status', 'pending')
                        ->where('source', 'VPS_RESOURCE')
                        ->where('order_code', 'VPS-RAM')
                        ->first();

                    if ($existingRam) {
                        DB::table('system_alerts')
                            ->where('id', $existingRam->id)
                            ->update([
                                'severity' => 'critical',
                                'title' => $title,
                                'message' => $message,
                                'updated_at' => Carbon::now(),
                            ]);
                    } else {
                        DB::table('system_alerts')->insert([
                            'source' => 'VPS_RESOURCE',
                            'order_code' => 'VPS-RAM',
                            'customer_name' => 'VPS Cloud',
                            'severity' => 'critical',
                            'title' => $title,
                            'message' => $message,
                            'status' => 'pending',
                            'created_at' => Carbon::now(),
                            'updated_at' => Carbon::now(),
                        ]);
                        \Log::warning("[SystemAlert] CẢNH BÁO RAM VPS: còn {$ramFreeGb} GB (<= {$ramThreshStr} GB)!");
                    }
                } elseif ($ramFreeGb > $ramThreshold + 0.2) {
                    DB::table('system_alerts')
                        ->whereIn('status', ['pending', 'acknowledged'])
                        ->where('source', 'VPS_RESOURCE')
                        ->where('order_code', 'VPS-RAM')
                        ->update([
                            'status' => 'resolved',
                            'resolved_at' => Carbon::now(),
                            'resolved_by' => "Auto-Recovery (>{$ramThreshStr}GB)",
                            'updated_at' => Carbon::now(),
                        ]);
                }
            }
        } catch (\Throwable $e) {
            \Log::debug('[SystemAlert] syncVpsResourceAlerts error: '.$e->getMessage());
        }
    }

    public function syncAiResourceAlerts(?float $aiDiskFreeGb): void
    {
        try {
            $cfg = self::getAiResourceAlertConfig();
            $diskEnabled = (bool) ($cfg['disk_enabled'] ?? true);
            $diskThreshold = (float) ($cfg['disk_threshold_gb'] ?? 20.0);
            $diskThreshStr = rtrim(rtrim(number_format($diskThreshold, 1, '.', ''), '0'), '.');

            // 1. Kiểm tra Ổ cứng Máy AI theo cấu hình đã tích chọn
            if (! $diskEnabled) {
                DB::table('system_alerts')
                    ->whereIn('status', ['pending', 'acknowledged'])
                    ->where('source', 'VPS_RESOURCE')
                    ->where('order_code', 'AI-DISK')
                    ->update([
                        'status' => 'resolved',
                        'resolved_at' => Carbon::now(),
                        'resolved_by' => 'Super-Admin (Bỏ tích báo loa Ổ cứng AI)',
                        'updated_at' => Carbon::now(),
                    ]);
            } elseif ($aiDiskFreeGb !== null && $aiDiskFreeGb > 0) {
                if ($aiDiskFreeGb <= $diskThreshold) {
                    $title = "Ổ cứng Máy AI dưới {$diskThreshStr} ghigabyte (còn {$aiDiskFreeGb} GB)";
                    $message = "Ổ cứng Máy AI dưới {$diskThreshStr} ghigabyte";

                    $existingDisk = DB::table('system_alerts')
                        ->where('status', 'pending')
                        ->where('source', 'VPS_RESOURCE')
                        ->where('order_code', 'AI-DISK')
                        ->first();

                    if ($existingDisk) {
                        DB::table('system_alerts')
                            ->where('id', $existingDisk->id)
                            ->update([
                                'severity' => 'critical',
                                'title' => $title,
                                'message' => $message,
                                'updated_at' => Carbon::now(),
                            ]);
                    } else {
                        DB::table('system_alerts')->insert([
                            'source' => 'VPS_RESOURCE',
                            'order_code' => 'AI-DISK',
                            'customer_name' => 'Máy AI',
                            'severity' => 'critical',
                            'title' => $title,
                            'message' => $message,
                            'status' => 'pending',
                            'created_at' => Carbon::now(),
                            'updated_at' => Carbon::now(),
                        ]);
                        \Log::warning("[SystemAlert] CẢNH BÁO Ổ CỨNG MÁY AI: còn {$aiDiskFreeGb} GB (<= {$diskThreshStr} GB)!");
                    }
                } elseif ($aiDiskFreeGb > $diskThreshold + 0.2) {
                    DB::table('system_alerts')
                        ->whereIn('status', ['pending', 'acknowledged'])
                        ->where('source', 'VPS_RESOURCE')
                        ->where('order_code', 'AI-DISK')
                        ->update([
                            'status' => 'resolved',
                            'resolved_at' => Carbon::now(),
                            'resolved_by' => "Auto-Recovery (>{$diskThreshStr}GB)",
                            'updated_at' => Carbon::now(),
                        ]);
                }
            }
        } catch (\Throwable $e) {
            \Log::debug('[SystemAlert] syncAiResourceAlerts error: '.$e->getMessage());
        }
    }

    public static function getUpscaleAlertThresholdSeconds(): int
    {
        try {
            $path = storage_path('app/upscale_alert_config.json');
            if (is_file($path)) {
                $raw = json_decode((string) @file_get_contents($path), true);
                $sec = (int) ($raw['threshold_seconds'] ?? 1500);
                if ($sec >= 60 && $sec <= 7200) {
                    return $sec;
                }
            }
        } catch (\Throwable $e) {
            // Ignore
        }

        return 1500;
    }

    public static function setUpscaleAlertThresholdSeconds(int $seconds): int
    {
        $clamped = max(60, min(7200, $seconds));
        $path = storage_path('app/upscale_alert_config.json');
        @file_put_contents($path, json_encode([
            'threshold_seconds' => $clamped,
            'updated_at' => Carbon::now()->toDateTimeString(),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        try {
            Cache::forget('app_upscale_1000s_check_lock');
            DB::table('system_alerts')
                ->whereIn('status', ['pending', 'acknowledged'])
                ->where('source', 'AI_UPSCALE')
                ->where('title', 'like', '%upscale quá % giây')
                ->update([
                    'status' => 'resolved',
                    'resolved_at' => Carbon::now(),
                    'resolved_by' => "Super-Admin (Đổi ngưỡng {$clamped}s)",
                    'updated_at' => Carbon::now(),
                ]);
        } catch (\Throwable $e) {
            // Ignore
        }

        return $clamped;
    }

    /**
     * Tự động kiểm tra máy AI: nếu có đơn upscale đang chạy vượt ngưỡng cấu hình (mặc định 1500 giây) thì lập tức tạo cảnh báo.
     * Sử dụng cache 8 giây để tránh bắn liên tục request tới máy AI khi nhiều client polling.
     */
    protected function checkLongRunningUpscale(): void
    {
        try {
            $cacheKey = 'app_upscale_1000s_check_lock';
            if (Cache::has($cacheKey)) {
                return;
            }
            Cache::put($cacheKey, 1, 8);

            $thresholdSec = self::getUpscaleAlertThresholdSeconds();

            $aiBaseUrl = rtrim((string) config('services.workshop.url'), '/');
            if (empty($aiBaseUrl)) {
                return;
            }

            // Gọi nhanh endpoint /status (timeout tối đa 2.0s để không làm chậm polling UI)
            $response = Http::timeout(2.0)->get("{$aiBaseUrl}/status");
            if (! $response->successful()) {
                return;
            }

            $data = $response->json();
            $currentOrder = trim((string) ($data['current_order'] ?? ''));
            $elapsedSeconds = (int) ($data['elapsed_time'] ?? 0);

            // Kiểm tra: nếu đang chạy và thời gian > ngưỡng cấu hình ($thresholdSec)
            if (! empty($currentOrder) && $elapsedSeconds > $thresholdSec) {
                $orderCode = $currentOrder;
                $shortCode = strlen($orderCode) > 3 ? substr($orderCode, -3) : $orderCode;
                $order = DB::table('orders')->where('code', $orderCode)->first(['id', 'customer_name', 'shop_name']);
                $customerName = $order ? ($order->customer_name ?: ($order->shop_name ?: 'Khách hàng')) : 'Khách hàng';

                $title = "Đơn hàng {$shortCode} upscale quá {$thresholdSec} giây";
                $message = "Đơn hàng {$shortCode} upscale quá {$thresholdSec} giây";

                $existing = DB::table('system_alerts')
                    ->where('status', 'pending')
                    ->where('source', 'AI_UPSCALE')
                    ->where('order_code', $orderCode)
                    ->where('title', 'like', '%upscale quá % giây')
                    ->first();

                if ($existing) {
                    DB::table('system_alerts')
                        ->where('id', $existing->id)
                        ->update([
                            'severity' => 'critical',
                            'title' => $title,
                            'message' => $message,
                            'updated_at' => Carbon::now(),
                        ]);
                } else {
                    DB::table('system_alerts')->insert([
                        'source' => 'AI_UPSCALE',
                        'order_code' => $orderCode,
                        'customer_name' => $customerName,
                        'severity' => 'critical',
                        'title' => $title,
                        'message' => $message,
                        'status' => 'pending',
                        'created_at' => Carbon::now(),
                        'updated_at' => Carbon::now(),
                    ]);

                    \Log::error("[SystemAlert] CẢNH BÁO: Đơn {$orderCode} upscale quá {$thresholdSec} giây ({$elapsedSeconds}s)!");
                }
            }
        } catch (\Throwable $e) {
            \Log::debug('[SystemAlert] checkLongRunningUpscale error: '.$e->getMessage());
        }
    }

    /**
     * Đồng bộ cảnh báo nhắc bộ phận theo email và xác nhận in/CNC:
     * Tự động đóng ngay khi bộ phận đó đã quét/xác nhận hoàn thành xong các sản phẩm thuộc khâu của mình.
     */
    protected function syncDepartmentRemindAlerts(): void
    {
        try {
            DB::table('system_alerts')
                ->where('status', 'pending')
                ->where('source', 'DEPT_REMIND_SUPERVISOR')
                ->update([
                    'status' => 'resolved',
                    'resolved_at' => Carbon::now(),
                    'resolved_by' => 'Tắt thông báo ngoài bộ phận sản xuất',
                    'updated_at' => Carbon::now(),
                ]);

            $pendingReminds = DB::table('system_alerts')
                ->where('status', 'pending')
                ->whereIn('source', ['DEPT_REMIND_GO', 'DEPT_REMIND_KHUNG_T', 'DEPT_REMIND_ALBUM', 'DEPT_REMIND_PRINT_TRUNG', 'DEPT_REMIND_SUPERVISOR'])
                ->get(['id', 'source', 'order_code']);

            if ($pendingReminds->isEmpty()) {
                return;
            }

            $sourceToDept = [
                'DEPT_REMIND_GO' => 'go',
                'DEPT_REMIND_KHUNG_T' => 'khung_t',
                'DEPT_REMIND_ALBUM' => 'album',
                'DEPT_REMIND_PRINT_TRUNG' => 'print_trung',
                'DEPT_REMIND_SUPERVISOR' => 'supervisor',
            ];

            foreach ($pendingReminds as $alert) {
                $orderCode = trim((string) ($alert->order_code ?? ''));
                $deptKey = $sourceToDept[$alert->source] ?? null;
                if ($orderCode === '' || ! $deptKey) {
                    continue;
                }

                $order = Order::with(['items.product.category', 'items.product.faceType', 'items.product.frameGroup'])
                    ->where('code', $orderCode)
                    ->first();

                $shouldResolve = false;
                if (! $order || in_array($order->status, ['produced', 'delivering', 'delivered', 'cancelled'], true)) {
                    $shouldResolve = true;
                } else {
                    $hasIncompleteForDept = false;
                    foreach ($order->items as $item) {
                        if ($deptKey !== 'supervisor' && ! in_array($deptKey, $this->resolveItemReminderDepartments($item), true)) {
                            continue;
                        }
                        $isDone = $this->isDepartmentReminderWorkDone($order, $item, $deptKey);
                        if (! $isDone) {
                            $hasIncompleteForDept = true;
                            break;
                        }
                    }
                    if (! $hasIncompleteForDept) {
                        $shouldResolve = true;
                    }
                }

                if ($shouldResolve) {
                    DB::table('system_alerts')
                        ->where('id', $alert->id)
                        ->update([
                            'status' => 'resolved',
                            'resolved_at' => Carbon::now(),
                            'resolved_by' => 'Tự động (Đã xác nhận hoàn thành)',
                            'updated_at' => Carbon::now(),
                        ]);
                }
            }
        } catch (\Throwable $e) {
            \Log::debug('[SystemAlert] syncDepartmentRemindAlerts error: '.$e->getMessage());
        }
    }

    /**
     * Nhận diện sản phẩm 4K nhỏ hoặc Sần đi kèm với khung AL (AL1, AL2, AL5, AL5X, AL5V, AL5B, AL5D...).
     * Sản phẩm này thuộc trách nhiệm chung của cả 2 bộ phận: Khung T (khung_t) và Sản Xuất (go).
     */
    private function isSharedSmall4kOrSanWithAlFrame(OrderItem $item): bool
    {
        if ($item->isAlbumItem()) {
            return false;
        }

        $frameGroupCode = strtoupper(trim((string) ($item->product?->frameGroup?->code ?? '')));
        $frameHaystack = mb_strtoupper(implode(' ', [
            (string) $item->frame_group_name,
            (string) $item->frame_type_name,
            (string) $item->color_name,
            (string) $item->product_code,
            (string) $item->product_name,
            $frameGroupCode,
        ]), 'UTF-8');

        $hasAlFrame = (bool) preg_match('/(AL[125]|\bAL\b)/iu', $frameHaystack);
        if (! $hasAlFrame) {
            return false;
        }

        $codeAndName = mb_strtoupper(trim((string) $item->product_code.' '.(string) $item->product_name), 'UTF-8');
        if (
            preg_match('/(?<![A-Z0-9])LED/iu', $codeAndName)
            || str_contains($codeAndName, 'KÍNH')
            || str_starts_with(strtoupper(trim((string) $item->product_code)), 'KINH')
        ) {
            return false;
        }

        $faceHaystack = mb_strtoupper(implode(' ', [
            (string) $item->face_type_name,
            (string) ($item->product?->faceType?->name ?? ''),
            (string) $item->product_code,
            (string) $item->product_name,
        ]), 'UTF-8');

        $isSan = str_contains($faceHaystack, 'SẦN')
            || str_contains($faceHaystack, 'SAN')
            || (bool) preg_match('/3D\s*S/iu', $faceHaystack);

        $is4k = str_contains($faceHaystack, '4K');

        $w = (float) ($item->width_cm ?? 0);
        $h = (float) ($item->height_cm ?? 0);
        if (($w <= 0 || $h <= 0) && is_array($item->display_size_breakdown) && ! empty($item->display_size_breakdown[0])) {
            $w = (float) ($item->display_size_breakdown[0]['width_cm'] ?? 0);
            $h = (float) ($item->display_size_breakdown[0]['height_cm'] ?? 0);
        }
        if (($w <= 0 || $h <= 0) && preg_match('/(\d{2,3})\s*[xX*×]\s*(\d{2,3})/u', (string) $item->product_name, $m)) {
            $w = (float) $m[1];
            $h = (float) $m[2];
        }

        // Ảnh 4K TO (>= 40x60cm) thuộc riêng phòng Sản Xuất, còn 4K nhỏ (< 40x60cm) hoặc Sần đi kèm khung AL thuộc cả 2 bộ phận
        $isLarge4kTo = ($w >= 38 && $h >= 58)
            || ($h >= 38 && $w >= 58)
            || max($w, $h) >= 60
            || ($w <= 0 && $h <= 0 && str_starts_with(strtoupper(trim((string) $item->product_code)), 'AP'));

        $isSmall4k = $is4k && ! $isLarge4kTo;

        return $isSmall4k || $isSan;
    }

    /**
     * Trả về danh sách các bộ phận chịu trách nhiệm nhắc loa của 1 sản phẩm con:
     * - Album -> ['album']
     * - 4K nhỏ / Sần đi kèm khung AL -> ['go', 'khung_t'] (phát loa cả 2 tài khoản Khung T và Sản Xuất cùng 1 lúc)
     * - Khung T thông thường -> ['khung_t']
     * - Sản Xuất thông thường -> ['go']
     *
     * @return array<int, string>
     */
    private function resolveItemReminderDepartments(OrderItem $item): array
    {
        if ($item->isAlbumItem()) {
            return ['album'];
        }

        if ($item->isKhungTItem()) {
            return ['khung_t'];
        }

        if (stripos((string) $item->product_name, 'lòng trong') !== false || stripos((string) $item->product_code, 'LONGTRONG') !== false) {
            return ['khung_t'];
        }

        $categoryId = (int) ($item->product?->product_category_id ?? 0);
        $haystack = mb_strtolower(implode(' ', [
            (string) $item->product_code,
            (string) $item->product_name,
            (string) $item->face_type_name,
            (string) ($item->product?->faceType?->name ?? ''),
        ]), 'UTF-8');

        if (str_contains($haystack, 'lab') && (str_contains($haystack, '4k') || $categoryId === 7)) {
            return ['album'];
        }
        if (in_array($categoryId, [7, 16, 25], true) || str_contains($haystack, 'ép lụa') || str_contains($haystack, 'plastic') || str_contains($haystack, 'sần')) {
            return ['album'];
        }
        if (in_array($categoryId, [10, 11, 13], true) || str_contains($haystack, 'standee') || str_contains($haystack, 'kính') || preg_match('/\bled\b/u', $haystack)) {
            return ['print_trung'];
        }

        if (preg_match('/4\s*k/u', $haystack)) {
            $hasWoodFrame = ! empty($item->frame_combo_code)
                || ! empty($item->frame_combo_name)
                || ! empty($item->frame_group_name)
                || ! empty($item->frame_type_name)
                || ! empty($item->product?->frameGroup?->code)
                || $this->isSharedSmall4kOrSanWithAlFrame($item);

            return $hasWoodFrame ? ['print_trung', 'go'] : ['print_trung'];
        }

        return ['go'];
    }

    private function isDepartmentReminderWorkDone(Order $order, OrderItem $item, string $department): bool
    {
        if (in_array($order->status, ['produced', 'delivering', 'delivered'], true) || $item->status === 'produced') {
            return true;
        }
        if (in_array($department, ['album', 'print_trung'], true)) {
            return ! empty($item->print_confirmed_at)
                || ! empty($item->print_confirmed_by)
                || in_array($item->status, ['printed', 'in_production'], true)
                || in_array($order->status, ['printed', 'in_production'], true);
        }

        return ! empty($item->cnc_confirmed_at) || ! empty($item->cnc_confirmed_by);
    }

    private function formatSpokenOrderCode(string $code): string
    {
        $spoken = [
            '0' => 'không', '1' => 'một', '2' => 'hai', '3' => 'ba', '4' => 'bốn',
            '5' => 'năm', '6' => 'sáu', '7' => 'bảy', '8' => 'tám', '9' => 'chín',
            'A' => 'a', 'B' => 'bê', 'C' => 'xê', 'D' => 'dê', 'E' => 'e', 'F' => 'ép',
            'G' => 'giê', 'H' => 'hát', 'I' => 'i', 'J' => 'giây', 'K' => 'ca', 'L' => 'e lờ',
            'M' => 'em', 'N' => 'en', 'O' => 'ô', 'P' => 'pê', 'Q' => 'quy', 'R' => 'rờ',
            'S' => 'ét', 'T' => 'tê', 'U' => 'u', 'V' => 'vê', 'W' => 'vê kép', 'X' => 'ích', 'Y' => 'i dài',
        ];

        return implode(' ', array_map(
            fn (string $char) => $spoken[$char] ?? $char,
            str_split(strtoupper($code))
        ));
    }

    /**
     * Format tên sản phẩm ngắn gọn phục vụ đọc loa nhắc đơn Gấp/Ưu tiên buổi sáng:
     * "60x90, 20x30, khung 15x21..."
     */
    private function formatMorningRemindItemName(OrderItem $item): string
    {
        $code = strtoupper(trim((string) $item->product_code));
        $name = trim((string) $item->product_name);

        $w = $item->width_cm ? rtrim(rtrim(number_format((float) $item->width_cm, 2, '.', ''), '0'), '.') : '';
        $h = $item->height_cm ? rtrim(rtrim(number_format((float) $item->height_cm, 2, '.', ''), '0'), '.') : '';
        $sizeStr = ($w !== '' && $h !== '') ? "{$w}x{$h}" : '';
        if ($sizeStr === '' && preg_match('/(\d{2,3}\s*[xX*×]\s*\d{2,3})/u', $name, $m)) {
            $sizeStr = strtolower(str_replace([' ', '*', '×'], ['', 'x', 'x'], $m[1]));
        }

        if ($item->isAlbumItem()) {
            return $sizeStr !== '' ? "Album {$sizeStr}" : 'Album';
        }

        if (str_starts_with($code, 'BKTC') || stripos($name, 'Bộ khung tự chọn') !== false) {
            return $sizeStr !== '' ? "khung {$sizeStr}" : 'Bộ khung tự chọn';
        }

        if (preg_match('/^T(\d+)/i', $code, $m)) {
            return "Khung T{$m[1]}";
        }

        if ($item->isKhungTItem() || $this->isSharedSmall4kOrSanWithAlFrame($item)) {
            return $sizeStr !== '' ? "khung {$sizeStr}" : 'khung';
        }

        if (stripos($name, 'ép lụa') !== false || stripos($code, 'LUAMIN') !== false || stripos($code, 'LUABONG') !== false) {
            return $sizeStr !== '' ? "ép lụa {$sizeStr}" : 'ép lụa';
        }
        if (stripos($code.' '.$name, 'kính') !== false || str_starts_with($code, 'KINH')) {
            return $sizeStr !== '' ? "kính {$sizeStr}" : 'kính';
        }
        if (preg_match('/(?<![a-z0-9])led/iu', $code.' '.$name)) {
            return $sizeStr !== '' ? "LED {$sizeStr}" : 'LED';
        }

        if ($sizeStr !== '') {
            return $sizeStr;
        }

        return $this->formatOrderItemShortName($item);
    }

    /**
     * Tự động kiểm tra mốc giờ 09:30 và 10:00 sáng (Asia/Ho_Chi_Minh) để phát loa nhắc
     * các đơn khách tích Gấp, khách ưu tiên, khách Quầy tích gấp tạo từ hôm trước chưa hoàn thành.
     */
    protected function checkAndRunMorningPriorityReminders(): void
    {
        try {
            $cacheKey = 'app_morning_priority_remind_poll_lock';
            if (Cache::has($cacheKey)) {
                return;
            }
            Cache::put($cacheKey, 1, 15);

            $now = Carbon::now('Asia/Ho_Chi_Minh');
            $hhmm = $now->format('H:i');
            if ($hhmm < '09:30' || $hhmm > '11:30') {
                return;
            }

            $today = $now->toDateString();
            $statePath = storage_path('app/morning_priority_remind_state.json');
            $state = [];
            if (is_file($statePath)) {
                $decoded = json_decode((string) @file_get_contents($statePath), true);
                if (is_array($decoded)) {
                    $state = $decoded;
                }
            }

            if ($hhmm >= '09:30' && $hhmm < '10:00' && ($state['date_0930'] ?? '') !== $today) {
                $this->triggerYesterdayPriorityOrderReminders('0930');
            } elseif ($hhmm >= '10:00' && $hhmm <= '11:30' && ($state['date_1000'] ?? '') !== $today) {
                $this->triggerYesterdayPriorityOrderReminders('1000');
            }
        } catch (\Throwable $e) {
            \Log::debug('[SystemAlert] checkAndRunMorningPriorityReminders error: '.$e->getMessage());
        }
    }

    /**
     * Quét danh sách đơn hàng tạo từ hôm trước thuộc 3 diện:
     * 1. Khách tích Gấp (red)
     * 2. Khách ưu tiên (green)
     * 3. Khách Quầy tích gấp (yellow)
     * mà chưa hoàn thành sản xuất, để phát loa nhắc lúc 09:30 và nhắc lại lúc 10:00 sáng hôm sau
     * cho đúng tài khoản bộ phận phụ trách (riêng 4K nhỏ & Sần đi kèm khung AL nhắc đồng thời cả Khung T và Sản Xuất)
     * + cảnh báo đồng thời trên tài khoản Super Admin và Quầy.
     */
    public function triggerYesterdayPriorityOrderReminders(string $stage = '0930', ?string $targetDate = null): array
    {
        $now = Carbon::now('Asia/Ho_Chi_Minh');
        $today = $now->toDateString();
        $stageNorm = ($stage === '1000' || $stage === '10:00' || $stage === '10h') ? '1000' : '0930';

        // Ghi nhận trạng thái đã chạy trong ngày để không bị gọi lặp giữa Scheduler và Polling
        if ($targetDate === null) {
            $statePath = storage_path('app/morning_priority_remind_state.json');
            $state = [];
            if (is_file($statePath)) {
                $decoded = json_decode((string) @file_get_contents($statePath), true);
                if (is_array($decoded)) {
                    $state = $decoded;
                }
            }
            $state['date_'.$stageNorm] = $today;
            $state['updated_at'] = $now->toDateTimeString();
            @file_put_contents($statePath, json_encode($state, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }

        $yesterday = $targetDate
            ? Carbon::parse($targetDate, 'Asia/Ho_Chi_Minh')
            : $now->copy()->subDay();

        $startOfDay = $yesterday->copy()->startOfDay();
        $endOfDay = $yesterday->copy()->endOfDay();

        $orders = Order::with(['items.product.category', 'items.product.faceType', 'items.product.frameGroup'])
            ->whereNotNull('code')
            ->whereBetween('created_at', [$startOfDay, $endOfDay])
            ->whereNotIn('status', [
                Order::STATUS_PRODUCED,
                Order::STATUS_DELIVERING,
                Order::STATUS_DELIVERED,
                Order::STATUS_CANCELLED,
            ])
            ->orderBy('id', 'asc')
            ->get();

        $deptSourceMap = [
            'go' => ['label' => 'Phòng Gỗ', 'source' => 'DEPT_REMIND_GO'],
            'khung_t' => ['label' => 'Khung T', 'source' => 'DEPT_REMIND_KHUNG_T'],
            'album' => ['label' => 'Phòng In', 'source' => 'DEPT_REMIND_ALBUM'],
            'print_trung' => ['label' => 'Phòng In', 'source' => 'DEPT_REMIND_PRINT_TRUNG'],
        ];

        $triggeredOrders = 0;
        $createdAlerts = 0;

        foreach ($orders as $order) {
            // Bỏ qua đơn đang tạm dừng sửa
            if (method_exists($order, 'isPausedOrder') && $order->isPausedOrder()) {
                continue;
            }

            // Kiểm tra thuộc 1 trong 3 diện: Khách tích Gấp (red), Khách ưu tiên (green), Khách Quầy tích gấp (yellow)
            $priorityMark = PriorityCustomerService::resolvePriorityMark($order);
            $isPriorityOrRush = $priorityMark !== null || (bool) $order->rush || (bool) $order->is_staff_rush;
            if (! $isPriorityOrRush) {
                continue;
            }

            $deptPendingItems = [
                'go' => [],
                'khung_t' => [],
                'album' => [],
                'print_trung' => [],
            ];
            $allPendingItems = [];

            foreach ($order->items as $item) {
                $itemLabel = $this->formatMorningRemindItemName($item);
                $targetDepts = $this->resolveItemReminderDepartments($item);
                foreach ($targetDepts as $dKey) {
                    if (isset($deptPendingItems[$dKey]) && ! $this->isDepartmentReminderWorkDone($order, $item, $dKey)) {
                        $deptPendingItems[$dKey][] = $itemLabel;
                        $allPendingItems[] = $itemLabel;
                    }
                }
            }

            $allPendingItems = array_values(array_unique($allPendingItems));
            if (empty($allPendingItems)) {
                continue;
            }

            $triggeredOrders++;

            $rawCustomer = trim((string) ($order->customer_name ?: ($order->shop_name ?: ($order->delivery_name ?: 'Khách hàng'))));
            $cleanCustomer = trim((string) preg_replace('/(_OHĐ|\s*-\s*HĐ\s*KO\s*GIÁ)$/iu', '', $rawCustomer));
            $shortCode = strlen((string) $order->code) > 3 ? substr((string) $order->code, -3) : (string) $order->code;
            $spokenCode = $this->formatSpokenOrderCode($shortCode);

            // 1. Tạo cảnh báo loa riêng cho từng tài khoản bộ phận có sản phẩm chưa hoàn thành
            foreach ($deptSourceMap as $dKey => $dInfo) {
                $pendingForDept = array_values(array_unique($deptPendingItems[$dKey]));
                if (empty($pendingForDept)) {
                    continue;
                }

                $pendingStr = implode(', ', $pendingForDept);
                $title = "Khách {$cleanCustomer}, mã {$shortCode}, còn thiếu {$pendingStr}";
                $message = "Khách hàng {$cleanCustomer}, mã đơn {$spokenCode}, còn thiếu {$pendingStr}.";

                DB::table('system_alerts')
                    ->where('status', 'pending')
                    ->where('source', $dInfo['source'])
                    ->where('order_code', $order->code)
                    ->update([
                        'status' => 'resolved',
                        'resolved_at' => Carbon::now(),
                        'resolved_by' => "Cập nhật nhắc loa ({$stageNorm})",
                        'updated_at' => Carbon::now(),
                    ]);

                DB::table('system_alerts')->insert([
                    'source' => $dInfo['source'],
                    'order_code' => $order->code,
                    'customer_name' => $cleanCustomer,
                    'severity' => 'critical',
                    'title' => $title,
                    'message' => $message,
                    'error_detail' => json_encode([
                        'stage' => $stageNorm,
                        'priority_mark' => $priorityMark,
                        'department' => $dKey,
                        'department_label' => $dInfo['label'],
                        'pending_items' => $pendingForDept,
                        'short_code' => $shortCode,
                        'triggered_by' => "Hệ thống tự động ({$stageNorm})",
                    ], JSON_UNESCAPED_UNICODE),
                    'status' => 'pending',
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now(),
                ]);
                $createdAlerts++;
            }

            // 2. Không tạo cảnh báo nhắc hàng 09:30 & 10:00 cho tài khoản ngoài bộ phận sản xuất (đóng nếu còn tồn cũ)
            DB::table('system_alerts')
                ->where('status', 'pending')
                ->where('source', 'DEPT_REMIND_SUPERVISOR')
                ->where('order_code', $order->code)
                ->update([
                    'status' => 'resolved',
                    'resolved_at' => Carbon::now(),
                    'resolved_by' => "Tắt thông báo ngoài bộ phận sản xuất ({$stageNorm})",
                    'updated_at' => Carbon::now(),
                ]);
        }

        \Log::info("[SystemAlert] Nhắc loa tự động mốc {$stageNorm} cho đơn Gấp/Ưu tiên ngày {$yesterday->toDateString()}: {$triggeredOrders} đơn, {$createdAlerts} cảnh báo.");

        return [
            'stage' => $stageNorm,
            'date' => $yesterday->toDateString(),
            'triggered_orders' => $triggeredOrders,
            'created_alerts' => $createdAlerts,
        ];
    }

    /**
     * Chuẩn hóa tiếng Việt không dấu an toàn (tuyệt đối không dùng regex mojibake gây mất khoảng trắng).
     */
    public static function slugifyViSearch(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $text = mb_strtolower($text, 'UTF-8');
        $map = [
            'à' => 'a', 'á' => 'a', 'ả' => 'a', 'ã' => 'a', 'ạ' => 'a',
            'ă' => 'a', 'ằ' => 'a', 'ắ' => 'a', 'ẳ' => 'a', 'ẵ' => 'a', 'ặ' => 'a',
            'â' => 'a', 'ầ' => 'a', 'ấ' => 'a', 'ẩ' => 'a', 'ẫ' => 'a', 'ậ' => 'a',
            'è' => 'e', 'é' => 'e', 'ẻ' => 'e', 'ẽ' => 'e', 'ẹ' => 'e',
            'ê' => 'e', 'ề' => 'e', 'ế' => 'e', 'ể' => 'e', 'ễ' => 'e', 'ệ' => 'e',
            'ì' => 'i', 'í' => 'i', 'ỉ' => 'i', 'ĩ' => 'i', 'ị' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ỏ' => 'o', 'õ' => 'o', 'ọ' => 'o',
            'ô' => 'o', 'ồ' => 'o', 'ố' => 'o', 'ổ' => 'o', 'ỗ' => 'o', 'ộ' => 'o',
            'ơ' => 'o', 'ờ' => 'o', 'ớ' => 'o', 'ở' => 'o', 'ỡ' => 'o', 'ợ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'ủ' => 'u', 'ũ' => 'u', 'ụ' => 'u',
            'ư' => 'u', 'ừ' => 'u', 'ứ' => 'u', 'ử' => 'u', 'ữ' => 'u', 'ự' => 'u',
            'ỳ' => 'y', 'ý' => 'y', 'ỷ' => 'y', 'ỹ' => 'y', 'ỵ' => 'y',
            'đ' => 'd',
        ];
        $text = strtr($text, $map);
        if (class_exists(\Normalizer::class)) {
            $norm = \Normalizer::normalize($text, \Normalizer::FORM_D);
            if (is_string($norm)) {
                $text = (string) preg_replace('/\p{Mn}+/u', '', $norm);
            }
        }
        $text = (string) preg_replace('/[^a-z0-9\s\/\-]/', ' ', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * Bóc tách câu hỏi giọng nói / chữ viết của nhân viên thành:
     * - order_name_query (tên đơn hàng / tên lô / couple_name)
     * - customer_keywords (tên khách / tên shop)
     * - code_token (mã đơn đầy đủ hoặc 2-4 ký tự cuối)
     * - target_date (YYYY-MM-DD nếu có yêu cầu ngày cụ thể)
     * - target_month & target_year (nếu lọc theo tháng cụ thể)
     * - date_label (nhãn hiển thị thời gian)
     */
    private function extractSpokenSearchParts(string $rawQuery, ?string $explicitDate = null): array
    {
        $norm = self::slugifyViSearch($rawQuery);
        $now = Carbon::now();
        $targetDate = null;
        $targetMonth = null;
        $targetYear = null;
        $dateLabel = null;

        if ($explicitDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $explicitDate)) {
            $targetDate = $explicitDate;
            $dateLabel = 'Ngày '.Carbon::parse($explicitDate)->format('d/m/Y');
        }

        // 1. Trích xuất ngày tháng từ câu nói tự nhiên (nếu nhân viên đọc ngày)
        if (! $targetDate) {
            if (preg_match('/\b(ngay\s+)?hom\s+nay\b|\btrong\s+ngay\s+nay\b|\bngay\s+nay\b/', $norm, $m)) {
                $targetDate = $now->toDateString();
                $dateLabel = 'Hôm nay ('.$now->format('d/m').')';
                $norm = str_replace($m[0], ' ', $norm);
            } elseif (preg_match('/\b(ngay\s+)?hom\s+qua\b/', $norm, $m)) {
                $targetDate = $now->copy()->subDay()->toDateString();
                $dateLabel = 'Hôm qua ('.$now->copy()->subDay()->format('d/m').')';
                $norm = str_replace($m[0], ' ', $norm);
            } elseif (preg_match('/\b(ngay\s+)?hom\s+kia\b/', $norm, $m)) {
                $targetDate = $now->copy()->subDays(2)->toDateString();
                $dateLabel = 'Hôm kia ('.$now->copy()->subDays(2)->format('d/m').')';
                $norm = str_replace($m[0], ' ', $norm);
            } elseif (preg_match('/\b(?:ngay\s+)?(\d{1,2})\s+thang\s+(\d{1,2})(?:\s+nam\s+(\d{4}))?\b/', $norm, $m)) {
                $d = (int) $m[1];
                $mo = (int) $m[2];
                $y = ! empty($m[3]) ? (int) $m[3] : (int) $now->year;
                if (checkdate($mo, $d, $y)) {
                    $targetDate = sprintf('%04d-%02d-%02d', $y, $mo, $d);
                    $dateLabel = sprintf('Ngày %02d/%02d/%04d', $d, $mo, $y);
                }
                $norm = str_replace($m[0], ' ', $norm);
            } elseif (preg_match('/\b(?:ngay\s+)?(\d{1,2})[\/\-](\d{1,2})(?:[\/\-](\d{2,4}))?\b/', $norm, $m)) {
                $d = (int) $m[1];
                $mo = (int) $m[2];
                $y = ! empty($m[3]) ? (int) $m[3] : (int) $now->year;
                if ($y < 100) {
                    $y += 2000;
                }
                if (checkdate($mo, $d, $y)) {
                    $targetDate = sprintf('%04d-%02d-%02d', $y, $mo, $d);
                    $dateLabel = sprintf('Ngày %02d/%02d/%04d', $d, $mo, $y);
                }
                $norm = str_replace($m[0], ' ', $norm);
            } elseif (preg_match('/\bngay\s+(\d{1,2})\b/', $norm, $m)) {
                $d = (int) $m[1];
                $mo = (int) $now->month;
                $y = (int) $now->year;
                if (checkdate($mo, $d, $y)) {
                    $targetDate = sprintf('%04d-%02d-%02d', $y, $mo, $d);
                    $dateLabel = sprintf('Ngày %02d/%02d', $d, $mo);
                }
                $norm = str_replace($m[0], ' ', $norm);
            }
        }

        // 2. Trích xuất Tháng (nếu không có ngày cụ thể)
        if (! $targetDate) {
            if (preg_match('/\b(?:trong\s+)?thang\s+nay\b/', $norm, $m)) {
                $targetMonth = (int) $now->month;
                $targetYear = (int) $now->year;
                $dateLabel = 'Tháng '.$now->format('m/Y');
                $norm = str_replace($m[0], ' ', $norm);
            } elseif (preg_match('/\b(?:trong\s+)?thang\s+truoc\b/', $norm, $m)) {
                $lastMo = $now->copy()->subMonth();
                $targetMonth = (int) $lastMo->month;
                $targetYear = (int) $lastMo->year;
                $dateLabel = 'Tháng '.$lastMo->format('m/Y');
                $norm = str_replace($m[0], ' ', $norm);
            } elseif (preg_match('/\b(?:trong\s+)?thang\s+(\d{1,2})(?:\s+nam\s+(\d{4}))?\b/', $norm, $m)) {
                $mo = (int) $m[1];
                $y = ! empty($m[2]) ? (int) $m[2] : (int) $now->year;
                if ($mo >= 1 && $mo <= 12) {
                    $targetMonth = $mo;
                    $targetYear = $y;
                    $dateLabel = sprintf('Tháng %02d/%04d', $mo, $y);
                }
                $norm = str_replace($m[0], ' ', $norm);
            }
        }

        // Dọn dẹp khoảng trắng
        $norm = trim((string) preg_replace('/\s+/', ' ', $norm));

        // 3. Trích xuất Tên đơn hàng / Tên lô hàng (order_name_query / couple_name)
        $orderNameQuery = '';
        $customerKeywords = '';

        // Mẫu A: "lô (đơn) ABC của khách XYZ" hoặc "lô ABC khách XYZ"
        if (preg_match('/^(?:\s*)(?:don\s*hang|don|lo\s*hang|lo)\s+(.+?)\s+(?:cua\s+)?(?:khach\s*hang|khach|shop|tiem|studio)\s+(.+)$/iu', $norm, $m)) {
            $orderNameQuery = trim($m[1]);
            $customerKeywords = trim($m[2]);
            $norm = '';
        }
        // Mẫu B: "có đơn nào tên (đơn hàng/đơn/lô) là: ABC (không)?", "tên đơn hàng là ABC", "tên đơn là ABC", "tên lô là ABC"
        elseif (preg_match('/(?:co\s+don\s+nao\s+)?(?:ten\s*(?:don\s*hang|don|lo\s*hang|lo)?\s*(?:la)?:?)\s*(.+?)(?:\s+(?:khong|\?)|$)/iu', $norm, $m)) {
            $orderNameQuery = trim($m[1]);
            $norm = str_replace($m[0], ' ', $norm);
        } elseif (preg_match('/\b(?:ten\s*la)\s*(.+?)(?:\s+(?:khong|\?)|$)/iu', $norm, $m)) {
            $orderNameQuery = trim($m[1]);
            $norm = str_replace($m[0], ' ', $norm);
        } elseif (preg_match('/\b(?:lo\s*hang|ten\s*lo)\s*(?:la)?:?\s*(.+?)(?:\s+(?:khong|\?)|$)/iu', $norm, $m)) {
            $orderNameQuery = trim($m[1]);
            $norm = str_replace($m[0], ' ', $norm);
        } elseif (preg_match('/^(?:\s*)(?:don\s*hang|don|lo)\s+([a-z0-9\s]+)$/iu', $norm, $m)) {
            // Chỉ nói: "đơn thuy pham" hoặc "lô thuy pham"
            $cand = trim($m[1]);
            if (! preg_match('/^(?=.*\d)[a-z0-9]{2,8}$/i', $cand)) {
                $orderNameQuery = $cand;
                $norm = '';
            }
        }

        $orderNameQuery = trim((string) preg_replace('/^(?:la\s*|:\s*)/i', '', $orderNameQuery));
        $orderNameQuery = trim((string) preg_replace('/\s+(?:khong|\?)$/i', '', $orderNameQuery));

        // 4. Nếu chưa có customerKeywords từ Mẫu A, loại bỏ stopwords để lấy tên khách hàng hoặc mã đơn
        $codeToken = '';
        if ($customerKeywords === '') {
            $phraseStopwords = [
                'kiem tra cac don hang cua', 'kiem tra cac don hang', 'kiem tra cac don cua', 'kiem tra cac don',
                'kiem tra don hang cua', 'kiem tra don hang', 'kiem tra don cua', 'kiem tra don',
                'tim cac don hang cua', 'tim cac don hang', 'tim don hang cua', 'tim don hang', 'tim don cua', 'tim don',
                'tra cuu don hang cua', 'tra cuu don hang', 'tra cuu don cua', 'tra cuu don',
                'xem don hang cua', 'xem don hang', 'xem don cua', 'xem don', 'cho xem don',
                'dang o trang thai nao', 'o trang thai nao', 'trang thai nao',
                'o bo phan nao', 'bo phan nao',
                'da san xuat chua', 'da in chua', 'da xong chua', 'xong chua',
                'dang o dau', 'o dau roi', 'o dau', 'nhu the nao', 'nhu nao',
                'cua khach hang', 'cua khach', 'khach hang', 'khach',
                'don hang nay', 'don nay', 'don hang do', 'don do', 'ma don hang', 'ma don', 'ma so', 'don so',
                'co don nao', 'co don', 'don hang', 'don', 'khong',
            ];
            foreach ($phraseStopwords as $phrase) {
                $norm = (string) preg_replace('/\b'.preg_quote($phrase, '/').'\b/', ' ', $norm);
            }
            $norm = trim((string) preg_replace('/\s+/', ' ', $norm));

            // Chuẩn hóa các cụm đa từ đọc chữ cái qua Mic tiếng Việt / tiếng Anh trước khi tách token
            $multiWordLetterRules = [
                '/\b(ve\s+kep|v\s+kep|vi\s+kep|be\s+kep|ve\s+dup|v\s+dup|vi\s+dup)\b/' => ' w ',
                '/\b(double\s+u|double\s+you|doulbe\s+yu|double\s+yu|doulbe\s+u|double\s+y|dup\s+bo\s+liu|dap\s+bo\s+liu|dup\s+liu|dap\s+liu|dup\s+bo\s+u|dap\s+bo\s+u)\b/' => ' w ',
                '/\b(i\s+dai|y\s+dai)\b/' => ' y ',
                '/\b(i\s+ngan|y\s+ngan)\b/' => ' i ',
                '/\b(et\s+xi|et\s+si|es\s+xi)(?=\s+[a-z0-9])\b/' => ' s ',
                '/\b(ich\s+xi|ich\s+si)\b/' => ' x ',
                '/\b(en\s+lo|e\s+lo)\b/' => ' l ',
                '/\b(em\s+mo)\b/' => ' m ',
                '/\b(en\s+no)\b/' => ' n ',
                '/\b(e\s+ro|a\s+ro)\b/' => ' r ',
            ];
            foreach ($multiWordLetterRules as $pattern => $replacement) {
                $norm = (string) preg_replace($pattern, $replacement, $norm);
            }
            $norm = trim((string) preg_replace('/\s+/', ' ', $norm));

            // Từ điển âm đọc chữ cái & chữ số cho mã đơn
            $spokenDigitMap = [
                'khong' => '0', 'zero' => '0',
                'mot' => '1', 'hai' => '2', 'ba' => '3', 'bon' => '4', 'nam' => '5',
                'sau' => '6', 'bay' => '7', 'tam' => '8', 'chin' => '9',
            ];
            $spokenSingleCharMap = array_merge($spokenDigitMap, [
                'a' => 'a', 'ay' => 'a', 'ei' => 'a', 'b' => 'b', 'be' => 'b', 'bo' => 'b', 'bi' => 'b',
                'c' => 'c', 'xe' => 'c', 'ce' => 'c', 'co' => 'c', 'd' => 'd', 'de' => 'd', 'do' => 'd', 'di' => 'd',
                'e' => 'e', 'f' => 'f', 'ep' => 'f', 'ef' => 'f', 'pho' => 'f', 'g' => 'g', 'gie' => 'g', 'go' => 'g',
                'h' => 'h', 'hat' => 'h', 'ho' => 'h', 'ech' => 'h', 'i' => 'i', 'j' => 'j', 'jay' => 'j',
                'k' => 'k', 'ca' => 'k', 'ka' => 'k', 'ko' => 'k', 'l' => 'l', 'lo' => 'l', 'el' => 'l',
                'm' => 'm', 'mo' => 'm', 'em' => 'm', 'n' => 'n', 'no' => 'n', 'en' => 'n', 'o' => 'o',
                'p' => 'p', 'pe' => 'p', 'q' => 'q', 'quy' => 'q', 'qui' => 'q', 'r' => 'r', 'ro' => 'r',
                's' => 's', 'et' => 's', 'es' => 's', 'so' => 's', 't' => 't', 'te' => 't', 'to' => 't',
                'u' => 'u', 'v' => 'v', 've' => 'v', 'w' => 'w', 'double' => 'w', 'x' => 'x', 'y' => 'y', 'z' => 'z',
            ]);
            $syllableAfterDigitMap = [
                'sy' => 'sy', 'suy' => 'sy', 'xuy' => 'sy',
                'si' => 'si', 'xi' => 'si',
            ];

            $rawTokens = $norm !== '' ? explode(' ', $norm) : [];
            $singleStopwords = [
                'xem', 'tim', 'kiem', 'tra', 'cuu', 'don', 'hang', 'nay',
                'cua', 'khach', 'dau', 'nhu', 'nao', 'trang', 'thai', 'tinh',
                'xong', 'chua', 'roi', 'ma', 'ngay', 'thang',
                'oi', 'nhe', 'nha', 'aj', 'giup', 'voi',
            ];
            $filteredTokens = [];
            foreach ($rawTokens as $tk) {
                if ($tk === '' || in_array($tk, $singleStopwords, true)) {
                    continue;
                }
                $filteredTokens[] = $tk;
            }

            $toSingleChar = static function (string $tk) use ($spokenSingleCharMap): ?string {
                if (strlen($tk) === 1 && ctype_alnum($tk)) {
                    return strtolower($tk);
                }

                return $spokenSingleCharMap[$tk] ?? null;
            };

            $cnt = count($filteredTokens);
            $tailMerged = false;

            // 4a. Ghép 4 từ cuối mã đơn (vd: "0 6 s y" -> "06SY")
            if (! $tailMerged && $cnt >= 4) {
                $t1 = $filteredTokens[$cnt - 4];
                $t2 = $filteredTokens[$cnt - 3];
                $t3 = $filteredTokens[$cnt - 2];
                $t4 = $filteredTokens[$cnt - 1];
                $c1 = $toSingleChar($t1);
                $c2 = $toSingleChar($t2);
                $c3 = $toSingleChar($t3);
                $c4 = $toSingleChar($t4);
                if ($c1 !== null && $c2 !== null && $c3 !== null && $c4 !== null) {
                    $comb4 = $c1.$c2.$c3.$c4;
                    $hasRawOrSpokenDigit = preg_match('/\d/', $t1.$t2.$t3.$t4)
                        || isset($spokenDigitMap[$t1]) || isset($spokenDigitMap[$t2])
                        || isset($spokenDigitMap[$t3]) || isset($spokenDigitMap[$t4]);
                    if (preg_match('/\d/', $comb4) && $hasRawOrSpokenDigit) {
                        array_splice($filteredTokens, $cnt - 4, 4, [$comb4]);
                        $tailMerged = true;
                    }
                }
            }

            // 4b. Ghép 3 từ cuối mã đơn (vd: "6 s y" -> "6SY")
            $cnt = count($filteredTokens);
            if (! $tailMerged && $cnt >= 3) {
                $t1 = $filteredTokens[$cnt - 3];
                $t2 = $filteredTokens[$cnt - 2];
                $t3 = $filteredTokens[$cnt - 1];
                $c1 = $toSingleChar($t1);
                $c2 = $toSingleChar($t2);
                $c3 = $toSingleChar($t3);

                if ($c2 === 's' && $c3 === null) {
                    if (in_array($t3, ['si', 'xi'], true)) {
                        $c3 = 'i';
                    } elseif (in_array($t3, ['sy', 'suy', 'xuy'], true)) {
                        $c3 = 'y';
                    }
                }

                if ($c1 !== null && $c2 !== null && $c3 !== null) {
                    $comb3 = $c1.$c2.$c3;
                    $hasRawSingleOrDigit = strlen($t1) === 1 || strlen($t2) === 1 || strlen($t3) === 1
                        || preg_match('/\d/', $t1.$t2.$t3)
                        || isset($spokenDigitMap[$t1]) || isset($spokenDigitMap[$t2]) || isset($spokenDigitMap[$t3]);
                    if ((preg_match('/\d/', $comb3) && $hasRawSingleOrDigit) || $cnt === 3) {
                        array_splice($filteredTokens, $cnt - 3, 3, [$comb3]);
                        $tailMerged = true;
                    }
                }
            }

            // 4c. Ghép 2 từ cuối mã đơn (vd: "6 si" -> "6si", "6 sy" -> "6sy")
            $cnt = count($filteredTokens);
            if (! $tailMerged && $cnt >= 2) {
                $t1 = $filteredTokens[$cnt - 2];
                $t2 = $filteredTokens[$cnt - 1];
                $d1 = (strlen($t1) === 1 && ctype_digit($t1)) ? $t1 : ($spokenDigitMap[$t1] ?? null);

                if ($d1 !== null) {
                    if (isset($syllableAfterDigitMap[$t2])) {
                        array_splice($filteredTokens, $cnt - 2, 2, [$d1.$syllableAfterDigitMap[$t2]]);
                        $tailMerged = true;
                    } elseif (
                        preg_match('/^[a-z0-9]{2}$/i', $t2)
                        && (ctype_digit($t1) || preg_match('/\d/', $t2) || $cnt === 2)
                    ) {
                        array_splice($filteredTokens, $cnt - 2, 2, [$d1.strtolower($t2)]);
                        $tailMerged = true;
                    } else {
                        $c2 = $toSingleChar($t2);
                        if ($c2 !== null && (ctype_digit($t1) || strlen($t2) === 1 || $cnt === 2)) {
                            array_splice($filteredTokens, $cnt - 2, 2, [$d1.$c2]);
                            $tailMerged = true;
                        }
                    }
                } elseif (preg_match('/^(?=.*\d)[a-z0-9]{2,3}$/i', $t1)) {
                    $c2 = $toSingleChar($t2);
                    if ($c2 !== null) {
                        array_splice($filteredTokens, $cnt - 2, 2, [strtolower($t1).$c2]);
                        $tailMerged = true;
                    } elseif (isset($syllableAfterDigitMap[$t2]) && strlen($t1) === 2 && ctype_digit($t1)) {
                        array_splice($filteredTokens, $cnt - 2, 2, [$t1.$syllableAfterDigitMap[$t2]]);
                        $tailMerged = true;
                    } elseif (preg_match('/^[a-z0-9]{1,2}$/i', $t2) && strlen($t1.$t2) <= 5) {
                        array_splice($filteredTokens, $cnt - 2, 2, [strtolower($t1.$t2)]);
                        $tailMerged = true;
                    }
                }
            }

            // Nhận diện mã đơn kiểu 2603D7 hoặc 6sy
            $customerTokens = [];
            foreach ($filteredTokens as $idx => $tk) {
                if ($tk === '') {
                    continue;
                }
                if ($codeToken === '' && preg_match('/^2\d{3}[a-z0-9]{2,6}$/i', $tk)) {
                    $codeToken = strtoupper($tk);

                    continue;
                }
                $isLastToken = ($idx === count($filteredTokens) - 1);
                $isOnlyToken = (count($filteredTokens) === 1);
                if (
                    $codeToken === ''
                    && ($isLastToken || $isOnlyToken || $idx === 0)
                    && (
                        preg_match('/^(?=.*\d)[a-z0-9]{2,5}$/i', $tk)
                        || ($isOnlyToken && preg_match('/^[a-z0-9]{3,5}$/i', $tk))
                    )
                ) {
                    $codeToken = strtoupper($tk);

                    continue;
                }

                $customerTokens[] = $tk;
            }

            $customerKeywords = implode(' ', $customerTokens);
        }

        // Nếu không có mã đơn, không có tên đơn chỉ định rõ, và chuỗi ngắn (ví dụ "thủy phạm"):
        if ($codeToken === '' && $orderNameQuery === '' && $customerKeywords !== '') {
            $orderNameQuery = $customerKeywords;
        }

        return [
            'raw_query' => $rawQuery,
            'normalized_query' => $norm,
            'code_token' => $codeToken,
            'order_name_query' => $orderNameQuery,
            'customer_keywords' => $customerKeywords,
            'target_date' => $targetDate,
            'target_month' => $targetMonth,
            'target_year' => $targetYear,
            'date_label' => $dateLabel,
        ];
    }

    /**
     * Rút gọn tên sản phẩm con theo đúng ngôn ngữ xưởng:
     * - "60x90", "Bàn khung 15x21", "Album", "Bàn 20x30"...
     */
    private function formatOrderItemShortName(OrderItem $item): string
    {
        $code = strtoupper(trim((string) $item->product_code));
        $name = trim((string) $item->product_name);

        $w = $item->width_cm ? rtrim(rtrim(number_format((float) $item->width_cm, 2, '.', ''), '0'), '.') : '';
        $h = $item->height_cm ? rtrim(rtrim(number_format((float) $item->height_cm, 2, '.', ''), '0'), '.') : '';
        $sizeStr = ($w !== '' && $h !== '') ? "{$w}x{$h}" : '';
        if ($sizeStr === '' && preg_match('/(\d{2,3}\s*[xX*×]\s*\d{2,3})/u', $name, $m)) {
            $sizeStr = strtolower(str_replace([' ', '*', '×'], ['', 'x', 'x'], $m[1]));
        }

        // 1. Album
        if ($item->isAlbumItem()) {
            return 'Album';
        }

        // 2. Bộ khung tự chọn / Khung T bộ
        if (str_starts_with($code, 'BKTC') || stripos($name, 'Bộ khung tự chọn') !== false) {
            return $sizeStr !== '' ? "Bộ khung tự chọn {$sizeStr}" : 'Bộ khung tự chọn';
        }
        if (preg_match('/^T(\d+)/i', $code, $m)) {
            return "Khung T{$m[1]}";
        }

        // 3. Ảnh bàn (mã bắt đầu bằng B + số, ví dụ B1521..., B2030..., B1318...)
        if (preg_match('/^B\d+/i', $code) || stripos($name, 'Ảnh bàn') !== false) {
            if ($item->isKhungTItem()) {
                return $sizeStr !== '' ? "Bàn khung {$sizeStr}" : 'Bàn khung';
            }

            return $sizeStr !== '' ? "Bàn {$sizeStr}" : 'Bàn';
        }

        // 4. Ảnh in giấy / Ép lụa / Kính / LED
        if (stripos($name, 'ép lụa') !== false || stripos($code, 'LUAMIN') !== false || stripos($code, 'LUABONG') !== false) {
            return $sizeStr !== '' ? "Ép lụa {$sizeStr}" : 'Ép lụa';
        }
        if (preg_match('/^(IN|AIN)\d+/i', $code)) {
            return $sizeStr !== '' ? "Ảnh in {$sizeStr}" : 'Ảnh in';
        }
        if (stripos($code.' '.$name, 'kính') !== false || str_starts_with($code, 'KINH')) {
            return $sizeStr !== '' ? "Kính {$sizeStr}" : 'Kính';
        }
        if (preg_match('/(?<![a-z0-9])led/iu', $code.' '.$name)) {
            return $sizeStr !== '' ? "LED {$sizeStr}" : 'LED';
        }

        // 5. Ảnh phóng & các cỡ tiêu chuẩn (60x90, 50x75, 40x60...)
        if ($sizeStr !== '') {
            return $sizeStr;
        }

        return $name !== '' ? $name : ($code !== '' ? $code : 'Sản phẩm');
    }

    /**
     * Format thông tin đơn hàng + danh sách đơn con + trạng thái 3 bộ phận (Sản Xuất, Khung T, Album).
     */
    private function formatOrderForQuickSearch(Order $order, array $activeRemindBySource = [], string $userEmail = ''): array
    {
        $rawCustomer = trim((string) ($order->delivery_name ?: ($order->shop_name ?: ($order->customer_name ?: 'Khách hàng'))));
        $cleanCustomer = trim((string) preg_replace('/(_OHĐ|\s*-\s*HĐ\s*KO\s*GIÁ)$/iu', '', $rawCustomer));

        $orderStatusLabel = $order->status ? Order::statusLabel($order->status) : 'Đang xử lý';

        $deptMeta = [
            'go' => [
                'key' => 'go',
                'label' => 'Phòng Gỗ',
                'source' => 'DEPT_REMIND_GO',
                'total_count' => 0,
                'completed_count' => 0,
                'pending_count' => 0,
                'pending_items' => [],
            ],
            'khung_t' => [
                'key' => 'khung_t',
                'label' => 'Khung T',
                'source' => 'DEPT_REMIND_KHUNG_T',
                'total_count' => 0,
                'completed_count' => 0,
                'pending_count' => 0,
                'pending_items' => [],
            ],
            'album' => [
                'key' => 'album',
                'label' => 'Phòng In',
                'source' => 'DEPT_REMIND_ALBUM',
                'total_count' => 0,
                'completed_count' => 0,
                'pending_count' => 0,
                'pending_items' => [],
            ],
            'print_trung' => [
                'key' => 'print_trung',
                'label' => 'Phòng In',
                'source' => 'DEPT_REMIND_PRINT_TRUNG',
                'total_count' => 0,
                'completed_count' => 0,
                'pending_count' => 0,
                'pending_items' => [],
            ],
        ];

        $formattedItems = [];
        foreach ($order->items as $item) {
            $itemDepartments = $this->resolveItemReminderDepartments($item);
            $deptKey = $itemDepartments[0] ?? 'go';
            if (! isset($deptMeta[$deptKey])) {
                $deptKey = 'go';
                $itemDepartments = ['go'];
            }

            $shortName = $this->formatOrderItemShortName($item);

            $isItemDone = $item->status === 'produced'
                || ! empty($item->cnc_confirmed_at)
                || ! empty($item->cnc_confirmed_by)
                || in_array($order->status, ['produced', 'delivering', 'delivered'], true);

            $isItemPrinted = ! $isItemDone && (
                ! empty($item->print_confirmed_at)
                || ! empty($item->print_confirmed_by)
                || in_array($item->status, ['in_production', 'printed'], true)
                || in_array($order->status, ['in_production', 'printed'], true)
            );

            if (in_array($order->status, ['cancelled', 'delivered', 'delivering'], true)) {
                $statusTone = $order->status;
            } elseif ($isItemDone) {
                $statusTone = 'produced';
            } elseif ($isItemPrinted) {
                $statusTone = 'printed';
            } elseif ($order->status === 'printing' || $item->status === 'printing') {
                $statusTone = 'printing';
            } else {
                $statusTone = 'created';
            }
            $statusLabel = Order::statusLabel($statusTone);
            $isCompleted = in_array($statusTone, ['cancelled', 'delivered', 'delivering', 'produced'], true);

            foreach ($itemDepartments as $itemDeptKey) {
                if (! isset($deptMeta[$itemDeptKey])) {
                    continue;
                }
                $deptMeta[$itemDeptKey]['total_count']++;
                if ($this->isDepartmentReminderWorkDone($order, $item, $itemDeptKey)) {
                    $deptMeta[$itemDeptKey]['completed_count']++;
                } else {
                    $deptMeta[$itemDeptKey]['pending_count']++;
                    $deptMeta[$itemDeptKey]['pending_items'][] = $shortName;
                }
            }

            $formattedItems[] = [
                'id' => $item->id,
                'short_name' => $shortName,
                'product_name' => (string) ($item->product_name ?: $item->product_code ?: $shortName),
                'product_code' => (string) ($item->product_code ?? ''),
                'quantity' => (int) ($item->quantity ?: 1),
                'department' => $deptKey,
                'department_label' => $deptMeta[$deptKey]['label'],
                'status_label' => $statusLabel,
                'status_tone' => $statusTone,
                'is_completed' => $isCompleted,
                'print_confirmed_at' => $item->print_confirmed_at ? Carbon::parse($item->print_confirmed_at)->format('H:i d/m') : null,
                'cnc_confirmed_at' => $item->cnc_confirmed_at ? Carbon::parse($item->cnc_confirmed_at)->format('H:i d/m') : null,
            ];
        }

        $isOrderTerminal = in_array($order->status, ['produced', 'delivering', 'delivered', 'cancelled'], true);
        $departmentsOut = [];
        $userEmail = strtolower(trim($userEmail));
        $allowedDeptForEmail = $this->reminderDepartmentForEmail($userEmail);
        foreach (['go', 'khung_t', 'album', 'print_trung'] as $dKey) {
            $d = $deptMeta[$dKey];
            $source = $d['source'];
            $activeAlert = $activeRemindBySource[$source.'|'.$order->code] ?? null;
            $departmentsOut[] = [
                'key' => $d['key'],
                'label' => $d['label'],
                'total_count' => $d['total_count'],
                'completed_count' => $d['completed_count'],
                'pending_count' => $d['pending_count'],
                'pending_items' => array_values(array_unique($d['pending_items'])),
                'can_remind' => $d['pending_count'] > 0 && ! $isOrderTerminal && $allowedDeptForEmail === $dKey,
                'is_reminding' => $activeAlert !== null,
                'remind_alert_id' => $activeAlert ? (int) $activeAlert->id : null,
            ];
        }

        return [
            'id' => $order->id,
            'code' => (string) $order->code,
            'short_code' => strlen((string) $order->code) > 3 ? substr((string) $order->code, -3) : (string) $order->code,
            'customer_display' => $cleanCustomer,
            'shop_name' => (string) ($order->shop_name ?? ''),
            'customer_name' => (string) ($order->customer_name ?? ''),
            'delivery_name' => (string) ($order->delivery_name ?? ''),
            'couple_name' => (string) ($order->couple_name ?? ''),
            'status' => (string) $order->status,
            'status_label' => $orderStatusLabel,
            'created_at' => $order->created_at ? Carbon::parse($order->created_at)->format('H:i - d/m/Y') : '',
            'created_date' => $order->created_at ? Carbon::parse($order->created_at)->toDateString() : '',
            'total_items' => count($formattedItems),
            'completed_items' => count(array_filter($formattedItems, fn ($i) => $i['is_completed'])),
            'items' => $formattedItems,
            'departments' => $departmentsOut,
        ];
    }

    private function isAuthorizedStaffForQuickSearch(Request $request): bool
    {
        $user = $request->user('sanctum');
        if ($user instanceof User && $user->is_staff === User::IS_STAFF) {
            if (method_exists($user, 'isShipper') && $user->isShipper()) {
                return false;
            }

            return true;
        }

        $expected = (string) config('services.workshop.callback_token');
        $token = (string) $request->header('X-WORKSHOP-TOKEN', $request->input('token', ''));
        if ($expected !== '' && hash_equals($expected, $token)) {
            return true;
        }

        return false;
    }

    /**
     * Tìm kiếm nhanh trạng thái đơn hàng bằng giọng nói hoặc gõ chữ trên Header.
     * GET /api/admin/orders/quick-status-search?q=...&date=...
     */
    public function quickOrderStatusSearch(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedStaffForQuickSearch($request)) {
            return response()->json(['success' => false, 'message' => 'Không có quyền truy cập'], 401);
        }

        $this->syncDepartmentRemindAlerts();

        $rawQuery = trim((string) $request->input('q', ''));
        $explicitDate = trim((string) $request->input('date', ''));

        if ($rawQuery === '' && $explicitDate === '') {
            return response()->json([
                'success' => false,
                'message' => 'Vui lòng nhập hoặc đọc mã đơn / tên khách hàng cần tìm.',
            ], 422);
        }

        $parsed = $this->extractSpokenSearchParts($rawQuery, $explicitDate ?: null);
        $codeToken = $parsed['code_token'];
        $customerKeywords = $parsed['customer_keywords'];
        $orderNameQuery = $parsed['order_name_query'] ?? '';
        $targetDate = $parsed['target_date'];
        $targetMonth = $parsed['target_month'] ?? null;
        $targetYear = $parsed['target_year'] ?? null;

        // Nếu sau khi lọc từ đệm mà cả code_token, customer_keywords và order_name_query đều rỗng, dùng trực tiếp chuỗi gốc đã chuẩn hóa
        if ($codeToken === '' && $customerKeywords === '' && $orderNameQuery === '' && $parsed['normalized_query'] !== '') {
            $fallbackNorm = $parsed['normalized_query'];
            if (preg_match('/^(?=.*\d)[a-z0-9]{2,10}$/i', $fallbackNorm)) {
                $codeToken = strtoupper($fallbackNorm);
            } else {
                $customerKeywords = $fallbackNorm;
                $orderNameQuery = $fallbackNorm;
            }
        }

        $orderNameAscii = self::slugifyViSearch($orderNameQuery);
        $orderNameTokens = array_values(array_filter(explode(' ', $orderNameAscii), fn ($w) => strlen($w) >= 2));

        $query = Order::with(['items.product.category'])
            ->whereNotNull('code');

        if ($targetDate) {
            $query->whereDate('created_at', $targetDate);
        } elseif ($targetMonth && $targetYear) {
            $query->whereYear('created_at', $targetYear)
                ->whereMonth('created_at', $targetMonth);
        } else {
            $query->where('created_at', '>=', Carbon::now()->subDays(60));
        }

        // Tạo danh sách biến thể đồng âm I <-> Y cho mã đơn (vd: đọc "6si" hoặc "6sy" qua Mic đều tìm ra cả 6SI và 6SY)
        $codeVariants = [];
        if ($codeToken !== '') {
            $codeVariants[] = $codeToken;
            $iySwapped = strtr($codeToken, ['I' => 'Y', 'Y' => 'I']);
            if ($iySwapped !== $codeToken) {
                $codeVariants[] = $iySwapped;
            }
            $onlyI = str_replace('Y', 'I', $codeToken);
            if (! in_array($onlyI, $codeVariants, true)) {
                $codeVariants[] = $onlyI;
            }
            $onlyY = str_replace('I', 'Y', $codeToken);
            if (! in_array($onlyY, $codeVariants, true)) {
                $codeVariants[] = $onlyY;
            }
        }

        // Lọc trước trên SQL bằng các từ khóa để tối ưu hiệu năng
        if ($codeToken !== '' && $customerKeywords === '' && $orderNameAscii === '') {
            // Chỉ có mã đơn
            $query->where(function ($q) use ($codeVariants, $codeToken) {
                foreach ($codeVariants as $variant) {
                    $q->orWhere('code', 'like', '%'.$variant.'%');
                }
                if (strlen($codeToken) === 2 && ctype_digit($codeToken[0]) && ctype_alpha($codeToken[1])) {
                    $q->orWhere('code', 'like', '%'.$codeToken[0].'_'.$codeToken[1]);
                }
            });
        } elseif ($customerKeywords !== '' && $orderNameAscii !== '' && $customerKeywords !== $orderNameAscii) {
            // Có cả khách hàng VÀ tên đơn hàng cụ thể
            $query->where(function ($q) use ($customerKeywords) {
                $q->where('customer_name', 'like', '%'.$customerKeywords.'%')
                    ->orWhere('shop_name', 'like', '%'.$customerKeywords.'%')
                    ->orWhere('delivery_name', 'like', '%'.$customerKeywords.'%');
            });
            $query->where(function ($q) use ($orderNameQuery, $orderNameAscii, $orderNameTokens) {
                if ($orderNameQuery !== '') {
                    $q->orWhere('couple_name', 'like', '%'.$orderNameQuery.'%');
                }
                if ($orderNameAscii !== '') {
                    $q->orWhere('couple_name', 'like', '%'.$orderNameAscii.'%');
                }
                foreach ($orderNameTokens as $t) {
                    $q->orWhere('couple_name', 'like', '%'.$t.'%');
                }
            });
        } elseif ($orderNameAscii !== '') {
            // Có tên đơn hàng (hoặc câu ngắn không phân định rõ khách / đơn)
            $query->where(function ($q) use ($orderNameQuery, $orderNameAscii, $orderNameTokens, $customerKeywords) {
                if ($orderNameQuery !== '') {
                    $q->orWhere('couple_name', 'like', '%'.$orderNameQuery.'%');
                }
                if ($orderNameAscii !== '') {
                    $q->orWhere('couple_name', 'like', '%'.$orderNameAscii.'%');
                }
                foreach ($orderNameTokens as $t) {
                    $q->orWhere('couple_name', 'like', '%'.$t.'%');
                }
                if ($customerKeywords !== '') {
                    $q->orWhere('customer_name', 'like', '%'.$customerKeywords.'%')
                        ->orWhere('shop_name', 'like', '%'.$customerKeywords.'%')
                        ->orWhere('delivery_name', 'like', '%'.$customerKeywords.'%');
                }
            });
        } elseif ($customerKeywords !== '') {
            // Chỉ có tên khách hàng
            $query->where(function ($q) use ($customerKeywords) {
                $q->where('customer_name', 'like', '%'.$customerKeywords.'%')
                    ->orWhere('shop_name', 'like', '%'.$customerKeywords.'%')
                    ->orWhere('delivery_name', 'like', '%'.$customerKeywords.'%')
                    ->orWhere('couple_name', 'like', '%'.$customerKeywords.'%');
            });
        }

        $candidates = $query->orderByDesc('id')->limit(($targetDate || $targetMonth) ? 250 : 400)->get();

        // Chấm điểm so khớp mã đơn + tên đơn unaccented + tên khách unaccented
        $customerKwNoMr = trim((string) preg_replace('/\b(mr|ms|mrs|anh|chi|em|co|chu|bac)\b/', ' ', $customerKeywords));
        $customerKwNoMr = trim((string) preg_replace('/\s+/', ' ', $customerKwNoMr));

        $scored = [];
        foreach ($candidates as $ord) {
            $ordCode = strtoupper((string) $ord->code);
            $codeMatched = false;
            $codeScore = 0;

            if ($codeToken !== '') {
                if ($ordCode === $codeToken) {
                    $codeMatched = true;
                    $codeScore = 100;
                } elseif (str_ends_with($ordCode, $codeToken)) {
                    $codeMatched = true;
                    $codeScore = 90;
                } else {
                    foreach ($codeVariants as $variant) {
                        if ($variant === $codeToken) {
                            continue;
                        }
                        if ($ordCode === $variant) {
                            $codeMatched = true;
                            $codeScore = max($codeScore, 95);
                        } elseif (str_ends_with($ordCode, $variant)) {
                            $codeMatched = true;
                            $codeScore = max($codeScore, 85);
                        }
                    }

                    if (! $codeMatched) {
                        if (str_contains($ordCode, $codeToken)) {
                            $codeMatched = true;
                            $codeScore = 60;
                        } elseif (
                            strlen($codeToken) === 2
                            && ctype_digit($codeToken[0])
                            && ctype_alpha($codeToken[1])
                            && preg_match('/'.preg_quote($codeToken[0], '/').'[A-Z0-9]'.preg_quote($codeToken[1], '/').'$/', $ordCode)
                        ) {
                            $codeMatched = true;
                            $codeScore = 80;
                        }
                    }
                }
            }

            // Chấm điểm so khớp Tên đơn hàng / Tên lô / couple_name Unaccented
            $ordCoupleNameAscii = self::slugifyViSearch((string) $ord->couple_name);
            $orderNameMatched = false;
            $orderNameScore = 0;

            if ($orderNameAscii !== '') {
                if ($ordCoupleNameAscii !== '') {
                    if ($ordCoupleNameAscii === $orderNameAscii) {
                        $orderNameMatched = true;
                        $orderNameScore = 180; // Khớp tuyệt đối không dấu
                    } elseif (str_contains($ordCoupleNameAscii, $orderNameAscii)) {
                        $orderNameMatched = true;
                        $orderNameScore = 140; // Chứa nguyên cụm
                    } else {
                        $hitCount = 0;
                        foreach ($orderNameTokens as $t) {
                            if (str_contains($ordCoupleNameAscii, $t)) {
                                $hitCount++;
                            }
                        }
                        if (! empty($orderNameTokens) && $hitCount === count($orderNameTokens)) {
                            $orderNameMatched = true;
                            $orderNameScore = 110; // Khớp tất cả các từ trong cụm
                        } elseif ($hitCount > 0 && count($orderNameTokens) >= 2 && $hitCount >= count($orderNameTokens) - 1) {
                            $orderNameMatched = true;
                            $orderNameScore = 70; // Khớp phần lớn các từ
                        } elseif ($hitCount > 0) {
                            $orderNameMatched = true;
                            $orderNameScore = 20 * $hitCount;
                        }
                    }
                }
            }

            // Chấm điểm so khớp Khách hàng Unaccented
            $custMatched = false;
            $custScore = 0;
            if ($customerKeywords !== '') {
                $custHaystack = self::slugifyViSearch(
                    implode(' ', [
                        (string) $ord->delivery_name,
                        (string) $ord->shop_name,
                        (string) $ord->customer_name,
                    ])
                );

                if ($custHaystack !== '') {
                    if (str_contains($custHaystack, $customerKeywords)) {
                        $custMatched = true;
                        $custScore = 80;
                    } elseif ($customerKwNoMr !== '' && str_contains($custHaystack, $customerKwNoMr)) {
                        $custMatched = true;
                        $custScore = 70;
                    } else {
                        $kwParts = array_filter(explode(' ', $customerKwNoMr ?: $customerKeywords), fn ($w) => strlen($w) >= 2);
                        if (! empty($kwParts)) {
                            $hitCount = 0;
                            foreach ($kwParts as $w) {
                                if (str_contains($custHaystack, $w)) {
                                    $hitCount++;
                                }
                            }
                            if ($hitCount === count($kwParts)) {
                                $custMatched = true;
                                $custScore = 60;
                            } elseif ($hitCount > 0 && count($kwParts) >= 2 && $hitCount >= count($kwParts) - 1) {
                                $custMatched = true;
                                $custScore = 35;
                            }
                        }
                    }
                }
            }

            // Quyết định giữ lại đơn và tính điểm tổng hợp
            if ($customerKeywords !== '' && $orderNameAscii !== '' && $customerKeywords !== $orderNameAscii) {
                // Yêu cầu tìm đơn của khách A có tên lô B
                if ($custMatched && $orderNameMatched) {
                    $scored[] = ['order' => $ord, 'score' => $orderNameScore + $custScore + 80];
                } elseif ($orderNameMatched && $orderNameScore >= 110) {
                    $scored[] = ['order' => $ord, 'score' => $orderNameScore];
                } elseif ($custMatched && $custScore >= 70) {
                    $scored[] = ['order' => $ord, 'score' => $custScore];
                }
            } elseif ($orderNameAscii !== '') {
                if ($orderNameMatched) {
                    $scored[] = ['order' => $ord, 'score' => $orderNameScore + $custScore];
                } elseif ($custMatched) {
                    $scored[] = ['order' => $ord, 'score' => $custScore];
                }
            } elseif ($codeToken !== '' && $customerKeywords !== '') {
                if ($codeMatched && $custMatched) {
                    $scored[] = ['order' => $ord, 'score' => $codeScore + $custScore + 50];
                } elseif ($codeMatched && $codeScore >= 85) {
                    $scored[] = ['order' => $ord, 'score' => $codeScore];
                }
            } elseif ($codeToken !== '') {
                if ($codeMatched) {
                    $scored[] = ['order' => $ord, 'score' => $codeScore];
                }
            } elseif ($customerKeywords !== '') {
                if ($custMatched) {
                    $scored[] = ['order' => $ord, 'score' => $custScore];
                }
            } elseif ($targetDate || $targetMonth) {
                $scored[] = ['order' => $ord, 'score' => 10];
            }
        }

        // Lọc bớt các ứng viên điểm quá thấp nếu đã có đơn khớp cao (tránh rác)
        if (! empty($scored)) {
            $maxScore = max(array_column($scored, 'score'));
            if ($maxScore >= 100) {
                $scored = array_filter($scored, fn ($item) => $item['score'] >= 60);
            }
        }

        usort($scored, function ($a, $b) {
            if ($b['score'] !== $a['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $b['order']->id <=> $a['order']->id;
        });

        $topOrders = array_slice(array_column($scored, 'order'), 0, 10);
        $orderCodes = array_values(array_filter(array_map(fn ($o) => $o->code, $topOrders)));

        $activeRemindBySource = [];
        if (! empty($orderCodes)) {
            $reminds = DB::table('system_alerts')
                ->where('status', 'pending')
                ->whereIn('source', ['DEPT_REMIND_GO', 'DEPT_REMIND_KHUNG_T', 'DEPT_REMIND_ALBUM', 'DEPT_REMIND_PRINT_TRUNG'])
                ->whereIn('order_code', $orderCodes)
                ->get(['id', 'source', 'order_code']);
            foreach ($reminds as $r) {
                $activeRemindBySource[$r->source.'|'.$r->order_code] = $r;
            }
        }

        $formattedOrders = array_map(
            fn ($o) => $this->formatOrderForQuickSearch($o, $activeRemindBySource, (string) ($request->user('sanctum')?->email ?? '')),
            $topOrders
        );

        return response()->json([
            'success' => true,
            'parsed' => $parsed,
            'count' => count($formattedOrders),
            'orders' => $formattedOrders,
        ]);
    }

    /**
     * Nhân viên ấn nút "Báo" dưới tên bộ phận (Sản Xuất / Khung T / Album)
     * để loa của bộ phận đó đọc nhắc lặp lại mỗi 15 giây cho đến khi bấm "Đã nghe" hoặc quét xong.
     * POST /api/admin/orders/remind-department
     */
    public function remindDepartment(Request $request): JsonResponse
    {
        if (! $this->isAuthorizedStaffForQuickSearch($request)) {
            return response()->json(['success' => false, 'message' => 'Không có quyền truy cập'], 401);
        }
        $user = $request->user('sanctum');

        $orderId = (int) $request->input('order_id', 0);
        $orderCode = trim((string) $request->input('order_code', ''));
        $department = strtolower(trim((string) $request->input('department', '')));

        $deptMap = [
            'go' => ['label' => 'Phòng Gỗ', 'source' => 'DEPT_REMIND_GO'],
            'khung_t' => ['label' => 'Khung T', 'source' => 'DEPT_REMIND_KHUNG_T'],
            'album' => ['label' => 'Album', 'source' => 'DEPT_REMIND_ALBUM'],
            'print_trung' => ['label' => 'Phòng In', 'source' => 'DEPT_REMIND_PRINT_TRUNG'],
        ];

        $allowedManualDept = $this->reminderDepartmentForEmail($user?->email);

        if (! isset($deptMap[$department]) || $allowedManualDept !== $department) {
            return response()->json([
                'success' => false,
                'message' => 'Tài khoản này không được phép gửi nhắc cho bộ phận đã chọn.',
            ], 403);
        }

        $order = Order::with(['items.product.category'])
            ->when($orderId > 0, fn ($q) => $q->where('id', $orderId))
            ->when($orderId <= 0 && $orderCode !== '', fn ($q) => $q->where('code', $orderCode))
            ->first();

        if (! $order) {
            return response()->json([
                'success' => false,
                'message' => 'Không tìm thấy đơn hàng cần báo.',
            ], 404);
        }

        if (in_array($order->status, ['produced', 'delivering', 'delivered', 'cancelled'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Đơn hàng này đã hoàn thành sản xuất hoặc đã giao/hủy.',
            ], 422);
        }

        $pendingNames = [];
        foreach ($order->items as $item) {
            if (! in_array($department, $this->resolveItemReminderDepartments($item), true)) {
                continue;
            }
            if (! $this->isDepartmentReminderWorkDone($order, $item, $department)) {
                $pendingNames[] = $this->formatOrderItemShortName($item);
            }
        }

        $pendingNames = array_values(array_unique($pendingNames));
        if (empty($pendingNames)) {
            return response()->json([
                'success' => false,
                'message' => "Bộ phận {$deptMap[$department]['label']} không còn sản phẩm nào chưa hoàn thành trong đơn #{$order->code}.",
            ], 422);
        }

        $deptLabel = $deptMap[$department]['label'];
        $source = $deptMap[$department]['source'];
        $rawCustomer = trim((string) ($order->delivery_name ?: ($order->shop_name ?: ($order->customer_name ?: 'Khách hàng'))));
        $cleanCustomer = trim((string) preg_replace('/(_OHĐ|\s*-\s*HĐ\s*KO\s*GIÁ)$/iu', '', $rawCustomer));
        $shortCode = strlen((string) $order->code) > 3 ? substr((string) $order->code, -3) : (string) $order->code;
        $spokenCode = $this->formatSpokenOrderCode($shortCode);
        $pendingStr = implode(', ', $pendingNames);

        $title = "Nhắc {$deptLabel}: Đơn {$cleanCustomer} (#{$shortCode}) còn {$pendingStr}";
        $message = "Khách hàng {$cleanCustomer}, mã đơn {$spokenCode}, còn thiếu {$pendingStr}.";

        // Đóng bản ghi cũ cùng bộ phận + cùng mã đơn (nếu có) và tạo bản ghi mới để kích hoạt chuông ngay lập tức
        DB::table('system_alerts')
            ->where('status', 'pending')
            ->where('source', $source)
            ->where('order_code', $order->code)
            ->update([
                'status' => 'resolved',
                'resolved_at' => Carbon::now(),
                'resolved_by' => 'Gửi nhắc lại',
                'updated_at' => Carbon::now(),
            ]);

        $alertId = DB::table('system_alerts')->insertGetId([
            'source' => $source,
            'order_code' => $order->code,
            'customer_name' => $cleanCustomer,
            'severity' => 'critical',
            'title' => $title,
            'message' => $message,
            'error_detail' => json_encode([
                'department' => $department,
                'department_label' => $deptLabel,
                'pending_items' => $pendingNames,
                'short_code' => $shortCode,
                'triggered_by' => $user ? $user->name : 'Nhân viên',
            ], JSON_UNESCAPED_UNICODE),
            'status' => 'pending',
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        \Log::info("[SystemAlert] Đã phát loa nhắc bộ phận {$deptLabel} cho đơn {$order->code} (alert #{$alertId}): {$pendingStr}");

        return response()->json([
            'success' => true,
            'alert_id' => $alertId,
            'department' => $department,
            'department_label' => $deptLabel,
            'message' => "Đã phát loa báo bộ phận {$deptLabel} (lặp lại mỗi 15 giây cho đến khi bộ phận bấm Đã nghe hoặc quét xong)!",
        ]);
    }
}
