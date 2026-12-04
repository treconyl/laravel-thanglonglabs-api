<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\User\AuthUserResource;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\ActivityService;
use Google\Client as GoogleClient;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Throwable;

class SocialAuthController extends Controller
{
    /**
     * Liên kết Google có sẵn nhưng email Google khác email tài khoản và nhân viên chưa xác nhận.
     * Cố ý không nói liên kết đang ở tài khoản nào: người bấm chưa chắc là chủ tài khoản đó.
     */
    public const LINKED_EMAIL_MISMATCH_MESSAGE = 'Email Google không khớp với tài khoản đã liên kết. Vui lòng liên hệ cửa hàng để được hỗ trợ.';

    protected array $providers = ['google'];

    protected ActivityService $activityService;

    public function __construct(ActivityService $activityService)
    {
        $this->activityService = $activityService;
    }

    /** Lấy URL SPA callback (ưu tiên query spa_redirect, fallback env/config) */
    protected function spaRedirectUrl(Request $request): string
    {
        return (string) ($request->query('spa_redirect')
            ?? config('app.frontend_url')
            ?? env('FRONTEND_URL', '/'));
    }

    /** Redirect sang provider (stateless), nhúng state chứa spa_redirect */
    public function redirectToProvider(Request $request, string $provider): RedirectResponse
    {
        if (! in_array($provider, $this->providers, true)) {
            abort(404, 'Nhà cung cấp đăng nhập không được hỗ trợ.');
        }

        $spaRedirect = $this->spaRedirectUrl($request);
        $state = base64_encode(json_encode([
            'spa_redirect' => $spaRedirect,
            'nonce' => Str::random(16),
            'ts' => time(),
        ]));

        /** @var AbstractProvider $driver */
        $driver = Socialite::driver($provider);

        return $driver->stateless()
            ->with(['state' => $state, 'prompt' => 'select_account'])
            ->redirectUrl(config("services.$provider.redirect"))
            ->redirect();
    }

    /** Callback từ provider -> phát token -> redirect về SPA */
    public function handleProviderCallback(Request $request, string $provider): RedirectResponse
    {
        if (! in_array($provider, $this->providers, true)) {
            abort(404, 'Nhà cung cấp đăng nhập không được hỗ trợ.');
        }

        $stateRaw = (string) $request->query('state', '');
        $state = $this->parseState($stateRaw);
        $spaRedirect = $state['spa_redirect'] ?? $this->spaRedirectUrl($request);
        $refCode = trim((string) ($request->query('ref') ?? $request->cookie('affiliate_ref', '')));
        $referrer = $refCode !== '' ? User::where('affiliate_code', $refCode)->first() : null;

        try {

            /** @var AbstractProvider $driver */
            $driver = Socialite::driver($provider);

            $googleUser = $driver->stateless()
                ->redirectUrl(config("services.$provider.redirect"))
                ->user();

            $providerId = (string) ($googleUser->getId() ?? '');
            $providerEmail = (string) ($googleUser->getEmail() ?? '');
            $providerName = (string) ($googleUser->getName() ?? $googleUser->getNickname() ?? '');
            $avatar = (string) ($googleUser->getAvatar() ?? '');

            if ($providerId === '' || $providerEmail === '') {
                return $this->finishWithError($spaRedirect, 'Tài khoản đăng nhập thiếu mã định danh hoặc email.');
            }

            [$user, $createdFresh, $social] = DB::transaction(function () use (
                $provider,
                $providerId,
                $providerEmail,
                $providerName,
                $avatar,
                $referrer

            ) {
                $social = SocialAccount::where([
                    'provider' => $provider,
                    'provider_id' => $providerId,
                ])->first();

                if ($social) {
                    $user = $social->user;
                    $createdFresh = false;
                } else {
                    $user = User::where('email', $providerEmail)->first();

                    if (! $user) {
                        $username = Str::slug($providerName ?: explode('@', $providerEmail)[0]);
                        if ($username === '') {
                            $username = Str::random(12);
                        }
                        if (User::where('username', $username)->exists()) {
                            $username .= '_'.Str::random(4);
                        }

                        $user = User::create([
                            'name' => $providerName ?: explode('@', $providerEmail)[0],
                            'email' => $providerEmail,
                            'password' => Hash::make(Str::random(40)),
                            'password_set_at' => null,
                            'status' => User::PENDING,
                            'is_staff' => User::IS_USER,
                            'username' => $username,
                            'image' => $avatar,
                            'email_verified_at' => Carbon::now(),
                            'description' => "Đăng ký qua $provider",
                            'affiliate_code' => Str::random(20),
                            'referred_by_id' => optional($referrer)->id,
                        ]);
                        $createdFresh = true;
                    } else {
                        $createdFresh = false;
                        if (empty($user->email_verified_at)) {
                            $user->email_verified_at = Carbon::now();
                        }
                        if (empty($user->image) && $avatar) {
                            $user->image = $avatar;
                        }
                        $user->save();
                    }

                    $social = SocialAccount::updateOrCreate(
                        [
                            'provider' => $provider,
                            'provider_id' => $providerId,
                        ],
                        [
                            'user_id' => $user->id,
                            'provider_email' => $providerEmail,
                            'provider_name' => $providerName,
                            'avatar' => $avatar,
                        ]
                    );
                }

                return [$user, $createdFresh, $social];
            });

            // Chặn TRƯỚC khi báo trạng thái tài khoản: người bấm chưa chắc là chủ tài khoản đó.
            if ($this->linkedEmailMismatch($social, $user, $providerEmail)) {
                $this->logBlockedSocialLogin($request, $provider, $social, $user, $providerEmail);

                return $this->finishWithError($spaRedirect, self::LINKED_EMAIL_MISMATCH_MESSAGE);
            }

            if ((string) $user->status !== User::ACTIVE) {
                $msg = match ((string) $user->status) {
                    User::PENDING => 'Đăng ký của bạn đang chờ duyệt. Vui lòng chờ xác nhận.',
                    User::INACTIVE => 'Tài khoản của bạn đang bị tạm ngưng. Vui lòng liên hệ hỗ trợ.',
                    User::BANNED => 'Tài khoản của bạn đã bị khóa. Không thể truy cập.',
                    default => 'Trạng thái tài khoản không hợp lệ.',
                };

                return $this->finishWithError($spaRedirect, $msg);
            }

            // Đăng nhập Google là đường vòng vào app khách — phải chặn staff y như
            // login mật khẩu, nếu không chốt kia thành vô nghĩa. Đây CHÍNH LÀ đường
            // mà the owner account đã dùng (token `auth_token`, abilities `["*"]`).
            if ($user->is_staff === User::IS_STAFF) {
                return $this->finishWithError($spaRedirect, AuthController::STAFF_LOGIN_BLOCKED_MESSAGE);
            }

            $newToken = $user->createToken('auth_token');
            $token = $newToken->plainTextToken;

            // Log activity login via social — kèm liên kết, email Google và token để truy ngược
            // "Google nào mở phiên nào" (trước chỉ có provider/ip, phải dựng lại từ nhiều bảng).
            $this->activityService->log([
                'user_id' => $user->id,
                'action' => 'Auth: Social Login',
                'action_type' => 'auth',
                'metadata' => [
                    'provider' => $provider,
                    'ip' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'social_account_id' => $social->id,
                    'provider_email' => $providerEmail,
                    'token_id' => $newToken->accessToken->id,
                ],
            ]);

            return $this->finishWithSuccess($spaRedirect, $token);
        } catch (Throwable $e) {
            Log::error('Social login failed', [
                'provider' => $provider,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->finishWithError($spaRedirect, 'Xác thực thất bại. Vui lòng thử lại.');
        }
    }

    /**
     * Mobile Google login (One Tap / Native Sign-In).
     * Input: { id_token: string, ref?: string }
     */
    public function handleGoogleOneTap(Request $request): JsonResponse
    {
        try {
            $payload = $this->verifiedGooglePayload($request);
            if ($payload instanceof JsonResponse) {
                return $payload;
            }

            $provider = 'google';
            $providerId = $payload['id'];
            $providerEmail = $payload['email'];
            $providerName = $payload['name'];
            $avatar = $payload['avatar'];

            $refCode = trim((string) ($request->input('ref') ?? $request->cookie('affiliate_ref', '')));
            $referrer = $refCode !== '' ? User::where('affiliate_code', $refCode)->first() : null;

            [$user, $social] = DB::transaction(function () use (
                $provider,
                $providerId,
                $providerEmail,
                $providerName,
                $avatar,
                $referrer
            ) {
                $social = SocialAccount::where([
                    'provider' => $provider,
                    'provider_id' => $providerId,
                ])->first();

                if ($social) {
                    $user = $social->user;
                } else {
                    $user = User::where('email', $providerEmail)->first();

                    if (! $user) {
                        $username = Str::slug($providerName ?: explode('@', $providerEmail)[0]);
                        if ($username === '') {
                            $username = Str::random(12);
                        }
                        if (User::where('username', $username)->exists()) {
                            $username .= '_'.Str::random(4);
                        }

                        $user = User::create([
                            'name' => $providerName ?: explode('@', $providerEmail)[0],
                            'email' => $providerEmail,
                            'password' => Hash::make(Str::random(40)),
                            'password_set_at' => null,
                            'status' => User::PENDING,
                            'is_staff' => User::IS_USER,
                            'username' => $username,
                            'image' => $avatar,
                            'email_verified_at' => Carbon::now(),
                            'description' => "Đăng ký qua $provider",
                            'affiliate_code' => Str::random(20),
                            'referred_by_id' => optional($referrer)->id,
                        ]);
                    } else {
                        if (empty($user->email_verified_at)) {
                            $user->email_verified_at = Carbon::now();
                        }
                        if (empty($user->image) && $avatar) {
                            $user->image = $avatar;
                        }
                        $user->save();
                    }

                    $social = SocialAccount::updateOrCreate(
                        [
                            'provider' => $provider,
                            'provider_id' => $providerId,
                        ],
                        [
                            'user_id' => $user->id,
                            'provider_email' => $providerEmail,
                            'provider_name' => $providerName,
                            'avatar' => $avatar,
                        ]
                    );
                }

                return [$user, $social];
            });

            // Chặn TRƯỚC khi báo trạng thái tài khoản: người bấm chưa chắc là chủ tài khoản đó.
            if ($this->linkedEmailMismatch($social, $user, $providerEmail)) {
                $this->logBlockedSocialLogin($request, $provider, $social, $user, $providerEmail);

                return $this->apiResponse(false, self::LINKED_EMAIL_MISMATCH_MESSAGE);
            }

            if ((string) $user->status !== User::ACTIVE) {
                return $this->apiResponse(false, match ((string) $user->status) {
                    User::PENDING => 'Đăng ký của bạn đang chờ duyệt. Vui lòng chờ xác nhận.',
                    User::INACTIVE => 'Tài khoản của bạn đang bị tạm ngưng. Vui lòng liên hệ hỗ trợ.',
                    User::BANNED => 'Tài khoản của bạn đã bị khóa. Không thể truy cập.',
                    default => 'Trạng thái tài khoản không hợp lệ.',
                });
            }

            if ($user->is_staff === User::IS_STAFF) {
                return $this->apiResponse(false, AuthController::STAFF_LOGIN_BLOCKED_MESSAGE);
            }

            $newToken = $user->createToken('api');
            $plainTextToken = $newToken->plainTextToken;

            $user->load('wallet');
            $user->setHidden(['password', 'remember_token']);
            $user->token = $plainTextToken;

            $this->activityService->log([
                'user_id' => $user->id,
                'action' => 'Auth: Social Login',
                'action_type' => 'auth',
                'metadata' => [
                    'provider' => 'google',
                    'ip' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                    'social_account_id' => $social->id,
                    'provider_email' => $providerEmail,
                    'token_id' => $newToken->accessToken->id,
                ],
            ]);

            return $this->apiResponse(true, 'Đăng nhập thành công', [
                ...(new AuthUserResource($user))->resolve(),
                'token' => $plainTextToken,
                'session_lifetime' => config('session.lifetime'),
                'redirect_url' => '/admin/settings',
            ]);
        } catch (Throwable $e) {
            Log::error('Google One Tap login failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->apiResponse(false, 'Xác thực thất bại. Vui lòng thử lại.');
        }
    }

    /**
     * Xác minh `id_token` Google phía server (dùng chung One Tap và liên kết thủ công).
     * Trả `JsonResponse` lỗi nếu không hợp lệ, ngược lại `{id, email, name, avatar}`.
     * `$failStatus`: One Tap giữ 200 như cũ (app đọc `status`), endpoint mới dùng mã HTTP thật.
     *
     * @return array{id: string, email: string, name: string, avatar: string}|JsonResponse
     */
    protected function verifiedGooglePayload(Request $request, int $failStatus = 200): array|JsonResponse
    {
        $idToken = trim((string) $request->input('id_token', ''));
        if ($idToken === '') {
            return $this->apiResponse(false, 'Cần có id_token.', [], $failStatus);
        }

        $googleClientId = (string) config('services.google.client_id');
        if ($googleClientId === '') {
            return $this->apiResponse(false, 'Chưa cấu hình Google client id.', [], $failStatus === 200 ? 200 : 503);
        }

        // Qua container thay vì `new` để test thay được client giả; không ai bind thì
        // container dựng y hệt `new GoogleClient([...])`.
        $client = app()->makeWith(GoogleClient::class, ['config' => ['client_id' => $googleClientId]]);
        $payload = $client->verifyIdToken($idToken);

        if (! is_array($payload)) {
            return $this->apiResponse(false, 'Mã Google không hợp lệ.', [], $failStatus);
        }

        $id = (string) ($payload['sub'] ?? '');
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        if ($id === '' || $email === '') {
            return $this->apiResponse(false, 'Tài khoản đăng nhập thiếu mã định danh hoặc email.', [], $failStatus);
        }

        if (! (bool) ($payload['email_verified'] ?? false)) {
            return $this->apiResponse(false, 'Email của tài khoản Google chưa được xác minh.', [], $failStatus);
        }

        return [
            'id' => $id,
            'email' => $email,
            'name' => (string) ($payload['name'] ?? ''),
            'avatar' => (string) ($payload['picture'] ?? ''),
        ];
    }

    /** GET /v1/user/social-accounts — liên kết của người đang đăng nhập (không bao giờ trả token). */
    public function linkedAccounts(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->apiResponse(true, 'Lấy dữ liệu thành công', [
            'accounts' => $user->socialAccounts()->orderBy('id')->get()->map(fn (SocialAccount $a) => [
                'provider' => $a->provider,
                'provider_email' => $a->provider_email ? $this->maskEmail($a->provider_email) : null,
                'linked_at' => ($a->linked_at ?? $a->created_at)?->toIso8601String(),
            ])->values(),
            'has_password' => $user->password_set_at !== null,
        ]);
    }

    /**
     * POST /v1/user/social-accounts/google  { id_token }
     * Khách tự liên kết BẤT KỲ Google nào (email có thể khác email tài khoản). `linked_at` + `linked_by_id`
     * = chính khách: đây là xác nhận tường minh, nên đăng nhập Google sau đó không bị chốt lệch email chặn.
     */
    public function link(Request $request): JsonResponse
    {
        try {
            $google = $this->verifiedGooglePayload($request, 422);
            if ($google instanceof JsonResponse) {
                return $google;
            }
        } catch (Throwable $e) {
            Log::error('Google account link failed', ['error' => $e->getMessage()]);

            return $this->apiResponse(false, 'Xác thực thất bại. Vui lòng thử lại.', [], 422);
        }

        $user = $request->user();

        $existing = SocialAccount::where(['provider' => 'google', 'provider_id' => $google['id']])->first();
        if ($existing && (int) $existing->user_id !== (int) $user->id) {
            return $this->apiResponse(false, 'Tài khoản Google này đã được liên kết với tài khoản khác.', [], 409);
        }

        $other = $user->socialAccounts()->where('provider', 'google')->where('provider_id', '!=', $google['id'])->exists();
        if ($other) {
            return $this->apiResponse(false, 'Đã liên kết một tài khoản Google khác. Hãy hủy liên kết trước.', [], 409);
        }

        try {
            $social = SocialAccount::updateOrCreate(
                ['provider' => 'google', 'provider_id' => $google['id']],
                [
                    'user_id' => $user->id,
                    'provider_email' => $google['email'],
                    'provider_name' => $google['name'],
                    'avatar' => $google['avatar'],
                    'linked_at' => now(),
                    'linked_by_id' => $user->id,
                ]
            );
        } catch (QueryException) {
            // Hai yêu cầu đua nhau: unique (provider, provider_id) giữ chỗ cho bên thắng.
            return $this->apiResponse(false, 'Tài khoản Google này đã được liên kết với tài khoản khác.', [], 409);
        }

        $this->activityService->log([
            'user_id' => $user->id,
            'action' => 'Auth: Google Linked',
            'action_type' => 'auth',
            'metadata' => [
                'social_account_id' => $social->id,
                'provider_email' => $this->maskEmail($google['email']),
                'ip' => $request->ip(),
            ],
        ]);

        return $this->apiResponse(true, 'Đã liên kết tài khoản Google.', [
            'provider' => 'google',
            'provider_email' => $this->maskEmail($google['email']),
        ], $social->wasRecentlyCreated ? 201 : 200);
    }

    /** DELETE /v1/user/social-accounts/google — 422 nếu tài khoản chưa có mật khẩu thật (tránh tự khoá mình). */
    public function unlink(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->password_set_at === null) {
            return $this->apiResponse(false, 'Hãy đặt mật khẩu trước khi hủy liên kết Google, nếu không bạn sẽ không đăng nhập được.', [], 422);
        }

        $social = $user->socialAccounts()->where('provider', 'google')->first();
        if (! $social) {
            return $this->apiResponse(false, 'Chưa liên kết tài khoản Google.', [], 404);
        }

        $social->delete();

        $this->activityService->log([
            'user_id' => $user->id,
            'action' => 'Auth: Google Unlinked',
            'action_type' => 'auth',
            'metadata' => ['ip' => $request->ip()],
        ]);

        return $this->apiResponse(true, 'Đã hủy liên kết tài khoản Google.');
    }

    /**
     * Liên kết tra theo MÃ Google chỉ được mở tài khoản đang giữ nó khi email Google trùng email
     * tài khoản (không phân biệt hoa thường), hoặc nhân viên đã xác nhận liên kết (`linked_at`).
     *
     * Bỏ qua email là lỗ đã xảy ra thật (14/09/2026): tài khoản tự tạo qua Google của khách A bị
     * sửa thành hồ sơ khách B, Google của A vẫn mở thẳng vào tài khoản B. Chỉ chặn khi "có tài
     * khoản khác mang email Google" là KHÔNG đủ — lần vào nhầm đầu tiên xảy ra trước khi nhân viên
     * gắn email đó cho tài khoản thật của A. Không tự dời liên kết: đó là việc nhân viên quyết.
     */
    protected function linkedEmailMismatch(SocialAccount $social, ?User $user, string $providerEmail): bool
    {
        if ($user === null || $social->linked_at !== null) {
            return false;
        }

        return Str::lower(trim((string) $user->email)) !== Str::lower(trim($providerEmail));
    }

    /**
     * Log đầy đủ cho kỹ thuật + nhật ký cho tài khoản đang giữ liên kết. Nhật ký này hiện ở "Lịch
     * sử hoạt động" của chính khách đó nên email Google phải che bớt. Ghi nhật ký lỗi thì bỏ qua,
     * không để lượt đã chặn biến thành lỗi 500.
     */
    protected function logBlockedSocialLogin(Request $request, string $provider, SocialAccount $social, User $user, string $providerEmail): void
    {
        Log::warning('Social login blocked: provider email differs from linked account', [
            'provider' => $provider,
            'social_account_id' => $social->id,
            'linked_user_id' => $user->id,
            'linked_user_email' => $user->email,
            'provider_email' => $providerEmail,
            'ip' => $request->ip(),
        ]);

        try {
            $this->activityService->log([
                'user_id' => $user->id,
                'action' => 'Auth: Social Login Blocked',
                'action_type' => 'auth',
                'description' => 'Chặn đăng nhập Google: email Google khác email tài khoản và liên kết chưa được cửa hàng xác nhận.',
                'metadata' => [
                    'provider' => $provider,
                    'social_account_id' => $social->id,
                    'provider_email' => $this->maskEmail($providerEmail),
                    'ip' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ],
            ]);
        } catch (Throwable $e) {
            Log::warning('Social login blocked: activity log failed', [
                'social_account_id' => $social->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** `nguyenvana@gmail.com` → `ng***@gmail.com` */
    protected function maskEmail(string $email): string
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return '***';
        }

        return Str::substr(substr($email, 0, $at), 0, 2).'***'.substr($email, $at);
    }

    protected function parseState(?string $raw): array
    {
        if (! $raw) {
            return [];
        }
        try {
            return (array) json_decode(base64_decode($raw), true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }
    }

    protected function finishWithSuccess(string $spaRedirect, string $token): RedirectResponse
    {
        // Redirect kiểu nhanh: token qua query. (Bạn có thể đổi sang postMessage/cookie nếu muốn ẩn URL)
        $sessionLifetime = (int) config('session.lifetime');
        $url = rtrim($spaRedirect, '/').'/api/common/social/callback?token='.urlencode($token).'&session_lifetime='.$sessionLifetime;

        return redirect()->to($url);
    }

    protected function finishWithError(string $spaRedirect, string $message): RedirectResponse
    {
        $url = rtrim($spaRedirect, '/').'/api/common/social/callback?error='.urlencode($message);

        return redirect()->to($url);
    }
}
