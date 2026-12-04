<?php

namespace App\Http\Requests\Workshop;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class WorkshopCallbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Fail closed: no configured token means nobody may call back.
        $expected = (string) config('services.workshop.callback_token');
        if ($expected === '') {
            return false;
        }

        $token = (string) $this->header('X-WORKSHOP-TOKEN', $this->input('token'));

        return hash_equals($expected, $token);
    }

    public function rules(): array
    {
        return [
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'order_code' => ['nullable', 'string', 'max:50'],
            'status' => ['required', 'string', 'in:success,failed'],
            'processed' => ['nullable', 'integer', 'min:0'],
            'failed' => ['nullable', 'integer', 'min:0'],
            'message' => ['nullable', 'string', 'max:500'],
            'results' => ['nullable', 'array'],
            'barcode' => ['nullable', 'string', 'max:32'],
            'composed_image_url' => ['nullable', 'string', 'max:255'],
            'cut_txt_url' => ['nullable', 'string', 'max:255'],
            'actual_height_cm' => ['nullable', 'numeric'],
            'utilization' => ['nullable', 'numeric'],
            'layout' => ['nullable', 'array'],
        ];
    }

    public function messages(): array
    {
        return [
            'status.required' => 'Thiếu trạng thái xử lý.',
            'status.in' => 'Trạng thái xử lý không hợp lệ.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $orderId = $this->input('order_id');
            $orderCode = $this->input('order_code');

            if (empty($orderId) && empty($orderCode)) {
                $validator->errors()->add('order_id', 'Vui lòng cung cấp order_id hoặc order_code.');
            }
        });
    }
}
