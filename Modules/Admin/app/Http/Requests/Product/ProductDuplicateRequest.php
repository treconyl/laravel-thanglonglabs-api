<?php

namespace Modules\Admin\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;

class ProductDuplicateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct', 'exists:products,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'ids.required' => 'Vui lòng chọn ít nhất một sản phẩm để nhân đôi.',
            'ids.array' => 'Danh sách sản phẩm không hợp lệ.',
            'ids.min' => 'Vui lòng chọn ít nhất một sản phẩm để nhân đôi.',
            'ids.*.integer' => 'Mã sản phẩm được chọn không hợp lệ.',
            'ids.*.distinct' => 'Danh sách sản phẩm có dữ liệu bị trùng.',
            'ids.*.exists' => 'Có sản phẩm không tồn tại trong hệ thống.',
        ];
    }
}
