<?php

namespace App\Services\Push;

use App\Models\DeviceToken;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Gửi push notification qua Firebase Cloud Messaging (HTTP v1).
 *
 * Dùng google/auth (đã có sẵn trong vendor qua google/apiclient) để lấy OAuth
 * access token từ file service-account — KHÔNG cần cài thêm gói.
 *
 * Chưa có file credential thì mọi hàm no-op an toàn (push tắt cho tới khi team
 * app gửi service-account JSON và đặt vào đường dẫn config services.fcm.credentials).
 */
class FcmService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /**
     * Mã lỗi FCM báo chứng chỉ APNs (phía Apple) khai trong Firebase Console đã
     * hết hạn hoặc bị thu hồi. Đây là lỗi cấu hình NGOÀI server, không dính gì tới
     * OAuth token Google, nên không có cách nào chữa bằng code.
     */
    private const APNS_AUTH_ERROR_CODE = 'THIRD_PARTY_AUTH_ERROR';

    public function isConfigured(): bool
    {
        $path = config('services.fcm.credentials');

        return is_string($path) && $path !== '' && file_exists($path);
    }

    /**
     * Gửi tới nhiều token; tự dọn token chết (UNREGISTERED / 404).
     *
     * @param  array<int, string>  $tokens
     * @param  array<string, mixed>  $data  dữ liệu kèm theo (sẽ ép về string)
     * @param  string|null  $channelId  channel Android; để trống dùng channel tin nhắn mặc định.
     *                                  App PHẢI tạo sẵn channel này (notifee.createChannel).
     */
    public function sendToTokens(array $tokens, string $title, string $body, array $data = [], ?string $channelId = null): void
    {
        $tokens = array_values(array_unique(array_filter($tokens)));
        if (empty($tokens)) {
            return;
        }

        if (! $this->isConfigured()) {
            Log::info('[FcmService] Chưa cấu hình service-account — bỏ qua push.');

            return;
        }

        $projectId = $this->projectId();
        $accessToken = $this->accessToken();
        if (! $projectId || ! $accessToken) {
            return;
        }

        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
        $data = array_map(fn ($v) => (string) $v, $data);
        $channelId = $channelId ?: config('services.fcm.android_channel_id', 'chat_messages');

        foreach ($tokens as $token) {
            $response = $this->postMessage($endpoint, $accessToken, $token, $title, $body, $data, $channelId);

            // 401 có HAI nguyên nhân khác hẳn nhau, phải tách thì mới xử đúng.
            if ($response->status() === 401) {
                // (a) THIRD_PARTY_AUTH_ERROR = Firebase từ chối chứng chỉ APNs của Apple.
                // Access token Google của server vẫn tốt, nên vứt cache mint lại rồi gửi
                // lần hai chỉ tốn thêm đúng một cuộc gọi 401 y hệt — 462 lượt thừa/ngày,
                // liên tục 15 ngày tới 03/09. Ghi log chỉ rõ việc phải làm rồi bỏ token này.
                if ($this->fcmErrorCode($response) === self::APNS_AUTH_ERROR_CODE) {
                    Log::error('[FcmService] Chứng chỉ APNs trong Firebase Console đã hết hạn hoặc bị thu hồi (THIRD_PARTY_AUTH_ERROR) — push iOS đang chết toàn bộ. Phải vào Firebase Console → Project settings → Cloud Messaging → Apple app configuration để upload lại APNs Auth Key (.p8). Mint lại access token Google KHÔNG cứu được lỗi này.', [
                        'token' => substr($token, 0, 12).'…',
                        'body' => $response->body(),
                    ]);

                    continue;
                }

                // (b) Còn lại = Google từ chối OAuth token đang dùng. Token này cache 50',
                // nếu ôm cache tiếp thì cả batch (và ~50' sau) đều 401 (đúng sự cố 24/07).
                // Vứt cache, mint token mới rồi thử lại đúng lần này.
                Cache::forget('fcm_access_token');
                $accessToken = $this->accessToken();
                if (! $accessToken) {
                    Log::warning('[FcmService] 401 và không mint lại được access token — dừng batch.');

                    return;
                }
                $response = $this->postMessage($endpoint, $accessToken, $token, $title, $body, $data, $channelId);
            }

            if ($response->successful()) {
                continue;
            }

            $status = data_get($response->json(), 'error.status');
            if ($response->status() === 404 || in_array($status, ['UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
                DeviceToken::where('token', $token)->delete();
                Log::info('[FcmService] Đã xoá token chết', ['token' => substr($token, 0, 12).'…']);
            } else {
                Log::warning('[FcmService] Gửi FCM lỗi', ['http' => $response->status(), 'body' => $response->body()]);
            }
        }
    }

    /**
     * Gửi 1 message FCM v1 tới một token thiết bị.
     *
     * @param  array<string, mixed>  $data
     */
    private function postMessage(string $endpoint, string $accessToken, string $token, string $title, string $body, array $data, string $channelId): Response
    {
        return Http::withToken($accessToken)->timeout(15)->post($endpoint, [
            'message' => [
                'token' => $token,
                'notification' => ['title' => $title, 'body' => $body],
                'data' => $data,
                'android' => [
                    'priority' => 'high',
                    'notification' => ['channel_id' => $channelId, 'sound' => 'default'],
                ],
                'apns' => [
                    'payload' => ['aps' => ['sound' => 'default']],
                ],
            ],
        ]);
    }

    /**
     * Bóc `error.details[].errorCode` trong response lỗi của FCM v1.
     *
     * Body 401 có thể rỗng, không phải JSON, hoặc thiếu khoá (proxy chen ngang,
     * Google đổi shape), nên hàm này phải chịu được mọi hình dạng và TUYỆT ĐỐI
     * không ném: push hỏng thì thôi, không được kéo cả job chết theo.
     */
    private function fcmErrorCode(Response $response): ?string
    {
        try {
            $details = data_get($response->json(), 'error.details');
        } catch (\Throwable $e) {
            return null;
        }

        if (! is_array($details)) {
            return null;
        }

        foreach ($details as $detail) {
            $code = is_array($detail) ? ($detail['errorCode'] ?? null) : null;

            if (is_string($code) && $code !== '') {
                return $code;
            }
        }

        return null;
    }

    protected function projectId(): ?string
    {
        $configured = config('services.fcm.project_id');
        if (! empty($configured)) {
            return (string) $configured;
        }

        return $this->credentialsArray()['project_id'] ?? null;
    }

    protected function accessToken(): ?string
    {
        $cached = Cache::get('fcm_access_token');
        if ($cached) {
            return $cached;
        }

        try {
            $creds = new ServiceAccountCredentials(self::SCOPE, $this->credentialsArray());
            $access = $creds->fetchAuthToken()['access_token'] ?? null;
            if ($access) {
                Cache::put('fcm_access_token', $access, 3000); // token sống 1h, cache 50'
            }

            return $access;
        } catch (\Throwable $e) {
            Log::error('[FcmService] Lấy access token thất bại: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function credentialsArray(): array
    {
        $path = (string) config('services.fcm.credentials');
        $json = json_decode((string) @file_get_contents($path), true);

        return is_array($json) ? $json : [];
    }
}
