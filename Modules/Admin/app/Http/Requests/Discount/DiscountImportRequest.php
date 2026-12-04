<?php

namespace Modules\Admin\Http\Requests\Discount;

use Illuminate\Foundation\Http\FormRequest;

class DiscountImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Vui lòng chọn file Excel để import.',
            'file.file' => 'File import không hợp lệ.',
            'file.mimes' => 'File import phải có định dạng .xlsx.',
        ];
    }
}
