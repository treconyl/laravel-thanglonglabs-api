<?php

namespace Modules\Admin\Http\Requests\CustomerDiscount;

use App\Models\CustomerProductDiscount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustomerDiscountUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'discount_type' => ['required', Rule::in(CustomerProductDiscount::TYPES)],
            'discount_value' => ['required', 'integer', 'min:0', $this->valueMaxRule()],
            'note' => 'nullable|string|max:255',
        ];
    }

    private function valueMaxRule(): string
    {
        // Trần theo ĐƠN VỊ (phần trăm / tiền), không theo chiều tăng-giảm.
        return CustomerProductDiscount::typeIsPercent($this->input('discount_type'))
            ? 'max:100'
            : 'max:99999999';
    }

    public function messages(): array
    {
        return [
            'discount_type.required' => 'Vui lòng chọn loại chiết khấu.',
            'discount_type.in' => 'Loại chiết khấu không hợp lệ.',
            'discount_value.required' => 'Vui lòng nhập giá trị chiết khấu.',
            'discount_value.integer' => 'Giá trị chiết khấu phải là số nguyên.',
            'discount_value.min' => 'Giá trị chiết khấu không được âm.',
            'discount_value.max' => 'Giá trị chiết khấu vượt mức cho phép.',
            'note.max' => 'Ghi chú quá dài.',
        ];
    }

    public function attributes(): array
    {
        return [
            'discount_type' => 'loại chiết khấu',
            'discount_value' => 'giá trị chiết khấu',
            'note' => 'ghi chú',
        ];
    }
}
