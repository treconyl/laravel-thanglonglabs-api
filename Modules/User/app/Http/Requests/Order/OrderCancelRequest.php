<?php

namespace Modules\User\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class OrderCancelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'cancel_reason' => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cancel_reason.required' => 'Vui lòng nhập lý do hủy đơn.',
            'cancel_reason.string' => 'Lý do hủy đơn không hợp lệ.',
            'cancel_reason.max' => 'Lý do hủy đơn không được vượt quá 500 ký tự.',
        ];
    }
}
