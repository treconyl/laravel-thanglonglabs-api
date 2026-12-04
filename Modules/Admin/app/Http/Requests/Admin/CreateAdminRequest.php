<?php

namespace Modules\Admin\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class CreateAdminRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Chỉ dùng cho tài khoản nội bộ (admin/staff/shipper).
        // Khách hàng dùng CreateCustomerRequest (có shop_name bắt buộc, username tự sinh).
        return [
            'name' => 'required|string|max:255',
            'username' => 'required|string|max:255|unique:users,username',
            'shop_name' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:20|unique:users,phone',
            'email' => 'required|email|unique:users,email',
            'role' => 'required|string|exists:roles,name',
            'status' => 'required|in:active,inactive,pending',
            'gender' => 'nullable|in:male,female,other',
            'description' => 'nullable|string|max:255',
            'image' => 'nullable|string',
            'password' => 'required|min:8|confirmed',
            'email_verified_at' => 'nullable|date',
            'transport_address_id' => 'nullable|exists:addresses,id',
        ];
    }

    /**
     * Determine if the user is authorized to make this request.
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Tên là bắt buộc.',
            'name.max' => 'Tên không được vượt quá 255 ký tự.',
            'role.required' => 'Vai trò là bắt buộc.',
            'role.exists' => 'Vai trò không tồn tại.',
            'username.required' => 'Tên người dùng là bắt buộc.',
            'username.unique' => 'Tên người dùng đã tồn tại.',
            'email.email' => 'Email không hợp lệ.',
            'email.unique' => 'Email đã được sử dụng.',
            'shop_name.required' => 'Tên cửa hàng là bắt buộc.',
            'phone.unique' => 'Số điện thoại đã được sử dụng.',
            'phone.max' => 'Số điện thoại quá dài.',
            'phone.string' => 'Định dạng số điện thoại không hợp lệ.',
            'status.required' => 'Trạng thái là bắt buộc.',
            'status.in' => 'Trạng thái không hợp lệ.',
            'gender.in' => 'Giới tính không hợp lệ.',
            'description.max' => 'Mô tả không được vượt quá 255 ký tự.',
            'password.confirmed' => 'Xác nhận mật khẩu không khớp.',
            'password.min' => 'Mật khẩu phải tối thiểu 8 ký tự.',
            'transport_address_id.exists' => 'Địa chỉ giao nhận không tồn tại.',
        ];
    }
}
