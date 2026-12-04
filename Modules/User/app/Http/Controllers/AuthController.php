<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Concerns\ThrottlesLogin;
use App\Http\Controllers\Controller;
use App\Http\Resources\User\AuthUserResource;
use App\Models\User;
use App\Notifications\Auth\PasswordResetNotification;
use App\Notifications\Auth\VerifyEmailOtpNotification;
use App\Notifications\Auth\WelcomeNotification;
use App\Services\ActivityService;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Modules\User\Http\Requests\Auth\ForgotPasswordRequest;
use Modules\User\Http\Requests\Auth\ResetPasswordRequest;
use Modules\User\Http\Requests\Authenticate\LoginRequest;
use Modules\User\Http\Requests\Authenticate\RegisterRequest;
use Modules\User\Http\Requests\User\ChangePasswordRequest;
use Throwable;

class AuthController extends Controller
{
    use ThrottlesLogin;

    /**
     * Tài khoản nhân viên/quản trị (`is_staff = staff`) KHÔNG được tạo phiên ở app khách.
     *
     * Lý do là rò rỉ dữ liệu, không phải chuyện phân vai cho đẹp: mọi endpoint `/v1/user`
     * lọc đơn bằng {@see User::visibleOrderUserIds()}, mà hàm đó trả `null` (= KHÔNG lọc gì)
     * cho tài khoản staff. Nên một phiên khách của tài khoản staff nhìn thấy đơn của TOÀN BỘ
     * khách hàng — đã xảy ra thật với the owner account: 2 đơn của chính mình nhưng
     * danh sách hiện đủ 514 đơn của 110 khách.
     *
     * Chiều ngược lại (khách đăng nhập trang quản trị) đã chặn sẵn ở
     * {@see \Modules\Admin\Http\Controllers\AuthController::login()}.
     *
     * ⚠️ App nội bộ React Native (giao hàng + quét ảnh ở xưởng) đăng nhập qua
     * `/v1/admin/login` chứ KHÔNG qua đây — đã kiểm chứng bằng `personal_access_tokens`:
     * token của nó (`okhttp/*`, `MobileApp/*`) mang abilities theo role, còn token do
     * cổng khách phát ra luôn là `["*"]`. Vì vậy chặn ở đây không đụng tới giao hàng.
     * Đừng "nới" chốt này cho app RN — nó không cần.
     */
    public const STAFF_LOGIN_BLOCKED_MESSAGE = 'Tài khoản nhân viên vui lòng đăng nhập tại trang quản trị.';

    /** TTL OTP (phút) */
    protected int $otpTtlMinutes = 10;

    /** Số lần thử tối đa trước khi khoá OTP hiện tại */
    protected int $maxVerifyAttempts = 5;

    /** Throttle resend OTP (giây) */
    protected int $resendCooldownSeconds = 60;

    public function __construct(
        protected ActivityService $activityService,
        protected UserNotificationService $notifications,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        try {
            $refCode = trim((string) ($request->input('ref') ?? $request->cookie('affiliate_ref', '')));
            $referrer = $refCode !== '' ? User::where('affiliate_code', $refCode)->first() : null;

            $user = User::create([
                'name' => $request->input('name'),
                'username' => 'u_'.Str::random(8),
                'shop_name' => $request->input('shop_name'),
                'tax_code' => $request->input('tax_code'),
                'email' => $request->input('email'),
                'phone' => $request->input('phone'),
                'password' => Hash::make($request->input('password')),
                'affiliate_code' => Str::random(20),
                'referred_by_id' => optional($referrer)->id,
                'status' => User::PENDING,
                'is_staff' => User::IS_USER,
                'description' => 'Đăng ký qua '.$request->input('contact_method'),
                'heard_from' => $request->input('heard_from'),
            ]);

            // Tạo OTP + set hết hạn
            $otp = $this->generateOtp();
            $user->email_verification_code = $otp;
            $user->email_verification_expires_at = Carbon::now()->addMinutes($this->otpTtlMinutes);
            $user->email_verification_attempts = 0;
            $user->save();

            $this->seedResendCooldown($user->email);

            try {
                $user->notify(new VerifyEmailOtpNotification($otp, $this->otpTtlMinutes));
            } catch (Throwable $e) {
                logger()->error('Failed to send verify email OTP: '.$e->getMessage());
            }

            return $this->apiResponse(true, 'Đăng ký thành công. Vui lòng kiểm tra email để lấy mã xác minh.', [
                'user_id' => $user->id,
                'email' => $user->email,
                'otp_ttl_minutes' => $this->otpTtlMinutes,
            ]);
        } catch (Throwable $e) {
            logger($e);

            return $this->apiResponse(false, 'Đã có lỗi khi đăng ký. '.$e->getMessage());
        }
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $login = trim((string) $request->input('login'));
        $password = (string) $request->input('password');
        $isEmailLogin = filter_var($login, FILTER_VALIDATE_EMAIL) !== false;

        $throttleKey = $this->loginThrottleKey($request, $login);
        if ($throttled = $this->throttledLogin($throttleKey)) {
            return $throttled;
        }

        $user = User::query()
            ->when(
                $isEmailLogin,
                fn ($query) => $query->where('email', mb_strtolower($login)),
                fn ($query) => $query->where('phone', $login),
            )
            ->first();
        if (! $user || ! Hash::check($password, $user->password)) {
            return $this->refuse('credentials', 'Thông tin đăng nhập không đúng.');
        }

        RateLimiter::clear($throttleKey);

        if ($user->is_staff === User::IS_STAFF) {
            return $this->refuse('staff', self::STAFF_LOGIN_BLOCKED_MESSAGE, 403);
        }

        if (empty($user->email_verified_at)) {
            return $this->refuse('unverified', 'Email của bạn chưa được xác minh. Vui lòng kiểm tra hộp thư để lấy mã xác minh.', 403, [
                'email' => $user->email,
            ]);
        }

        if ($user->status !== User::ACTIVE) {
            return $this->refuse($user->status === User::PENDING ? 'pending' : 'locked', match ($user->status) {
                User::PENDING => 'Đăng ký của bạn đang chờ duyệt. Vui lòng chờ xác nhận.',
                User::INACTIVE => 'Tài khoản của bạn đang bị tạm ngưng. Vui lòng liên hệ hỗ trợ.',
                User::BANNED => 'Tài khoản của bạn đã bị khóa. Không thể truy cập.',
                default => 'Trạng thái tài khoản không hợp lệ.',
            }, 403);
        }

        $plainTextToken = $user->createToken('api')->plainTextToken;

        $user->load(['wallet', 'roles']);
        $user->setHidden(['password', 'remember_token']);
        $user->token = $plainTextToken;

        // Ghi activity đăng nhập
        $this->activityService->log([
            'user_id' => $user->id,
            'action' => 'Auth: Login',
            'action_type' => 'auth',
            'metadata' => [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ],
        ]);

        $this->notifications->login($user, (string) $request->ip(), (string) $request->userAgent());

        return $this->apiResponse(true, 'Đăng nhập thành công', [
            ...(new AuthUserResource($user))->resolve(),
            'token' => $plainTextToken,
            'session_lifetime' => config('session.lifetime'),
            'redirect_url' => '/admin/settings',
        ]);
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->password = Hash::make($request->input('password'));
        $user->save();

        $this->notifications->passwordChanged($user);

        return $this->apiResponse(true, 'Đổi mật khẩu thành công');
    }

    public function logout(Request $request): JsonResponse
    {
        $request->currentAccessToken()->delete();

        return $this->apiResponse(true, 'Đăng xuất thành công');
    }

    /**
     * Xác minh OTP email
     * POST: { email: string, code: string }
     * Thành công: set verified_at + GỬI MAIL CHÀO MỪNG ngay tại đây (đã move từ UserObserver).
     */
    public function verifyEmailOtp(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'email' => 'required|email',
            'code' => 'required|string|min:6|max:6',
        ]);

        if ($v->fails()) {
            return $this->refuse('invalid', $v->errors()->first());
        }

        $user = User::where('email', mb_strtolower(trim((string) $request->input('email'))))->first();
        if (! $user) {
            return $this->refuse('invalid', 'Không tìm thấy người dùng.');
        }

        if (! empty($user->email_verified_at)) {
            // Nếu đã verify trước đó, vẫn có thể gửi lại mail chào mừng nếu cần
            return $this->apiResponse(true, 'Email đã được xác minh.', [
                'verified' => true,
                'verified_at' => $user->email_verified_at,
            ]);
        }

        // Quá hạn?
        if (empty($user->email_verification_expires_at) || Carbon::now()->greaterThan($user->email_verification_expires_at)) {
            return $this->refuse('expired', 'Mã xác minh đã hết hạn. Vui lòng yêu cầu mã mới.');
        }

        // Quá số lần thử?
        if ($user->email_verification_attempts >= $this->maxVerifyAttempts) {
            return $this->refuse('rate_limited', 'Quá nhiều lần thử. Vui lòng yêu cầu mã mới.', 429);
        }

        // So khớp mã
        if (trim($request->input('code')) !== (string) $user->email_verification_code) {
            $user->increment('email_verification_attempts');

            return $this->refuse('invalid', 'Mã không hợp lệ. Vui lòng thử lại.');
        }

        // Thành công: set verified + clear OTP fields
        $user->email_verified_at = Carbon::now();
        $user->email_verification_code = null;
        $user->email_verification_expires_at = null;
        $user->email_verification_attempts = 0;
        $user->save();

        try {
            $user->notify(new WelcomeNotification);
        } catch (Throwable $e) {
            logger()->error('Failed to send welcome notification after verify: '.$e->getMessage());
        }

        return $this->apiResponse(true, 'Xác minh email thành công.', [
            'verified' => true,
            'verified_at' => $user->email_verified_at,
        ]);
    }

    /**
     * Gửi lại OTP xác minh email
     */
    public function resendEmailOtp(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($v->fails()) {
            return $this->refuse('invalid', $v->errors()->first());
        }

        /** @var User|null $user */
        $user = User::where('email', mb_strtolower(trim((string) $request->input('email'))))->first();
        if (! $user) {
            return $this->refuse('invalid', 'Không tìm thấy người dùng.');
        }

        if (! empty($user->email_verified_at)) {
            return $this->apiResponse(true, 'Email đã được xác minh.');
        }

        $key = $this->resendCooldownKey($user->email);
        $cooldownEndsAt = Cache::get($key);
        if ($cooldownEndsAt !== null) {
            $remain = max(1, (int) $cooldownEndsAt - now()->getTimestamp());

            return $this->refuse('rate_limited', "Vui lòng chờ {$remain} giây trước khi yêu cầu mã mới.", 429, ['retry_after' => $remain]);
        }

        $otp = $this->generateOtp();
        $user->email_verification_code = $otp;
        $user->email_verification_expires_at = Carbon::now()->addMinutes($this->otpTtlMinutes);
        $user->email_verification_attempts = 0;
        $user->save();

        $this->seedResendCooldown($user->email);

        try {
            $user->notify(new VerifyEmailOtpNotification($otp, $this->otpTtlMinutes));
        } catch (Throwable $e) {
            logger()->error('Failed to resend verify email OTP: '.$e->getMessage());

            return $this->refuse('unavailable', 'Không gửi được mã xác minh. Vui lòng thử lại sau.', 503);
        }

        return $this->apiResponse(true, 'Mã xác minh mới đã được gửi đến email của bạn.', [
            'otp_ttl_minutes' => $this->otpTtlMinutes,
        ]);
    }

    /* ====================== Password Reset ====================== */
    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $user = User::where('email', mb_strtolower(trim((string) $request->input('email'))))->first();

        if ($user && $user->status === User::ACTIVE) {
            $token = Password::createToken($user);
            $ttl = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

            $resetUrl = rtrim((string) config('app.frontend_url'), '/')
                .'/auth/user/reset-password?token='.urlencode($token)
                .'&email='.urlencode($user->email);

            try {
                $user->notify(new PasswordResetNotification($token, $resetUrl, $ttl));
            } catch (Throwable $e) {
                logger()->error('Failed to send password reset notification: '.$e->getMessage());
            }
        }

        return $this->apiResponse(true, 'Đã gửi liên kết đặt lại mật khẩu đến email của bạn.');
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $payload = [
            'email' => strtolower(trim($request->input('email'))),
            'password' => $request->input('password'),
            'password_confirmation' => $request->input('password_confirmation'),
            'token' => $request->input('token'),
        ];

        $broker = Password::broker(config('auth.defaults.passwords', 'users'));

        $status = $broker->reset($payload, function ($user, $password) {
            $user->forceFill(['password' => Hash::make($password)])->save();
            $user->tokens()->delete();
        });

        return match ($status) {
            Password::PASSWORD_RESET => $this->apiResponse(true, 'Đặt lại mật khẩu thành công.'),
            Password::INVALID_TOKEN => $this->refuse('invalid', 'Mã đặt lại mật khẩu không hợp lệ hoặc đã hết hạn. Vui lòng yêu cầu mã mới.'),
            Password::INVALID_USER => $this->refuse('invalid', 'Không tìm thấy email.'),
            Password::RESET_THROTTLED => $this->refuse('rate_limited', 'Quá nhiều lần thử. Vui lòng thử lại sau.', 429),
            default => (function () use ($status) {
                logger()->warning('[PasswordReset] Unknown broker status', ['status' => $status]);

                return $this->refuse('unavailable', 'Đặt lại mật khẩu thất bại.', 500);
            })(),
        };
    }

    /* ====================== Helpers ====================== */
    /**
     * A refusal the apps branch on: stable `code` next to the Vietnamese message.
     *
     * @param  array<string, mixed>  $result
     */
    private function refuse(string $code, string $message, int $httpStatus = 422, array $result = []): JsonResponse
    {
        return response()->json(['status' => false, 'code' => $code, 'message' => $message, 'result' => $result], $httpStatus);
    }

    protected function generateOtp(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    protected function resendCooldownKey(string $email): string
    {
        return 'otp_resend_cooldown:'.sha1(strtolower($email));
    }

    protected function seedResendCooldown(string $email): void
    {
        $key = $this->resendCooldownKey($email);
        Cache::put($key, now()->addSeconds($this->resendCooldownSeconds)->getTimestamp(), $this->resendCooldownSeconds);
    }
}
