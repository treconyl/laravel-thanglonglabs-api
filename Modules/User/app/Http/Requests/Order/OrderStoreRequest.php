<?php

namespace Modules\User\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class OrderStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (static::class === self::class && trim((string) $this->input('couple_name', '')) === '') {
            $user = $this->user();
            $owner = ($user && $user->parent_user_id && $user->parentAccount) ? $user->parentAccount : $user;
            $customerName = trim((string) (
                $owner?->shop_name
                ?: $owner?->name
                ?: $this->input('delivery_name')
                ?: 'Khách hàng'
            ));
            $timeTag = now()->timezone('Asia/Ho_Chi_Minh')->format('H\hi');

            $this->merge([
                'couple_name' => mb_substr("{$customerName} ({$timeTag})", 0, 255),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'delivery_name' => ['nullable', 'string', 'max:255'],
            'couple_name' => ['required', 'string', 'max:255'],
            'bride_name' => ['nullable', 'string', 'max:255'],
            'groom_name' => ['nullable', 'string', 'max:255'],
            'delivery_phone' => ['nullable', 'string', 'max:50'],
            'delivery_address' => ['nullable', 'string'],
            'address_line' => ['nullable', 'string', 'max:500'],
            'province' => ['nullable', 'string', 'max:255'],
            'delivery_notes' => ['nullable', 'string'],
            'expected_delivery_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            'rush' => ['nullable', 'boolean'],
            'color_test' => ['nullable', 'boolean'],
            'split_delivery' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.is_custom_size' => ['nullable', 'boolean'],
            'items.*.custom_width_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'items.*.custom_height_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'items.*.custom_material' => ['nullable', 'string', 'max:20'],
            'items.*.custom_frame_code' => ['nullable', 'string', 'max:50'],
            'items.*.custom_frame_color' => ['nullable', 'string', 'max:50'],
            'items.*.custom_has_edge' => ['nullable', 'boolean'],
            'items.*.custom_edge_color' => ['nullable', 'string', 'max:50'],
            'items.*.pricing_size_label' => ['nullable', 'string', 'max:50'],
            'items.*.face_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.frame_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.orientation' => ['nullable', 'string', 'max:20'],
            'items.*.has_stand' => ['nullable', 'boolean'],
            'items.*.has_hook' => ['nullable', 'boolean'],
            'items.*.album_box' => ['nullable', 'boolean'],
            'items.*.album_box_type' => ['nullable', 'string', 'in:standard,premium,photo'],
            'items.*.album_lining' => ['nullable', 'boolean'],
            'items.*.crop_ratio' => ['nullable', 'string', 'max:50'],
            'items.*.bleed_mm' => ['nullable', 'string', 'max:50'],
            'items.*.cnc_note' => ['nullable', 'string'],
            'items.*.print_note' => ['nullable', 'string'],
            'items.*.notes' => ['nullable', 'string'],
            'items.*.images' => ['array'],
            'items.*.images.*' => ['string'],
            'items.*.extra_images' => ['nullable', 'array'],
            'items.*.extra_images.*' => ['string'],
            'items.*.extra_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.extra_product_id_3' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.extra_images_3' => ['nullable', 'array'],
            'items.*.extra_images_3.*' => ['string'],
            'items.*.client_filenames' => ['nullable', 'array'],
            'items.*.client_filenames.*' => ['nullable', 'string'],
            'items.*.extra_client_filenames' => ['nullable', 'array'],
            'items.*.extra_client_filenames.*' => ['nullable', 'string'],
            'items.*.extra_client_filenames_3' => ['nullable', 'array'],
            'items.*.extra_client_filenames_3.*' => ['nullable', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'delivery_name.string' => 'Tên người nhận không hợp lệ.',
            'delivery_name.max' => 'Tên người nhận không được vượt quá 255 ký tự.',
            'couple_name.required' => 'Vui lòng nhập tên đơn hàng.',
            'couple_name.string' => 'Tên đơn hàng không hợp lệ.',
            'couple_name.max' => 'Tên đơn hàng không được vượt quá 255 ký tự.',
            'bride_name.string' => 'Tên cô dâu không hợp lệ.',
            'bride_name.max' => 'Tên cô dâu không được vượt quá 255 ký tự.',
            'groom_name.string' => 'Tên chú rể không hợp lệ.',
            'groom_name.max' => 'Tên chú rể không được vượt quá 255 ký tự.',
            'delivery_phone.string' => 'Số điện thoại nhận hàng không hợp lệ.',
            'delivery_phone.max' => 'Số điện thoại nhận hàng không được vượt quá 50 ký tự.',
            'delivery_address.string' => 'Địa chỉ giao hàng không hợp lệ.',
            'delivery_notes.string' => 'Ghi chú giao hàng không hợp lệ.',
            'expected_delivery_at.date' => 'Thời gian hẹn giao không hợp lệ.',
            'notes.string' => 'Ghi chú đơn hàng không hợp lệ.',
            'rush.boolean' => 'Trạng thái đơn gấp không hợp lệ.',
            'color_test.boolean' => 'Trạng thái test màu không hợp lệ.',
            'split_delivery.boolean' => 'Trạng thái giao tách đơn không hợp lệ.',
            'items.required' => 'Danh sách sản phẩm không được để trống.',
            'items.array' => 'Danh sách sản phẩm không hợp lệ.',
            'items.min' => 'Cần ít nhất 1 sản phẩm.',
            'items.*.product_id.required' => 'Vui lòng chọn sản phẩm.',
            'items.*.product_id.exists' => 'Sản phẩm không tồn tại.',
            'items.*.product_id.integer' => 'Sản phẩm không hợp lệ.',
            'items.*.quantity.required' => 'Số lượng không được để trống.',
            'items.*.quantity.integer' => 'Số lượng phải là số.',
            'items.*.quantity.min' => 'Số lượng phải lớn hơn hoặc bằng 1.',
            'items.*.orientation.string' => 'Chiều ảnh không hợp lệ.',
            'items.*.orientation.max' => 'Chiều ảnh không được vượt quá 20 ký tự.',
            'items.*.crop_ratio.string' => 'Tỷ lệ crop không hợp lệ.',
            'items.*.crop_ratio.max' => 'Tỷ lệ crop không được vượt quá 50 ký tự.',
            'items.*.bleed_mm.string' => 'Thông tin bleed không hợp lệ.',
            'items.*.bleed_mm.max' => 'Thông tin bleed không được vượt quá 50 ký tự.',
            'items.*.cnc_note.string' => 'Ghi chú CNC không hợp lệ.',
            'items.*.print_note.string' => 'Ghi chú in không hợp lệ.',
            'items.*.notes.string' => 'Ghi chú sản phẩm không hợp lệ.',
            'items.*.images.required' => 'Vui lòng tải ảnh cho sản phẩm này.',
            'items.*.images.array' => 'Danh sách ảnh không hợp lệ.',
            'items.*.images.min' => 'Vui lòng tải ít nhất 1 ảnh.',
            'items.*.images.*.string' => 'Đường dẫn ảnh không hợp lệ.',
        ];
    }
}
