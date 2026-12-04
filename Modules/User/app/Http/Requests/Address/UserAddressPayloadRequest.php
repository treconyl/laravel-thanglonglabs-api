<?php

namespace Modules\User\Http\Requests\Address;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Rule và message dùng chung cho thêm/sửa địa chỉ trong danh bạ người dùng.
 *
 * Store và Update nhận payload giống hệt nhau nên gom về đây, theo đúng
 * pattern của ProductPayloadRequest.
 */
abstract class UserAddressPayloadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9]{6,20}$/'],
            'address_type' => ['nullable', 'string', 'in:home,company,other'],
            'address_line' => ['required', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'digits_between:5,6'],
            'is_default' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Vui lòng nhập tên người nhận, ví dụ: Nguyễn Văn An.',
            'name.string' => 'Tên người nhận không hợp lệ.',
            'name.max' => 'Tên người nhận không được dài quá 255 ký tự (hiện đang dài hơn).',

            'phone.required' => 'Vui lòng nhập số điện thoại, ví dụ: 0905123456.',
            'phone.string' => 'Số điện thoại không hợp lệ.',
            'phone.max' => 'Số điện thoại không được dài quá 20 ký tự.',
            'phone.regex' => 'Số điện thoại chỉ gồm chữ số (6-20 số), có thể bắt đầu bằng dấu +. Ví dụ: 0905123456 hoặc +84905123456.',

            'address_type.string' => 'Loại địa chỉ không hợp lệ.',
            'address_type.in' => 'Loại địa chỉ chỉ được là: nhà riêng (home), công ty (company) hoặc khác (other).',

            'address_line.required' => 'Vui lòng nhập địa chỉ chi tiết, ví dụ: 123 Lê Duẩn, P. Thạch Thang, Q. Hải Châu.',
            'address_line.string' => 'Địa chỉ chi tiết không hợp lệ.',
            'address_line.max' => 'Địa chỉ chi tiết không được dài quá 255 ký tự. Hãy rút gọn bớt, phần tỉnh/thành để riêng ở ô Tỉnh/Thành phố.',

            'province.string' => 'Tỉnh/Thành phố không hợp lệ.',
            'province.max' => 'Tỉnh/Thành phố không được dài quá 255 ký tự.',

            'postal_code.string' => 'Mã bưu chính không hợp lệ.',
            'postal_code.digits_between' => 'Mã bưu chính gồm 5-6 chữ số, ví dụ: 43000.',

            'is_default.boolean' => 'Giá trị "đặt làm mặc định" không hợp lệ.',
        ];
    }
}
