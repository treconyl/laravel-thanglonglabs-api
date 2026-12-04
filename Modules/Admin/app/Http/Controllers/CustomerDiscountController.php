<?php

namespace Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerDiscount\CustomerProductDiscountResource;
use App\Models\CustomerProductDiscount;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Modules\Admin\Http\Requests\CustomerDiscount\CustomerDiscountStoreRequest;
use Modules\Admin\Http\Requests\CustomerDiscount\CustomerDiscountUpdateRequest;
use Throwable;

class CustomerDiscountController extends Controller
{
    public function index($userId): AnonymousResourceCollection
    {
        $user = User::where('is_staff', User::IS_USER)->findOrFail($userId);

        $discounts = $user->discounts()
            ->with('product:id,code,name,price')
            ->orderByDesc('id')
            ->get();

        return CustomerProductDiscountResource::collection($discounts);
    }

    public function store(CustomerDiscountStoreRequest $request, $userId): JsonResponse
    {
        $user = User::where('is_staff', User::IS_USER)->findOrFail($userId);

        try {
            DB::beginTransaction();

            $discount = CustomerProductDiscount::create([
                'user_id' => $user->id,
                'product_id' => $request->integer('product_id'),
                'discount_type' => $request->input('discount_type'),
                'discount_value' => $request->integer('discount_value'),
                'note' => $request->input('note'),
            ]);

            DB::commit();

            $discount->load('product:id,code,name,price');

            return $this->apiResponse(true, 'Tạo chiết khấu thành công', new CustomerProductDiscountResource($discount));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Tạo chiết khấu thất bại: '.$exception->getMessage());
        }
    }

    public function update(CustomerDiscountUpdateRequest $request, $userId, $discountId): JsonResponse
    {
        $user = User::where('is_staff', User::IS_USER)->findOrFail($userId);
        $discount = $user->discounts()->findOrFail($discountId);

        try {
            DB::beginTransaction();

            $discount->update([
                'discount_type' => $request->input('discount_type'),
                'discount_value' => $request->integer('discount_value'),
                'note' => $request->input('note'),
            ]);

            DB::commit();

            $discount->load('product:id,code,name,price');

            return $this->apiResponse(true, 'Cập nhật chiết khấu thành công', new CustomerProductDiscountResource($discount));
        } catch (Throwable $exception) {
            DB::rollBack();

            return $this->apiResponse(false, 'Cập nhật chiết khấu thất bại: '.$exception->getMessage());
        }
    }

    public function destroy($userId, $discountId): JsonResponse
    {
        $user = User::where('is_staff', User::IS_USER)->findOrFail($userId);
        $discount = $user->discounts()->findOrFail($discountId);

        $discount->delete();

        return $this->apiResponse(true, 'Đã xóa chiết khấu');
    }
}
