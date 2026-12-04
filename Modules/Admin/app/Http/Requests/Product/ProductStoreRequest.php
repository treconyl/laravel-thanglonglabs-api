<?php

namespace Modules\Admin\Http\Requests\Product;

use App\Services\Accountant\ProductPushService;

class ProductStoreRequest extends ProductPayloadRequest
{
    /**
     * 🚨 Trần độ dài mã ĐỌC TỪ `ProductPushService::MAX_CODE_LENGTH`, không chép lại con số.
     *
     * Trước 08/09/2026 ô này cho 80 ký tự trong khi `items.code` bên kế toán là varchar(50),
     * và cái giá không phải "một sản phẩm không đồng bộ được": một mã dài lọt vào danh mục
     * làm payload thiếu đúng một dòng ⇒ chốt đếm `coversWholeCatalog()` sai ⇒ cờ
     * `deactivate_missing` bị hạ ⇒ lượt quét mã thừa chết VĨNH VIỄN cho cả nút bấm, cả lệnh
     * và cả lịch chạy mỗi giờ. Đo cùng ngày: 0/2.404 sản phẩm có mã quá 50 ký tự (dài nhất
     * 30), nên siết xuống 50 không đụng dòng dữ liệu nào đang có.
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'code' => ['required', 'string', 'max:'.ProductPushService::MAX_CODE_LENGTH, 'unique:products,code'],
        ]);
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'code.required' => 'Mã sản phẩm là bắt buộc.',
            'code.string' => 'Mã sản phẩm không hợp lệ.',
            'code.max' => 'Mã sản phẩm không được vượt quá '.ProductPushService::MAX_CODE_LENGTH.' ký tự (trần của danh mục vật tư bên kế toán).',
            'code.unique' => 'Mã sản phẩm đã tồn tại.',
        ]);
    }
}
