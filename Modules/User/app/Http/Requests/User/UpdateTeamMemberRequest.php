<?php

namespace Modules\User\Http\Requests\User;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeamMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $teamMemberId = $this->route('id');

        return [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')->ignore($teamMemberId)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($teamMemberId)],
            'phone' => [
                'nullable',
                'string',
                'max:20',
                'regex:/^\+?[0-9]{6,20}$/',
                Rule::unique('users', 'phone')->ignore($teamMemberId),
            ],
            'status' => ['required', Rule::in([User::ACTIVE, User::INACTIVE])],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Vui lòng nhập họ tên nhân viên.',
            'username.required' => 'Vui lòng nhập tên đăng nhập.',
            'username.unique' => 'Tên đăng nhập đã được sử dụng.',
            'email.required' => 'Vui lòng nhập email.',
            'email.email' => 'Email không hợp lệ.',
            'email.unique' => 'Email đã được sử dụng.',
            'phone.regex' => 'Số điện thoại chỉ nhận số và có thể bắt đầu bằng dấu + (6-20 ký tự).',
            'phone.unique' => 'Số điện thoại đã được sử dụng.',
            'status.required' => 'Vui lòng chọn trạng thái tài khoản.',
        ];
    }
}
