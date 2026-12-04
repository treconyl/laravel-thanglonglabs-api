<?php

namespace Modules\Admin\Http\Requests\Customer;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class CreateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Quy tắc tạo KHÁCH HÀNG (studio). Username được tự sinh ở controller nên không
     * cần gửi; tên cửa hàng (shop_name) là bắt buộc.
     */
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'shop_name' => 'required|string|max:255',
            // 10 số (doanh nghiệp), 12 số (CCCD — hộ kinh doanh), hoặc `0123456789-001`
            // (đơn vị trực thuộc). KHÔNG unique — cùng pháp nhân có thể có nhiều tài khoản.
            'tax_code' => ['nullable', 'string', 'regex:'.User::TAX_CODE_REGEX],
            // Mã khách hàng = `partners.code` bên kế toán. UNIQUE vì bên đó cũng unique:
            // hai khách trùng mã sẽ dồn chung một sổ công nợ mà không báo lỗi.
            // Chặn khoảng trắng để mã gõ tay không lệch âm thầm với danh mục kế toán.
            'customer_code' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/', 'unique:users,customer_code'],
            'phone' => 'nullable|string|max:20|unique:users,phone',
            'email' => 'required|email|unique:users,email',
            'role' => 'nullable|string',
            'status' => 'required|in:active,inactive,pending',
            'image' => 'nullable|string',
            'password' => 'required|min:8|confirmed',
            'allow_debt' => 'sometimes|boolean',
            'debt_limit' => 'nullable|numeric|min:0|required_if:allow_debt,1',
            'rush_limit' => ['nullable', 'integer', 'min:0'],
            'email_verified_at' => 'nullable|date',
            'transport_address_id' => 'nullable|exists:addresses,id',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Tên là bắt buộc.',
            'name.max' => 'Tên không được vượt quá 255 ký tự.',
            'shop_name.required' => 'Tên cửa hàng là bắt buộc.',
            'tax_code.regex' => User::TAX_CODE_MESSAGE,
            'customer_code.regex' => 'Mã khách hàng chỉ gồm chữ, số và các ký tự . _ - (không có khoảng trắng).',
            'customer_code.unique' => 'Mã khách hàng này đã gắn cho một khách khác.',
            'customer_code.max' => 'Mã khách hàng tối đa 50 ký tự.',
            'email.email' => 'Email không hợp lệ.',
            'email.unique' => 'Email đã được sử dụng.',
            'phone.unique' => 'Số điện thoại đã được sử dụng.',
            'phone.max' => 'Số điện thoại quá dài.',
            'phone.string' => 'Định dạng số điện thoại không hợp lệ.',
            'status.required' => 'Trạng thái là bắt buộc.',
            'status.in' => 'Trạng thái không hợp lệ.',
            'password.confirmed' => 'Xác nhận mật khẩu không khớp.',
            'password.min' => 'Mật khẩu phải tối thiểu 8 ký tự.',
            'allow_debt.boolean' => 'Cho phép công nợ không hợp lệ.',
            'debt_limit.numeric' => 'Hạn mức công nợ phải là số hợp lệ.',
            'debt_limit.min' => 'Hạn mức công nợ không được âm.',
            'debt_limit.required_if' => 'Vui lòng nhập hạn mức công nợ.',
            'rush_limit.integer' => 'Giới hạn đơn gấp phải là số nguyên.',
            'rush_limit.min' => 'Giới hạn đơn gấp không được âm.',
            'transport_address_id.exists' => 'Địa chỉ giao nhận không tồn tại.',
        ];
    }
}
