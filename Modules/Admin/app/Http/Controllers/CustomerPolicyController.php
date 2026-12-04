<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\CustomerPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Modules\Admin\Http\Requests\Customer\UpdateCustomerPolicyRequest;

/**
 * Hộp "CHÍNH SÁCH KHÁCH HÀNG" trên hồ sơ khách (khách chốt 13/09/2026).
 *
 * Tách khỏi `CustomerController::update` có chủ ý: form hồ sơ gửi lại mọi field mỗi lần lưu,
 * gộp chung thì một lần sửa SĐT cũng thành "đổi chính sách". Chính sách đổi GIÁ phải có log
 * riêng: ai đổi, lúc nào, từ bao nhiêu sang bao nhiêu.
 *
 * Chính sách thuộc TÀI KHOẢN CHỦ cửa hàng. Tài khoản phụ (nhân viên của shop) chỉ XEM được
 * chính sách đang thừa hưởng — xem `CustomerPolicy::for`.
 */
class CustomerPolicyController extends Controller
{
    public function show($userId): JsonResponse
    {
        $user = User::query()->where('is_staff', User::IS_USER)->findOrFail($userId);

        return $this->apiResponse(true, 'OK', $this->payload($user));
    }

    public function update(UpdateCustomerPolicyRequest $request, $userId): JsonResponse
    {
        $user = User::query()->where('is_staff', User::IS_USER)->findOrFail($userId);

        if ($user->isSubaccount()) {
            $owner = CustomerPolicy::for($user)->owner();

            return $this->apiResponse(
                false,
                'Đây là tài khoản nhân viên của cửa hàng '.($owner->shop_name ?: $owner->name).' — chính sách áp theo tài khoản chủ, hãy chỉnh ở tài khoản chủ.',
                $this->payload($user)
            );
        }

        $before = [
            'price_adjustment' => CustomerPolicy::normalizePercent($user->price_adjustment),
            'payment_before_production' => (bool) $user->payment_before_production,
        ];
        $after = [
            'price_adjustment' => CustomerPolicy::normalizePercent($request->input('price_adjustment')),
            'payment_before_production' => $request->boolean('payment_before_production'),
        ];

        if ($before !== $after) {
            // `forceFill`: hai cột này CỐ Ý không nằm trong `User::$fillable` — form hồ sơ khách
            // và luồng đăng ký không được ghi vào chúng.
            $user->forceFill($after)->save();

            Log::info('[CustomerPolicy] Đổi chính sách khách hàng', [
                'customer_id' => $user->id,
                'staff_id' => $request->user()?->id,
                'before' => $before,
                'after' => $after,
            ]);
        }

        return $this->apiResponse(
            true,
            'Đã lưu chính sách khách hàng. Áp dụng cho đơn đặt từ bây giờ; đơn cũ giữ nguyên.',
            $this->payload($user->fresh())
        );
    }

    /**
     * @return array{user_id: int, inherited: bool, owner: array{id: int, name: ?string, shop_name: ?string}, price_adjustment: float, payment_before_production: bool}
     */
    private function payload(User $user): array
    {
        $policy = CustomerPolicy::for($user);
        $owner = $policy->owner();

        return [
            'user_id' => $user->id,
            'inherited' => $user->isSubaccount(),
            'owner' => [
                'id' => $owner->id,
                'name' => $owner->name,
                'shop_name' => $owner->shop_name,
            ],
            'price_adjustment' => $policy->priceAdjustmentPercent(),
            'payment_before_production' => $policy->paymentBeforeProduction(),
        ];
    }
}
