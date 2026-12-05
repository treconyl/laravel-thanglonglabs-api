<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Concerns\ThrottlesLogin;
use App\Http\Controllers\Controller;
use App\Http\Resources\User\AuthUserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Admin\Http\Requests\LoginRequest;

class AuthController extends Controller
{
    use ThrottlesLogin;

    public function login(LoginRequest $request): JsonResponse
    {
        $email = mb_strtolower(trim((string) $request->input('email')));
        $password = (string) $request->input('password');

        $throttleKey = $this->loginThrottleKey($request, $email);
        if ($throttled = $this->throttledLogin($throttleKey)) {
            return $throttled;
        }

        $user = User::with(['wallet', 'roles.permissions'])
            ->where('email', $email)
            ->first();

        // A customer account gets the same answer as a wrong password: the admin login must
        // not reveal which emails exist as customers, nor their approval status.
        if (! $user || ! Hash::check($password, $user->password) || $user->is_staff !== 'staff') {
            return $this->apiResponse(false, 'Thông tin đăng nhập không đúng.');
        }

        RateLimiter::clear($throttleKey);

        if ($user->status !== 'active') {
            return $this->apiResponse(false, match ($user->status) {
                'pending' => 'Đăng ký của bạn đang chờ duyệt. Vui lòng chờ xác nhận.',
                'inactive' => 'Tài khoản của bạn đang bị tạm ngưng. Vui lòng liên hệ hỗ trợ.',
                'banned' => 'Tài khoản của bạn đã bị khóa. Không thể truy cập.',
                default => 'Trạng thái tài khoản không hợp lệ.',
            });
        }

        $deviceName = $request->header('X-Device-Name')
            ?? mb_strimwidth((string) $request->userAgent(), 0, 255, '');
        if (! $deviceName) {
            $deviceName = 'admin';
        }

        // Không xoá token cũ của các tài khoản xưởng/in ấn để tránh việc đăng nhập ở kiosk quét làm văng trình duyệt chính:
        $isWorkshopAccount = (method_exists($user, 'isIn') && $user->isIn())
            || (method_exists($user, 'isProductionDepartment') && $user->isProductionDepartment())
            || in_array(mb_strtolower($user->username ?? ''), (array) config('brand.workshop_kiosk_usernames'), true);

        if (! $isWorkshopAccount) {
            $user->tokens()->where('name', $deviceName)->delete();
        }

        $abilities = $user->roles
            ->flatMap(fn ($role) => $role->permissions)
            ->pluck('key')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $plainTextToken = $user->createToken($deviceName, $abilities)->plainTextToken;

        $user->setHidden(['password', 'remember_token', 'roles']);

        return $this->apiResponse(true, 'Đăng nhập thành công', [
            ...(new AuthUserResource($user))->resolve(),
            // Danh sách key quyền gộp từ mọi role của tài khoản (vd: "viewAny-user").
            // FE admin dùng để ẩn/hiện menu + nút; trả ở cấp mảng ngoài vì quan hệ
            // `roles` đã bị setHidden() ở trên.
            'permissions' => $abilities,
            'token' => $plainTextToken,
            'session_lifetime' => config('session.lifetime'),
            'redirect_url' => '/admin/settings',
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return $this->apiResponse(true, 'Đăng xuất thành công');
    }
}
