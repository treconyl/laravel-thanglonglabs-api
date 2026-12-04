<?php

namespace Modules\Admin\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

abstract class ProductPayloadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'product_category_id' => ['required', 'integer', 'exists:product_categories,id'],
            'face_type_id' => ['required', 'integer', 'exists:face_types,id'],
            'frame_group_id' => ['required', 'integer', 'exists:frame_groups,id'],
            'frame_type_id' => ['required', 'integer', 'exists:frame_types,id'],
            'name' => ['required', 'string', 'max:255'],
            'width_cm' => ['required', 'integer', 'min:1'],
            'height_cm' => ['required', 'integer', 'min:1'],
            'price' => ['required', 'integer', 'min:0'],
            'quantity' => ['required', 'integer', 'min:1'],
            'display_sizes' => ['nullable', 'array', 'min:1'],
            'display_sizes.*.width_cm' => ['required_with:display_sizes', 'integer', 'min:1'],
            'display_sizes.*.height_cm' => ['required_with:display_sizes', 'integer', 'min:1'],
            'display_sizes.*.quantity' => ['required_with:display_sizes', 'integer', 'min:1'],
            'display_sizes.*.extra_image_price' => ['nullable', 'integer', 'min:0'],
            'extra_image_price' => ['required', 'integer', 'min:0'],
            'color_name' => ['nullable', 'string', 'max:100'],
            'size_summary' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'string', 'max:255'],
            'orientation' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'product_category_id.required' => 'Vui lòng chọn chuyên mục sản phẩm.',
            'product_category_id.integer' => 'Chuyên mục sản phẩm không hợp lệ.',
            'product_category_id.exists' => 'Chuyên mục sản phẩm không tồn tại.',
            'face_type_id.required' => 'Vui lòng chọn mặt ảnh.',
            'face_type_id.integer' => 'Mặt ảnh không hợp lệ.',
            'face_type_id.exists' => 'Mặt ảnh không tồn tại.',
            'frame_group_id.required' => 'Vui lòng chọn khung.',
            'frame_group_id.integer' => 'Khung không hợp lệ.',
            'frame_group_id.exists' => 'Khung không tồn tại.',
            'frame_type_id.required' => 'Vui lòng chọn loại khung.',
            'frame_type_id.integer' => 'Loại khung không hợp lệ.',
            'frame_type_id.exists' => 'Loại khung không tồn tại.',
            'name.required' => 'Tên sản phẩm là bắt buộc.',
            'name.string' => 'Tên sản phẩm không hợp lệ.',
            'name.max' => 'Tên sản phẩm không được vượt quá 255 ký tự.',
            'width_cm.required' => 'Chiều rộng là bắt buộc.',
            'width_cm.integer' => 'Chiều rộng phải là số nguyên.',
            'width_cm.min' => 'Chiều rộng phải lớn hơn hoặc bằng 1.',
            'height_cm.required' => 'Chiều cao là bắt buộc.',
            'height_cm.integer' => 'Chiều cao phải là số nguyên.',
            'height_cm.min' => 'Chiều cao phải lớn hơn hoặc bằng 1.',
            'price.required' => 'Giá sản phẩm là bắt buộc.',
            'price.integer' => 'Giá sản phẩm phải là số nguyên.',
            'price.min' => 'Giá sản phẩm không được nhỏ hơn 0.',
            'quantity.required' => 'Số ảnh mặc định là bắt buộc.',
            'quantity.integer' => 'Số ảnh mặc định phải là số nguyên.',
            'quantity.min' => 'Số ảnh mặc định phải lớn hơn hoặc bằng 1.',
            'display_sizes.array' => 'Danh sách cỡ hiển thị không hợp lệ.',
            'display_sizes.min' => 'Vui lòng thêm ít nhất một cỡ hiển thị.',
            'display_sizes.*.width_cm.required_with' => 'Chiều rộng của cỡ hiển thị là bắt buộc.',
            'display_sizes.*.width_cm.integer' => 'Chiều rộng của cỡ hiển thị phải là số nguyên.',
            'display_sizes.*.width_cm.min' => 'Chiều rộng của cỡ hiển thị phải lớn hơn hoặc bằng 1.',
            'display_sizes.*.height_cm.required_with' => 'Chiều cao của cỡ hiển thị là bắt buộc.',
            'display_sizes.*.height_cm.integer' => 'Chiều cao của cỡ hiển thị phải là số nguyên.',
            'display_sizes.*.height_cm.min' => 'Chiều cao của cỡ hiển thị phải lớn hơn hoặc bằng 1.',
            'display_sizes.*.quantity.required_with' => 'Số lượng ảnh của cỡ hiển thị là bắt buộc.',
            'display_sizes.*.quantity.integer' => 'Số lượng ảnh của cỡ hiển thị phải là số nguyên.',
            'display_sizes.*.quantity.min' => 'Số lượng ảnh của cỡ hiển thị phải lớn hơn hoặc bằng 1.',
            'display_sizes.*.extra_image_price.integer' => 'Giá ảnh phát sinh của cỡ hiển thị phải là số nguyên.',
            'display_sizes.*.extra_image_price.min' => 'Giá ảnh phát sinh của cỡ hiển thị không được nhỏ hơn 0.',
            'extra_image_price.required' => 'Giá ảnh phát sinh là bắt buộc.',
            'extra_image_price.integer' => 'Giá ảnh phát sinh phải là số nguyên.',
            'extra_image_price.min' => 'Giá ảnh phát sinh không được nhỏ hơn 0.',
            'color_name.string' => 'Màu sắc không hợp lệ.',
            'color_name.max' => 'Màu sắc không được vượt quá 120 ký tự.',
            'size_summary.string' => 'Tên hiển thị kích thước không hợp lệ.',
            'size_summary.max' => 'Tên hiển thị kích thước không được vượt quá 255 ký tự.',
            'orientation.string' => 'Chiều hướng không hợp lệ.',
            'orientation.max' => 'Chiều hướng quá dài.',
            'description.string' => 'Mô tả không hợp lệ.',
            'is_active.boolean' => 'Trạng thái hoạt động không hợp lệ.',
        ];
    }
}
