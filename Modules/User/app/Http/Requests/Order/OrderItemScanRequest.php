<?php

namespace Modules\User\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class OrderItemScanRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:255'],
            'action' => ['nullable', 'string', 'in:complete,print,deliver'],
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Vui lòng quét mã QR đơn hàng.',
            'code.string' => 'Mã QR không hợp lệ.',
            'code.max' => 'Mã QR không hợp lệ.',
        ];
    }
}
