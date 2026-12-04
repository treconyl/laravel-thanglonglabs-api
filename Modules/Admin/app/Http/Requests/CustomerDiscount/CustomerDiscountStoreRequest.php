<?php

namespace Modules\Admin\Http\Requests\CustomerDiscount;

use App\Models\CustomerProductDiscount;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustomerDiscountStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $userId = $this->route('user');
        $userId = $userId instanceof User ? $userId->getKey() : $userId;

        return [
            'product_id' => [
                'required',
                'integer',
                'exists:products,id',
                Rule::unique('customer_product_discounts', 'product_id')
                    ->where(fn ($q) => $q->where('user_id', $userId)),
            ],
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
            'product_id.required' => 'Vui lòng chọn sản phẩm.',
            'product_id.exists' => 'Sản phẩm không tồn tại.',
            'product_id.unique' => 'Sản phẩm này đã được cấu hình chiết khấu cho khách.',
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
            'product_id' => 'sản phẩm',
            'discount_type' => 'loại chiết khấu',
            'discount_value' => 'giá trị chiết khấu',
            'note' => 'ghi chú',
        ];
    }
}
