<?php

namespace Modules\User\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class OrderUpdateItemsRequest extends FormRequest
{
    private const IMAGE_PATH_RULES = [
        'string',
        'max:1024',
        'not_regex:/(^|\/)\.\.(\/|\z)/',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['nullable', 'integer', 'exists:order_items,id'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1'],
            'items.*.is_custom_size' => ['nullable', 'boolean'],
            'items.*.custom_width_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'items.*.custom_height_cm' => ['nullable', 'numeric', 'min:1', 'max:500'],
            'items.*.custom_material' => ['nullable', 'string', 'max:50'],
            'items.*.custom_frame_code' => ['nullable', 'string', 'max:50'],
            'items.*.custom_frame_color' => ['nullable', 'string', 'max:50'],
            'items.*.custom_has_edge' => ['nullable', 'boolean'],
            'items.*.custom_edge_color' => ['nullable', 'string', 'max:50'],
            'items.*.pricing_size_label' => ['nullable', 'string', 'max:50'],
            'items.*.face_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.frame_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.orientation' => ['nullable', 'string', 'max:20'],
            'items.*.crop_ratio' => ['nullable', 'string', 'max:50'],
            'items.*.bleed_mm' => ['nullable', 'string', 'max:50'],
            'items.*.has_stand' => ['nullable', 'boolean'],
            'items.*.has_hook' => ['nullable', 'boolean'],
            'items.*.album_box' => ['nullable', 'boolean'],
            'items.*.album_box_type' => ['nullable', 'string', 'in:standard,premium,photo'],
            'items.*.album_lining' => ['nullable', 'boolean'],
            'items.*.cnc_note' => ['nullable', 'string'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
            'items.*.images' => ['nullable', 'array'],
            'items.*.images.*' => self::IMAGE_PATH_RULES,
            'items.*.extra_images' => ['nullable', 'array'],
            'items.*.extra_images.*' => self::IMAGE_PATH_RULES,
            'items.*.extra_product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.extra_product_id_3' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.extra_images_3' => ['nullable', 'array'],
            'items.*.extra_images_3.*' => self::IMAGE_PATH_RULES,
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
            'items.required' => 'Danh sách sản phẩm không được để trống.',
            'items.array' => 'Danh sách sản phẩm không hợp lệ.',
            'items.min' => 'Cần ít nhất 1 sản phẩm.',
            'items.*.id.exists' => 'Sản phẩm không tồn tại.',
            'items.*.product_id.exists' => 'Sản phẩm đã chọn không tồn tại.',
            'items.*.quantity.min' => 'Số lượng phải từ 1 trở lên.',
            'items.*.album_box_type.in' => 'Loại hộp không hợp lệ.',
            'items.*.images.*.not_regex' => 'Đường dẫn ảnh không hợp lệ.',
            'items.*.extra_images.*.not_regex' => 'Đường dẫn ảnh không hợp lệ.',
            'items.*.extra_images_3.*.not_regex' => 'Đường dẫn ảnh không hợp lệ.',
        ];
    }
}
