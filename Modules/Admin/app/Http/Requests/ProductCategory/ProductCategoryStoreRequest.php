<?php

namespace Modules\Admin\Http\Requests\ProductCategory;

use Illuminate\Foundation\Http\FormRequest;

class ProductCategoryStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:80', 'unique:product_categories,code'],
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Mã chuyên mục là bắt buộc.',
            'code.string' => 'Mã chuyên mục không hợp lệ.',
            'code.max' => 'Mã chuyên mục không được vượt quá 80 ký tự.',
            'code.unique' => 'Mã chuyên mục đã tồn tại.',
            'name.required' => 'Tên chuyên mục là bắt buộc.',
            'name.string' => 'Tên chuyên mục không hợp lệ.',
            'name.max' => 'Tên chuyên mục không được vượt quá 255 ký tự.',
            'is_active.boolean' => 'Trạng thái hoạt động không hợp lệ.',
        ];
    }
}
