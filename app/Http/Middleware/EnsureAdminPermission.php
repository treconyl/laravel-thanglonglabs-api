<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminPermission
{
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

        // Lớp 2: đối chiếu quyền lấy từ DB (không tin abilities gắn trong token).
        if ($abilities !== []) {
            $grantedKeys = $user->loadMissing('roles.permissions')
                ->roles
                ->flatMap
                ->permissions
                ->pluck('key')
                ->filter()
                ->unique();

            foreach ($abilities as $ability) {
                if (! $grantedKeys->contains($ability)) {
                    return $this->deny('Bạn không có quyền thực hiện thao tác này (yêu cầu quyền "'.$ability.'").');
                }
            }
        }

        return $next($request);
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
