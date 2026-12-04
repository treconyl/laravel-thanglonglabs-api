<?php

namespace Modules\User\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;

class OrderUpdateDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'delivery_name' => ['nullable', 'string', 'max:255'],
            'couple_name' => ['nullable', 'string', 'max:255'],
            'bride_name' => ['nullable', 'string', 'max:255'],
            'groom_name' => ['nullable', 'string', 'max:255'],
            'delivery_phone' => ['nullable', 'string', 'max:50'],
            'delivery_address' => ['nullable', 'string'],
            'delivery_notes' => ['nullable', 'string'],
            'expected_delivery_at' => ['nullable', 'date'],
            'rush' => ['nullable', 'boolean'],
            'color_test' => ['nullable', 'boolean'],
            'split_delivery' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ];
    }
}
