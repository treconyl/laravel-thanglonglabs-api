<?php

namespace Modules\Admin\Http\Requests\TransportAddress;

use Illuminate\Foundation\Http\FormRequest;

class TransportAddressUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_id' => 'nullable|exists:users,id',
            'name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:50',
            'address_line' => 'required|string|max:255',
            'province' => 'nullable|string|max:255',
            'postal_code' => 'nullable|string|max:20',
        ];
    }

    public function messages(): array
    {
        return [
            'user_id.exists' => 'Người dùng không tồn tại.',
            'address_line.required' => 'Vui lòng nhập điểm nhận.',
        ];
    }
}
