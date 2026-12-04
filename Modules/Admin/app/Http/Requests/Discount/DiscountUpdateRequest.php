<?php

namespace Modules\Admin\Http\Requests\Discount;

use App\Models\CustomerProductDiscount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DiscountUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Xem chú thích ở `DiscountStoreRequest`: trần theo ĐƠN VỊ, không theo chiều.
        $isPercent = CustomerProductDiscount::typeIsPercent($this->input('discount_type'));

        return [
            'discount_type' => ['required', Rule::in(CustomerProductDiscount::TYPES)],
            'discount_value' => ['required', 'integer', 'min:0', 'max:'.($isPercent ? 100 : 99999999)],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'discount_type.required' => 'Vui lòng chọn kiểu chiết khấu.',
            'discount_type.in' => 'Kiểu chiết khấu không hợp lệ.',
            'discount_value.required' => 'Vui lòng nhập giá trị chiết khấu.',
            'discount_value.max' => 'Giá trị chiết khấu vượt quá giới hạn cho phép.',
        ];
    }

    public function attributes(): array
    {
        return [
            'discount_type' => 'kiểu chiết khấu',
            'discount_value' => 'giá trị chiết khấu',
            'note' => 'ghi chú',
        ];
    }
}
