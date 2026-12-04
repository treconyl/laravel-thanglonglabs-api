<?php

namespace Modules\User\Http\Requests\Order;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class OrderIdentifyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'qr_payload' => [
                'nullable',
                'string',
                'max:255',
                'required_without:image_file',
            ],
            'image_file' => [
                'nullable',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:25600',
                'required_without:qr_payload',
            ],
            'order_id' => ['nullable', 'integer', 'exists:orders,id'],
            'filter_mode' => ['nullable', 'string', 'in:date,month,recent,7days,14days'],
            'filter_date' => ['nullable', 'date_format:Y-m-d'],
            'filter_month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'rotate' => ['nullable', 'integer', 'in:0,90,180,270'],
            'orientation_filter' => ['nullable', 'string', 'in:all,portrait,landscape,square'],
            'size_filter' => ['nullable', 'string', 'max:60'],
            'customer_filter' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $hasQr = is_string($this->input('qr_payload')) && trim((string) $this->input('qr_payload')) !== '';
            $hasImage = $this->hasFile('image_file');

            if ($hasQr && $hasImage) {
                $validator->errors()->add('qr_payload', 'Chỉ được gửi QR hoặc ảnh trong một yêu cầu.');
                $validator->errors()->add('image_file', 'Chỉ được gửi QR hoặc ảnh trong một yêu cầu.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'qr_payload.required_without' => 'Vui lòng cung cấp QR hoặc ảnh để nhận diện.',
            'image_file.required_without' => 'Vui lòng cung cấp QR hoặc ảnh để nhận diện.',
            'image_file.image' => 'File tải lên phải là ảnh hợp lệ.',
            'image_file.mimes' => 'Chỉ hỗ trợ ảnh jpg, jpeg, png hoặc webp.',
        ];
    }
}
