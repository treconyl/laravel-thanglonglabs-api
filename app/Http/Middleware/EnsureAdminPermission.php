<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminPermission
{
    /**
     * /v1/admin prefixes any staff member may reach without a dedicated key (as before the default-deny
     * switch). `admin`, `roles`, `permissions`, `settings` and `wallet` are left out on purpose: every route
     * there names its own key. A new prefix is denied until it is added here or its routes name a key.
     */
    private const STAFF_PREFIXES = [
        'logout', 'me', 'overview', 'monthly-revenue-report', 'materials', 'supply-orders', 'app-config',
        'post', 'page', 'category', 'customer', 'discounts', 'frame-combos', 'products', 'products-bulk-duplicate',
        'product-categories', 'face-types', 'frame-groups', 'frame-types', 'orders', 'announcements',
        'daily-reports', 'builder', 'activity-logs', 'transport-addresses', 'upload', 'uploads', 'notifications',
        'tickets', 'device-tokens', 'mobile-ops',
    ];

    /**
     * Chặn route admin theo quyền (permission key) — hàng rào THẬT ở tầng server.
     *
     * Frontend admin đã ẩn menu/nút theo `permissions` trả về lúc đăng nhập, nhưng
     * ẩn UI chỉ là trải nghiệm: ai cũng gọi thẳng endpoint bằng curl được. Middleware
     * này mới là lớp chặn thật, kiểm ĐỦ HAI lớp:
     *
     * 1. Tài khoản phải là nhân sự nội bộ (`is_staff = staff`). Nhóm route `/v1/admin`
     *    chỉ gắn `auth:sanctum`, KHÔNG kiểm lại `is_staff`, nên token của KHÁCH vẫn
     *    qua được tầng auth và chạm tới controller admin.
     * 2. Quyền đọc TỪ DB qua quan hệ `roles.permissions`.
     *
     * ⚠️ TUYỆT ĐỐI KHÔNG thay bước 2 bằng `tokenCan()`:
     * `Modules/User/app/Http/Controllers/AuthController.php` tạo token khách bằng
     * `createToken('api')` mà KHÔNG truyền abilities → Sanctum mặc định cấp `['*']`
     * → `tokenCan('create-order')` trả TRUE cho MỌI KHÁCH HÀNG. Đọc quyền từ DB còn
     * tránh được token cũ bị stale khi admin đổi role của nhân viên.
     *
     * Ký hiệu dùng ở route (nhận quyền qua tham số, không hard-code):
     *   ->middleware('admin.permission:create-order')
     * Truyền nhiều quyền thì phải có ĐỦ tất cả (AND):
     *   ->middleware('admin.permission:viewAny-order,update-order')
     *
     * @param  string  ...$abilities  Danh sách `permissions.key` bắt buộc phải có
     */
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $user = $request->user();

        // Lớp 1: chỉ nhân sự nội bộ mới được chạm vào khu vực quản trị.
        if (! $user instanceof User || $user->is_staff !== User::IS_STAFF) {
            return $this->deny('Tài khoản của bạn không có quyền truy cập khu vực quản trị.');
        }

        $user->loadMissing('roles.permissions');

        // super-admin has every key, including ones created later by hand on the Roles screen.
        if ($user->isSuperAdmin()) {
            return $next($request);
        }

        // Bare `admin.permission` (the /v1/admin group guard) is default-deny: the route must also carry a
        // keyed guard (checked by that instance) or sit under a prefix in STAFF_PREFIXES.
        if ($abilities === []) {
            return $this->hasKeyedGuard($request) || in_array($this->adminPrefix($request), self::STAFF_PREFIXES, true)
                ? $next($request)
                : $this->deny('Bạn không có quyền thực hiện thao tác này.');
        }

        // Lớp 2: đối chiếu quyền lấy từ DB (không tin abilities gắn trong token).
        $grantedKeys = $user->roles->flatMap->permissions->pluck('key')->filter()->unique();

        foreach ($abilities as $ability) {
            if (! $grantedKeys->contains($ability)) {
                return $this->deny('Bạn không có quyền thực hiện thao tác này (yêu cầu quyền "'.$ability.'").');
            }
        }

        return $next($request);
    }

    private function hasKeyedGuard(Request $request): bool
    {
        foreach ($request->route()?->gatherMiddleware() ?? [] as $middleware) {
            if (is_string($middleware) && (str_starts_with($middleware, 'admin.permission:') || str_starts_with($middleware, self::class.':'))) {
                return true;
            }
        }

        return false;
    }

    /** First path segment after `v1/admin/`, e.g. `orders` for `api/v1/admin/orders/{id}`. */
    private function adminPrefix(Request $request): string
    {
        return explode('/', Str::after((string) $request->route()?->uri(), 'v1/admin/'))[0];
    }

    /**
     * Trả 403 theo đúng khuôn phản hồi chung của API (`status`/`message`/`result`).
     */
    private function deny(string $message): JsonResponse
    {
        return response()->json([
            'status' => false,
            'message' => $message,
            'result' => null,
        ], Response::HTTP_FORBIDDEN);
    }
}
