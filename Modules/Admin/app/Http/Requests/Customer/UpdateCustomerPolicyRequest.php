<?php

namespace Modules\Admin\Http\Requests\Customer;

use App\Support\CustomerPolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Hộp "CHÍNH SÁCH KHÁCH HÀNG" trên hồ sơ khách — `PUT /v1/admin/customer/{user}/policy`.
 *
 * Form luôn gửi đủ CẢ HAI ô nên cả hai `required`: thiếu một ô là client gửi sai, đừng
 * lặng lẽ giữ giá trị cũ rồi báo "Đã lưu".
 *
 * Chỉ nhận % DƯƠNG (0 → 100): giảm giá riêng cho khách đã có đường riêng (chiết khấu theo sản
 * phẩm) và là chính sách "chiết khấu riêng" sau này — không trộn vào ô này.
 */
class UpdateCustomerPolicyRequest extends FormRequest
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
            'price_adjustment' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.CustomerPolicy::MAX_PRICE_ADJUSTMENT],
            'payment_before_production' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'price_adjustment.required' => 'Nhập % điều chỉnh giá (0 = đúng giá website).',
            'price_adjustment.numeric' => '% điều chỉnh giá phải là số.',
            'price_adjustment.decimal' => '% điều chỉnh giá tối đa 2 chữ số thập phân.',
            'price_adjustment.min' => '% điều chỉnh giá không được âm.',
            'price_adjustment.max' => '% điều chỉnh giá tối đa là '.CustomerPolicy::MAX_PRICE_ADJUSTMENT.'%.',
            'payment_before_production.required' => 'Thiếu lựa chọn "Yêu cầu thanh toán trước khi sản xuất".',
            'payment_before_production.boolean' => 'Lựa chọn "Yêu cầu thanh toán trước khi sản xuất" không hợp lệ.',
        ];
    }
}
