<?php

namespace Modules\User\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $userId = $this->user()->id ?? null;

        return [
            'name'               => ['required', 'string', 'max:255'],
            'shop_name'          => ['nullable', 'string', 'max:255'],
            'email'              => ['nullable', 'email', 'max:255', "unique:users,email,{$userId}"],
            'password'           => ['nullable', 'string', 'min:8'],
            'phone'              => ['nullable', 'string', 'max:20', 'regex:/^\\+?[0-9]{6,20}$/', "unique:users,phone,{$userId}"],
            // Cho phép truyền URL ảnh đã upload sẵn thay vì bắt buộc file upload tại đây
            'image'              => ['nullable', 'string', 'max:1024'],

            'dial_code'          => ['nullable', 'string', 'max:10'],
            'contact_method'     => ['nullable', 'in:telegram,whatsapp,email,phone'],
            'telegram_username'  => ['nullable', 'string', 'max:64'],
            'whatsapp_number'    => ['nullable', 'string', 'max:20'],
            'company_name'       => ['nullable', 'string', 'max:255'],
            'description'        => ['nullable', 'string', 'max:500'],
            'heard_from'         => ['nullable', 'string', 'max:255'],

            'birthday'           => ['nullable', 'date'],
            'gender'             => ['nullable', 'in:male,female,other'],

            'payout_method'         => ['nullable', 'in:bank,usdt'],
            'payout_bank_name'      => ['nullable', 'required_if:payout_method,bank', 'string', 'max:191'],
            'payout_bank_code'      => ['nullable', 'string', 'max:50'],
            'payout_account_name'   => ['nullable', 'required_if:payout_method,bank', 'string', 'max:191'],
            'payout_account_number' => ['nullable', 'required_if:payout_method,bank', 'string', 'max:191'],
            'payout_usdt_address'   => ['nullable', 'required_if:payout_method,usdt', 'string', 'max:191'],
            'payout_usdt_network'   => ['nullable', 'required_if:payout_method,usdt', 'string', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'     => 'Vui lòng nhập họ tên.',
            'phone.regex'       => 'Số điện thoại chỉ nhận số và có thể bắt đầu bằng dấu + (6-20 ký tự).',
            'phone.unique'      => 'Số điện thoại đã được sử dụng.',
            'email.email'       => 'Email không hợp lệ.',
            'email.unique'      => 'Email đã được sử dụng.',
            'password.min'      => 'Mật khẩu tối thiểu 8 ký tự.',
        ];
    }
}
