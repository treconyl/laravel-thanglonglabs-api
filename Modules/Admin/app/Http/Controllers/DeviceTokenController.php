<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Admin\Http\Requests\DeviceToken\StoreDeviceTokenRequest;

class DeviceTokenController extends Controller
{
    /**
     * Đăng ký / cập nhật device token (FCM) cho nhân viên đang đăng nhập (app nội bộ).
     * App gọi sau khi đăng nhập và mỗi khi token đổi (onTokenRefresh).
     */
    public function store(StoreDeviceTokenRequest $request): JsonResponse
    {
        $token = (string) $request->input('token');

        // 1 token thuộc 1 thiết bị; đổi tài khoản trên cùng máy thì gán lại user.
        DeviceToken::updateOrCreate(
            ['token' => $token],
            [
                'user_id' => $request->user()->id,
                'platform' => $request->input('platform'),
                'last_used_at' => now(),
            ],
        );

        return $this->apiResponse(true, 'Đã đăng ký nhận thông báo.');
    }

    /**
     * Gỡ token khi logout / tắt thông báo trên thiết bị.
     */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['token' => ['required', 'string']]);

        DeviceToken::where('user_id', $request->user()->id)
            ->where('token', (string) $request->input('token'))
            ->delete();

        return $this->apiResponse(true, 'Đã gỡ thiết bị khỏi danh sách nhận thông báo.');
    }
}
