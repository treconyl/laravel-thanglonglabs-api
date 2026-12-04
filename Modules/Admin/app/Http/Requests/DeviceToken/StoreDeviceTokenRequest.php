<?php

namespace Modules\Admin\Http\Requests\DeviceToken;

use Illuminate\Foundation\Http\FormRequest;

class StoreDeviceTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:255'],
            'platform' => ['nullable', 'string', 'in:android,ios'],
        ];
    }

    public function messages(): array
    {
        return [
            'token.required' => 'Thiếu device token.',
            'platform.in' => 'Nền tảng chỉ nhận android hoặc ios.',
        ];
    }
}
