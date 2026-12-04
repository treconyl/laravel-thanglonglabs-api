<?php

namespace Modules\Admin\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class OrderPhotoScanRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:255'],
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Vui lòng quét mã ảnh.',
            'code.string' => 'Mã ảnh không hợp lệ.',
            'code.max' => 'Mã ảnh không hợp lệ.',
        ];
    }
}
