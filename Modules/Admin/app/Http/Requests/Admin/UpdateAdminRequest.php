<?php

namespace Modules\Admin\Http\Requests\Admin;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAdminRequest extends FormRequest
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
        $model = $this->route('admin');
        $userId = $model instanceof User ? $model->getKey() : $model;

        return [
            'name' => 'required|string|max:255',
            'shop_name' => 'nullable|string|max:255',
            'role' => 'nullable|string|exists:roles,name',
            'status' => 'required|in:active,inactive,pending',
            'gender' => 'nullable|in:male,female,other',
            'description' => 'nullable|string|max:255',
            'image' => 'nullable|string',
            'password' => 'nullable|min:8|confirmed',
            'email' => 'required|email|unique:users,email,'.$userId,
            'phone' => 'nullable|string|max:20|unique:users,phone,'.$userId,
            'allow_debt' => 'sometimes|boolean',
            'debt_limit' => 'nullable|numeric|min:0|required_if:allow_debt,1',
            'email_verified_at' => 'nullable|date',
            'transport_address_id' => 'nullable|exists:addresses,id',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Tên là bắt buộc.',
            'name.max' => 'Tên không được vượt quá 255 ký tự.',
            'role.required' => 'Vai trò là bắt buộc.',
            'role.exists' => 'Vai trò không tồn tại.',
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
            'allow_debt.boolean' => 'Cho phép công nợ không hợp lệ.',
            'debt_limit.numeric' => 'Hạn mức công nợ phải là số hợp lệ.',
            'debt_limit.min' => 'Hạn mức công nợ không được âm.',
            'debt_limit.required_if' => 'Vui lòng nhập hạn mức công nợ.',
            'transport_address_id.exists' => 'Địa chỉ giao nhận không tồn tại.',
        ];
    }

    /**
     * Determine if the user is authorized to make this request.
     */
}
