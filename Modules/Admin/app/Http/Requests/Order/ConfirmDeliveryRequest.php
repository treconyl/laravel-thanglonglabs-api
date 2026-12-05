<?php

namespace Modules\Admin\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Nút đỏ "Xác nhận giao" của shipper — `POST /v1/admin/orders/{id}/delivery-proof/confirm`, and the plain
 * `POST /v1/admin/orders/{id}/delivery-proof` (the stored file must be an image: it lands on the public disk).
 *
 * Ảnh TUỲ CHỌN (chốt 22/10/2026): không chụp thì server tự gắn nhà xe trong hồ sơ khách.
 * Quyền theo đơn (shipper chỉ chốt đơn gán cho mình) kiểm ở `ConfirmDeliveryService`.
 */
class ConfirmDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'image' => ['nullable', 'image', 'max:15360'],
            'url' => ['nullable', 'string', 'max:2048'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'image.image' => 'File gửi lên phải là ảnh.',
            'image.max' => 'Ảnh tối đa 15MB.',
            'note.max' => 'Ghi chú tối đa 255 ký tự.',
        ];
    }
}
