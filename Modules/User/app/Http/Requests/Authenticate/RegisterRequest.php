<?php

namespace Modules\User\Http\Requests\Authenticate;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'shop_name' => 'required|string|max:255',
            // BẮT BUỘC khi khách tự đăng ký: không có MST thì admin không xác thực được
            // tài khoản (xem `UpdateCustomerRequest`). Hộ kinh doanh / cá nhân điền CCCD
            // 12 số — phần lớn studio ảnh cưới là hộ kinh doanh. Xem `User::TAX_CODE_REGEX`.
            'tax_code' => ['required', 'string', 'regex:'.User::TAX_CODE_REGEX],
            'email' => 'required|string|email|max:255|unique:users',
            'phone' => 'required|string|max:20|unique:users,phone',
            'password' => 'required|string|min:8|confirmed',
            'agree' => 'accepted',
            'heard_from' => 'required|string|max:255',
            'ref' => 'nullable|string|max:191',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Họ tên là bắt buộc.',
            'shop_name.required' => 'Tên cửa hàng / Studio là bắt buộc.',
            'tax_code.required' => 'Mã số thuế là bắt buộc.',
            'tax_code.regex' => User::TAX_CODE_MESSAGE,
            'email.required' => 'Vui lòng nhập email.',
            'email.email' => 'Email không đúng định dạng.',
            'email.unique' => 'Email này đã được sử dụng.',
            'phone.required' => 'Vui lòng nhập số điện thoại.',
            'phone.unique' => 'Số điện thoại này đã được sử dụng.',
            'password.required' => 'Vui lòng nhập mật khẩu.',
            'password.min' => 'Mật khẩu phải có ít nhất 8 ký tự.',
            'password.confirmed' => 'Mật khẩu nhập lại không khớp.',
            'agree.accepted' => 'Bạn phải chấp nhận điều khoản sử dụng.',
            'heard_from.required' => 'Vui lòng cho biết bạn biết đến chúng tôi từ đâu.',
            'heard_from.max' => 'Tên nguồn quá dài.',
            'ref.max' => 'Mã giới thiệu quá dài.',
        ];
    }
}
