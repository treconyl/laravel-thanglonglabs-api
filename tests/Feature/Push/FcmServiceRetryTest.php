<?php

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\Push\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

/**
 * FcmService test double: bỏ qua phần đọc file service-account + mint OAuth token
 * qua mạng Google, để test đúng logic self-heal khi FCM trả 401.
 */
function fakeFcm(): FcmService
{
    return new class extends FcmService
    {
        public function isConfigured(): bool
        {
            return true;
        }

        protected function projectId(): ?string
        {
            return 'test-project';
        }

        protected function accessToken(): ?string
        {
            return 'access-token-'.uniqid();
        }
    };
}

it('401 thì xoá cache token, mint lại và gửi lại thành công', function () {
    Cache::put('fcm_access_token', 'stale-token', 600);

    Http::fake(['fcm.googleapis.com/*' => Http::sequence()
        ->push(['error' => ['status' => 'UNAUTHENTICATED', 'code' => 401]], 401)
        ->push(['name' => 'projects/test-project/messages/1'], 200),
    ]);

    fakeFcm()->sendToTokens(['device-token-1'], 'Tiêu đề', 'Nội dung', ['type' => 'test'], 'orders');

    // Gửi lần đầu (401) + thử lại lần 2 (200) = 2 request.
    Http::assertSentCount(2);
    // Token OAuth hỏng đã bị vứt khỏi cache để lần sau mint mới.
    expect(Cache::has('fcm_access_token'))->toBeFalse();
});

it('401 dai dẳng KHÔNG xoá device token (auth lỗi khác với token chết)', function () {
    $user = User::query()->create([
        'name' => 'U',
        'username' => 'fcm-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0912000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);
    DeviceToken::query()->create(['user_id' => $user->id, 'token' => 'device-token-x', 'platform' => 'ios']);

    Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAUTHENTICATED']], 401)]);

    fakeFcm()->sendToTokens(['device-token-x'], 'T', 'B', [], 'orders');

    // Thử lại 1 lần rồi thôi = 2 request; device token KHÔNG bị xoá vì đây là lỗi auth,
    // không phải token thiết bị chết.
    Http::assertSentCount(2);
    expect(DeviceToken::query()->where('token', 'device-token-x')->exists())->toBeTrue();
});

it('gửi bình thường (200) không thử lại', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'ok'], 200)]);

    fakeFcm()->sendToTokens(['device-token-1'], 'T', 'B', [], 'orders');

    Http::assertSentCount(1);
});

/**
 * Body 401 y hệt Firebase trả về khi chứng chỉ APNs trong Console hết hạn/bị thu hồi
 * (nguyên văn từ log production 03/09, giống hệt nhau cả 462 lượt).
 *
 * @return array<string, mixed>
 */
function apnsAuthErrorBody(): array
{
    return [
        'error' => [
            'code' => 401,
            'message' => 'Invalid APNs credential.',
            'status' => 'UNAUTHENTICATED',
            'details' => [
                [
                    '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
                    'errorCode' => 'THIRD_PARTY_AUTH_ERROR',
                ],
            ],
        ],
    ];
}

function fcmRetryTestUser(): User
{
    return User::query()->create([
        'name' => 'U',
        'username' => 'fcm-'.fake()->unique()->numerify('#####'),
        'email' => fake()->unique()->safeEmail(),
        'phone' => fake()->unique()->numerify('0914000###'),
        'password' => bcrypt('password123'),
        'status' => User::ACTIVE,
        'is_staff' => User::IS_STAFF,
        'email_verified_at' => now(),
    ]);
}

it('401 THIRD_PARTY_AUTH_ERROR thì KHÔNG gửi lại, không đụng cache token, không xoá device token', function () {
    $user = fcmRetryTestUser();
    DeviceToken::query()->create(['user_id' => $user->id, 'token' => 'device-token-apns', 'platform' => 'ios']);
    Cache::put('fcm_access_token', 'token-con-tot', 600);

    Http::fake(['fcm.googleapis.com/*' => Http::response(apnsAuthErrorBody(), 401)]);

    fakeFcm()->sendToTokens(['device-token-apns'], 'T', 'B', [], 'orders');

    // Lỗi nằm ở chứng chỉ APNs phía Apple, mint token Google mới không cứu được —
    // gửi lại chỉ tốn thêm đúng một cuộc gọi 401 y hệt, nên chỉ được đi 1 request.
    Http::assertSentCount(1);
    // Access token Google vẫn tốt: không được vứt cache để rồi mint lại vô ích.
    expect(Cache::get('fcm_access_token'))->toBe('token-con-tot');
    // Đây là lỗi cấu hình server, không phải token thiết bị chết.
    expect(DeviceToken::query()->where('token', 'device-token-apns')->exists())->toBeTrue();
});

it('401 THIRD_PARTY_AUTH_ERROR ghi log chỉ rõ phải upload lại APNs Auth Key', function () {
    Log::spy();

    Http::fake(['fcm.googleapis.com/*' => Http::response(apnsAuthErrorBody(), 401)]);

    fakeFcm()->sendToTokens(['device-token-apns'], 'T', 'B', [], 'orders');

    Log::shouldHaveReceived('error')
        ->withArgs(function (string $message, array $context = []) {
            return str_contains($message, 'THIRD_PARTY_AUTH_ERROR')
                && str_contains($message, 'APNs Auth Key')
                && str_contains($message, 'Firebase Console');
        })
        ->once();
});

it('401 do credential Google (details không mang errorCode) VẪN thử lại đúng 1 lần', function () {
    Cache::put('fcm_access_token', 'stale-token', 600);

    Http::fake(['fcm.googleapis.com/*' => Http::sequence()
        ->push([
            'error' => [
                'code' => 401,
                'message' => 'Request had invalid authentication credentials.',
                'status' => 'UNAUTHENTICATED',
                'details' => [
                    ['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => 'ACCESS_TOKEN_EXPIRED'],
                ],
            ],
        ], 401)
        ->push(['name' => 'projects/test-project/messages/2'], 200),
    ]);

    fakeFcm()->sendToTokens(['device-token-1'], 'T', 'B', [], 'orders');

    // Lỗi phía Google: giữ nguyên self-heal cũ — vứt cache, mint token mới, gửi lại 1 lần.
    Http::assertSentCount(2);
    expect(Cache::has('fcm_access_token'))->toBeFalse();
});

it('401 với body rỗng hoặc không phải JSON thì bóc errorCode không nổ và vẫn thử lại', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::sequence()
        ->push('<html>502 Bad Gateway</html>', 401)
        ->push(['name' => 'projects/test-project/messages/3'], 200),
    ]);

    fakeFcm()->sendToTokens(['device-token-1'], 'T', 'B', [], 'orders');

    Http::assertSentCount(2);
});
