<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RevenueSecurityGuard
{
    /** Minimum length when the revenue password is set or changed. */
    public const MIN_PASSWORD_LENGTH = 8;

    private const TOKEN_TTL_SECONDS = 600; // 10 phút tối đa cho 1 phiên mở, và tự hủy ngay khi rời tab

    private const MAX_FAILED_ATTEMPTS = 5;

    private const LOCKOUT_MINUTES = 15;

    public static function configPath(): string
    {
        return storage_path('app/revenue_security_config.json');
    }

    public static function logsPath(): string
    {
        return storage_path('app/revenue_access_logs.json');
    }

    /**
     * The stored config. There is no default password: on a fresh install `password_hash` is null
     * until a super-admin sets one ({@see setInitialPassword()}).
     *
     * @return array{password_hash: ?string, updated_at?: ?string, updated_by?: ?string, version: int}
     */
    public static function getConfig(): array
    {
        $path = self::configPath();
        $decoded = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
        if (! is_array($decoded)) {
            return ['password_hash' => null, 'version' => 1];
        }

        // Legacy configs may hold the password in plain text under `password`.
        $decoded['password_hash'] = ($decoded['password_hash'] ?? null) ?: (($decoded['password'] ?? null) ?: null);
        $decoded['version'] = (int) ($decoded['version'] ?? 1);
        unset($decoded['password']);

        return $decoded;
    }

    public static function isConfigured(): bool
    {
        return self::getConfig()['password_hash'] !== null;
    }

    public static function verifyPassword(string $password): bool
    {
        $config = self::getConfig();
        $stored = (string) $config['password_hash'];
        if ($stored === '' || $password === '') {
            return false;
        }

        if (Hash::info($stored)['algoName'] !== 'unknown') {
            return Hash::check($password, $stored);
        }

        // Plain-text legacy value: compare in constant time, then store it hashed (same version,
        // so open sessions stay valid).
        if (! hash_equals($stored, $password)) {
            return false;
        }
        self::writeConfig(['password_hash' => bcrypt($password)] + $config);

        return true;
    }

    /**
     * First-time setup on a fresh install. Refused (false) once a password exists.
     */
    public static function setInitialPassword(string $password, string $updatedBy): bool
    {
        if (self::isConfigured()) {
            return false;
        }
        self::updatePassword($password, $updatedBy);

        return true;
    }

    public static function updatePassword(string $newPassword, string $updatedBy): void
    {
        self::writeConfig([
            'password_hash' => bcrypt($newPassword),
            'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            'updated_by' => $updatedBy,
            'version' => self::getConfig()['version'] + 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private static function writeConfig(array $config): void
    {
        @file_put_contents(self::configPath(), json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public static function extractToken(Request $request): string
    {
        $headerToken = trim((string) $request->header('X-Revenue-Token', ''));
        if ($headerToken !== '') {
            return $headerToken;
        }

        return trim((string) $request->input('revenue_token', ''));
    }

    public static function isUnlocked(Request $request, ?string $sectionLabel = null): bool
    {
        $user = $request->user();
        if (! $user) {
            return false;
        }

        $token = self::extractToken($request);
        if ($token === '' || strlen($token) < 24) {
            return false;
        }

        $version = (int) (self::getConfig()['version'] ?? 1);
        $uid = (int) $user->id;
        $cacheKey = "revenue_unlock_v{$version}_u{$uid}_{$token}";
        $sessionData = Cache::get($cacheKey);
        if (! is_array($sessionData)) {
            return false;
        }

        $currentSanctumId = (int) (optional($user->currentAccessToken())->id ?? 0);
        if (! empty($sessionData['sanctum_token_id']) && $currentSanctumId > 0 && (int) $sessionData['sanctum_token_id'] !== $currentSanctumId) {
            return false;
        }

        if ($sectionLabel !== null && ! empty($sessionData['log_id'])) {
            self::updateLogSection((string) $sessionData['log_id'], $sectionLabel);
        }

        return true;
    }

    public static function attemptUnlock(Request $request, string $password, string $section = 'Mục Doanh thu'): array
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            return [
                'status' => false,
                'http_code' => 401,
                'message' => 'Chưa đăng nhập.',
            ];
        }

        $uid = (int) $user->id;
        $ip = self::resolveClientIp($request);
        $lockoutKey = "revenue_pin_lockout_u{$uid}_".md5($ip);
        $attempts = (int) Cache::get($lockoutKey, 0);

        if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
            self::appendLog($request, $user, 'locked_out', $section, 'Bị tạm khóa do nhập sai mật khẩu quá 5 lần');

            return [
                'status' => false,
                'http_code' => 429,
                'message' => 'Bạn đã nhập sai mật khẩu quá 5 lần. Vui lòng thử lại sau 15 phút.',
            ];
        }

        if (! self::isConfigured()) {
            return [
                'status' => false,
                'http_code' => 409,
                'code' => 'REVENUE_PASSWORD_NOT_SET',
                'password_set' => false,
                'message' => 'Chưa đặt mật khẩu Doanh thu. Super-Admin cần đặt mật khẩu lần đầu.',
            ];
        }

        $isValid = self::verifyPassword($password);
        $config = self::getConfig();

        if (! $isValid) {
            $newAttempts = $attempts + 1;
            Cache::put($lockoutKey, $newAttempts, now()->addMinutes(self::LOCKOUT_MINUTES));
            self::appendLog(
                $request,
                $user,
                'unlock_failed',
                $section,
                "Nhập sai mật khẩu Doanh thu (lần {$newAttempts}/".self::MAX_FAILED_ATTEMPTS.')'
            );

            $remaining = max(0, self::MAX_FAILED_ATTEMPTS - $newAttempts);

            return [
                'status' => false,
                'http_code' => 403,
                'message' => $remaining > 0
                    ? "Mật khẩu không đúng! Còn {$remaining} lần thử."
                    : 'Nhập sai quá 5 lần. Đã khóa tạm thời 15 phút và gửi cảnh báo bảo mật.',
            ];
        }

        Cache::forget($lockoutKey);

        $token = Str::random(48);
        $version = (int) ($config['version'] ?? 1);
        $cacheKey = "revenue_unlock_v{$version}_u{$uid}_{$token}";
        $logId = 'rev_'.Carbon::now()->format('YmdHis').'_'.Str::lower(Str::random(6));

        Cache::put($cacheKey, [
            'user_id' => $uid,
            'sanctum_token_id' => (int) (optional($user->currentAccessToken())->id ?? 0),
            'log_id' => $logId,
            'unlocked_at' => Carbon::now()->toDateTimeString(),
        ], now()->addSeconds(self::TOKEN_TTL_SECONDS));

        self::appendLog($request, $user, 'unlock_success', $section, 'Đã nhập đúng mật khẩu và mở xem', $logId);

        return [
            'status' => true,
            'http_code' => 200,
            'message' => 'Mở khóa bảo mật Doanh thu thành công.',
            'revenue_token' => $token,
            'expires_in' => self::TOKEN_TTL_SECONDS,
        ];
    }

    public static function lock(Request $request): void
    {
        $user = $request->user();
        if (! $user) {
            return;
        }

        $token = self::extractToken($request);
        if ($token === '') {
            return;
        }

        $uid = (int) $user->id;
        $version = (int) (self::getConfig()['version'] ?? 1);
        $cacheKey = "revenue_unlock_v{$version}_u{$uid}_{$token}";
        Cache::forget($cacheKey);
    }

    public static function appendLog(
        Request $request,
        User $user,
        string $event,
        string $section,
        string $note = '',
        ?string $logId = null
    ): void {
        $logs = self::getRecentLogs(200);
        $ip = self::resolveClientIp($request);
        $ua = trim((string) ($request->header('X-Device-Name') ?: $request->userAgent()));
        $roles = method_exists($user, 'roles')
            ? $user->roles()->pluck('name')->map(fn ($r) => strtolower(trim((string) $r)))->all()
            : [$user->role ?? 'staff'];
        if (empty($roles) && ! empty($user->role)) {
            $roles = [(string) $user->role];
        }

        $isOwner = $user->isSystemOwner();
        $deviceInfo = self::describeDevice($ua, (string) $user->name);
        $networkLabel = self::classifyNetwork($ip);

        $entry = [
            'id' => $logId ?: ('rev_'.Carbon::now()->format('YmdHis').'_'.Str::lower(Str::random(6))),
            'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
            'time_display' => Carbon::now()->format('H:i:s d/m/Y'),
            'user_id' => (int) $user->id,
            'user_name' => (string) $user->name,
            'username' => (string) ($user->username ?: $user->email ?: ('ID#'.$user->id)),
            'roles' => $roles,
            'is_owner' => $isOwner,
            'event' => $event, // unlock_success | unlock_failed | locked_out
            'section' => $section,
            'viewed_details' => $section,
            'note' => $note,
            'ip' => $ip,
            'network_label' => $networkLabel,
            'device_name' => $deviceInfo['device_name'],
            'os_browser' => $deviceInfo['os_browser'],
        ];

        array_unshift($logs, $entry);
        $logs = array_slice($logs, 0, 200);

        @file_put_contents(self::logsPath(), json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public static function updateLogSection(string $logId, string $detail): void
    {
        $logs = self::getRecentLogs(200);
        $changed = false;

        foreach ($logs as &$entry) {
            if (($entry['id'] ?? '') === $logId) {
                $current = (string) ($entry['viewed_details'] ?? $entry['section'] ?? '');
                $parts = array_values(array_filter(array_map('trim', explode(' • ', $current))));
                if (! in_array($detail, $parts, true)) {
                    $parts[] = $detail;
                    $entry['viewed_details'] = implode(' • ', array_slice($parts, 0, 6));
                    $changed = true;
                }
                break;
            }
        }
        unset($entry);

        if ($changed) {
            @file_put_contents(self::logsPath(), json_encode($logs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }

    public static function getRecentLogs(int $limit = 50): array
    {
        $path = self::logsPath();
        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) @file_get_contents($path), true);
        if (! is_array($decoded)) {
            return [];
        }

        return array_slice($decoded, 0, $limit);
    }

    public static function clearLogs(): void
    {
        @file_put_contents(self::logsPath(), json_encode([], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private static function resolveClientIp(Request $request): string
    {
        $forwarded = trim((string) $request->header('X-Forwarded-For', ''));
        if ($forwarded !== '') {
            $first = trim(explode(',', $forwarded)[0]);
            if ($first !== '' && $first !== '127.0.0.1' && $first !== '::1') {
                return $first;
            }
        }

        $realIp = trim((string) ($request->header('CF-Connecting-IP') ?: $request->header('X-Real-IP') ?: $request->ip()));
        if ($realIp !== '' && $realIp !== '127.0.0.1' && $realIp !== '::1') {
            return $realIp;
        }

        // Tra cứu từ mobile_ops_security_audit.json nếu request đi qua Next.js proxy nội bộ
        $auditFile = storage_path('app/mobile_ops_security_audit.json');
        if (is_file($auditFile)) {
            $raw = json_decode((string) @file_get_contents($auditFile), true);
            $ua = trim((string) ($request->header('X-Device-Name') ?: $request->userAgent()));
            if (is_array($raw) && isset($raw['ua_ip_map'][$ua]['ip'])) {
                return (string) $raw['ua_ip_map'][$ua]['ip'];
            }
        }

        return $realIp ?: 'unknown';
    }

    private static function describeDevice(string $ua, string $userName): array
    {
        $uaLower = strtolower($ua);
        if (str_contains($uaLower, 'iphone')) {
            return [
                'device_name' => "📱 iPhone ({$userName})",
                'os_browser' => 'iOS • Safari',
            ];
        }
        if (str_contains($uaLower, 'android')) {
            return [
                'device_name' => "📱 Điện thoại Android ({$userName})",
                'os_browser' => 'Android • Chrome',
            ];
        }
        if (str_contains($uaLower, 'macintosh') || str_contains($uaLower, 'mac os x')) {
            return [
                'device_name' => "💻 MacBook ({$userName})",
                'os_browser' => 'macOS • Browser',
            ];
        }
        if (str_contains($uaLower, 'windows nt')) {
            return [
                'device_name' => "🖥️ Máy tính Windows ({$userName})",
                'os_browser' => 'Windows 10/11 • Browser',
            ];
        }

        return [
            'device_name' => "🌐 Trình duyệt Web ({$userName})",
            'os_browser' => Str::limit($ua, 45),
        ];
    }

    private static function classifyNetwork(string $ip): string
    {
        $auditFile = storage_path('app/mobile_ops_security_audit.json');
        $workshopIps = (array) config('services.workshop.trusted_ips');
        if (is_file($auditFile)) {
            $raw = json_decode((string) @file_get_contents($auditFile), true);
            if (is_array($raw['workshop_trusted_ips'] ?? null)) {
                $workshopIps = $raw['workshop_trusted_ips'];
            }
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
}
