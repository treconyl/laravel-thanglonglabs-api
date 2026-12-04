<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\User\UserResource;
use App\Models\User;
use App\Services\ActivityService;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\User\Http\Requests\User\NotificationSettingRequest;
use Modules\User\Http\Requests\User\UpdateUserRequest;
use Throwable;

class UserController extends Controller
{
    public function __construct(
        protected ActivityService $activityService,
        protected UserNotificationService $notifications,
    ) {}

    public function notificationSettings(NotificationSettingRequest $request): JsonResponse
    {
        DB::beginTransaction();

        try {
            $settings = $request->user()->notificationSettings()->firstOrCreate([]);
            $settings->update($request->validated());

            $this->activityService->log([
                'user_id' => $request->user()->id,
                'action' => 'User: Update notification settings',
                'action_type' => 'update',
                'metadata' => $request->validated(),
            ]);

            DB::commit();

            return $this->apiResponse(true, 'Cập nhật cài đặt thông báo thành công', $settings);
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật cài đặt thông báo thất bại: '.$exception->getMessage());
        }
    }

    public function getNotificationSettings(Request $request): JsonResponse
    {
        $settings = $request->user()->notificationSettings()->firstOrCreate([]);

        return $this->apiResponse(true, 'Lấy dữ liệu thành công', $settings);
    }

    public function update(UpdateUserRequest $request): JsonResponse
    {
        DB::beginTransaction();

        try {
            $user = $request->user();

            $payload = $request->validated();
            if ($request->hasFile('image')) {
                $payload['image'] = $request->file('image')->store('users', 'public');
            }

            $payoutMethod = $request->input('payout_method');
            if ($payoutMethod) {
                if ($user->payout_configured_at) {
                    return $this->apiResponse(false, 'Thông tin thanh toán đã được cấu hình. Vui lòng liên hệ quản trị viên để đặt lại.');
                }

                if ($payoutMethod === 'bank') {
                    $payload['payout_bank_name'] = $request->input('payout_bank_name');
                    $payload['payout_bank_code'] = $request->input('payout_bank_code');
                    $payload['payout_account_name'] = $request->input('payout_account_name');
                    $payload['payout_account_number'] = $request->input('payout_account_number');
                    $payload['payout_usdt_address'] = null;
                    $payload['payout_usdt_network'] = null;
                } elseif ($payoutMethod === 'usdt') {
                    $payload['payout_usdt_address'] = $request->input('payout_usdt_address');
                    $payload['payout_usdt_network'] = $request->input('payout_usdt_network');
                    $payload['payout_bank_name'] = null;
                    $payload['payout_bank_code'] = null;
                    $payload['payout_account_name'] = null;
                    $payload['payout_account_number'] = null;
                }

                $payload['payout_method'] = $payoutMethod;
                $payload['payout_configured_at'] = now();
            }

            $user->update($payload);

            $this->activityService->log([
                'user_id' => $user->id,
                'action' => 'User: Update profile',
                'action_type' => 'update',
                'metadata' => [
                    'fields' => array_keys($payload),
                ],
            ]);

            $this->notifications->accountUpdated($user, array_keys($payload));

            DB::commit();

            return $this->apiResponse(true, 'Cập nhật thành công', new UserResource($user));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật thất bại: '.$exception->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id) {}

    public function Me(): JsonResponse
    {
        try {
            $auth = Auth::user();
            $resource = User::with(['wallet', 'roles', 'addresses', 'parentAccount.addresses'])->findOrFail($auth->id);

            return $this->apiResponse(true, 'Lấy dữ liệu thành công', new UserResource($resource));
        } catch (ModelNotFoundException $exception) {
            return $this->apiResponse(false, 'Không tìm thấy');
        } catch (Throwable $exception) {
            return $this->apiResponse(false, 'Lỗi khi lấy thông tin quản trị viên: '.$exception->getMessage());
        }
    }
}
