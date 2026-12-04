<?php

namespace Modules\User\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\CustomerProductDiscount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductDiscountController extends Controller
{
    /**
     * Chiết khấu riêng của khách đang đăng nhập, để trang tạo đơn tính đúng số tạm tính.
     *
     * Không nhét được vào `GET /v1/user/app-config` vì route đó nằm ngoài `auth:sanctum`
     * (trang tạo đơn gọi nó cả khi chưa đăng nhập), còn danh mục sản phẩm thì đi qua
     * endpoint CÔNG KHAI `GET /api/products` nên không thể gắn giá riêng theo khách.
     *
     * Chiết khấu tra theo **chủ shop** (`parentAccount`) đúng như
     * `OrderCreationService::create()`, nếu không nhân viên đặt hộ sẽ thấy số tạm tính
     * khác hẳn số backend thực thu.
     */
    public function index(Request $request): JsonResponse
    {
        $owner = $request->user();

        // Nhân viên của cửa hàng KHÔNG được xem chiết khấu (khách chốt 2026-09-05).
        // Trang tạo đơn của họ vốn đã ẩn toàn bộ tạm tính nên trả rỗng không hỏng gì;
        // còn trả thật thì chỉ cần mở tab Network là đọc được bảng giá của chủ shop.
        if (! $owner->can_view_finance) {
            return $this->apiResponse(true, 'Lấy chiết khấu thành công', []);
        }

        $customer = $owner->parentAccount ?? $owner;

        $discounts = CustomerProductDiscount::query()
            ->where('user_id', $customer->id)
            ->get(['product_id', 'discount_type', 'discount_value'])
            ->map(static fn (CustomerProductDiscount $discount): array => [
                'product_id' => (int) $discount->product_id,
                'discount_type' => $discount->discount_type,
                'discount_value' => (int) $discount->discount_value,
            ])
            ->values();

        return $this->apiResponse(true, 'Lấy chiết khấu thành công', $discounts);
    }
}
