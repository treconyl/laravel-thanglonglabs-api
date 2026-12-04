<?php

namespace Modules\Admin\Http\Requests\Order;

use Modules\User\Http\Requests\Upload\UploadStoreRequest;

/**
 * Ảnh đơn hàng do ADMIN tải hộ khách (POST /v1/admin/orders/upload).
 *
 * Kế thừa nguyên ràng buộc phía khách (JPG/PNG/PSD, tối đa 300MB, nhận file
 * qua một trong ba khoá `file` / `image` / `files`) để hai đầu vào không lệch
 * nhau; chỉ thêm `target_user_id` là khách được chọn trên form tạo đơn.
 */
class OrderImageUploadRequest extends UploadStoreRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'target_user_id' => ['required', 'integer', 'exists:users,id'],
        ]);
    }

    public function messages(): array
    {
        return array_merge(parent::messages(), [
            'target_user_id.required' => 'Vui lòng chọn khách hàng trước khi tải ảnh.',
            'target_user_id.integer' => 'Khách hàng không hợp lệ.',
            'target_user_id.exists' => 'Khách hàng không tồn tại.',
        ]);
    }
}
