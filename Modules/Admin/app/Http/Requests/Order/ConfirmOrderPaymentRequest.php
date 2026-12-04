<?php

namespace Modules\Admin\Http\Requests\Order;

use App\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Nút "[ĐÃ NHẬN TIỀN]" — `POST /v1/admin/orders/{id}/confirm-payment`.
 *
 * Cả ba ô đều TUỲ CHỌN: thứ bắt buộc để truy vết là NHÂN VIÊN + THỜI GIAN (quy tắc 5 của
 * khách, 13/09/2026), và hai thứ đó server tự ghi — client không gửi được. Quyền gác ở
 * route (`admin.permission:update-order`).
 */
class ConfirmOrderPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'payment_method' => ['nullable', 'string', Rule::in(array_keys(Order::PAYMENT_METHODS))],
            'payment_amount' => ['nullable', 'integer', 'min:0', 'max:1000000000000'],
            'payment_note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payment_method.in' => 'Hình thức thanh toán không hợp lệ.',
            'payment_amount.integer' => 'Số tiền phải là số nguyên (đồng).',
            'payment_amount.min' => 'Số tiền không được âm.',
            'payment_amount.max' => 'Số tiền quá lớn.',
            'payment_note.max' => 'Ghi chú tối đa 500 ký tự.',
        ];
    }
}
