<?php

namespace Modules\Admin\Http\Requests\Discount;

use App\Models\CustomerProductDiscount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DiscountStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Trần giá trị phụ thuộc kiểu ĐƠN VỊ (phần trăm hay tiền), không phụ thuộc
        // chiều tăng/giảm — nên phải hỏi `typeIsPercent()` chứ không so bằng
        // `TYPE_PERCENT`, kẻo `add_percent` bị cho nhập tới 99.999.999%.
        $isPercent = CustomerProductDiscount::typeIsPercent($this->input('discount_type'));

        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'product_id' => [
                'required',
                'integer',
                'exists:products,id',
                Rule::unique('customer_product_discounts', 'product_id')
                    ->where(fn ($query) => $query->where('user_id', $this->integer('user_id'))),
            ],
            'discount_type' => ['required', Rule::in(CustomerProductDiscount::TYPES)],
            'discount_value' => ['required', 'integer', 'min:0', 'max:'.($isPercent ? 100 : 99999999)],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'user_id.required' => 'Vui lòng chọn khách hàng.',
            'user_id.exists' => 'Khách hàng không tồn tại.',
            'product_id.required' => 'Vui lòng chọn sản phẩm.',
            'product_id.exists' => 'Sản phẩm không tồn tại.',
            'product_id.unique' => 'Khách hàng này đã có chiết khấu cho sản phẩm đã chọn.',
            'discount_type.required' => 'Vui lòng chọn kiểu chiết khấu.',
            'discount_type.in' => 'Kiểu chiết khấu không hợp lệ.',
            'discount_value.required' => 'Vui lòng nhập giá trị chiết khấu.',
            'discount_value.max' => 'Giá trị chiết khấu vượt quá giới hạn cho phép.',
        ];
    }

    public function attributes(): array
    {
        return [
            'user_id' => 'khách hàng',
            'product_id' => 'sản phẩm',
            'discount_type' => 'kiểu chiết khấu',
            'discount_value' => 'giá trị chiết khấu',
            'note' => 'ghi chú',
        ];
    }
}
