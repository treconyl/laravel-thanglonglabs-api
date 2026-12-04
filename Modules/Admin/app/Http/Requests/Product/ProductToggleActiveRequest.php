<?php

namespace Modules\Admin\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class ProductToggleActiveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:products,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'ids.required' => 'Vui lòng chọn ít nhất 1 sản phẩm.',
            'ids.array' => 'Danh sách ID không hợp lệ.',
            'ids.min' => 'Vui lòng chọn ít nhất 1 sản phẩm.',
            'ids.*.integer' => 'ID sản phẩm phải là số nguyên.',
            'ids.*.exists' => 'Có ID sản phẩm không tồn tại.',
        ];
    }
}
