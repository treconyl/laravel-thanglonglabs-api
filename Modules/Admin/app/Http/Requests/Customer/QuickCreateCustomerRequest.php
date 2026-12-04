<?php

namespace Modules\Admin\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;

class QuickCreateCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Quy tắc TẠO NHANH khách vãng lai ngay trong form admin đặt đơn hộ.
     *
     * Chỉ hỏi đúng 3 thứ admin thật sự có ở quầy: tên, số điện thoại, địa chỉ.
     * Email / mật khẩu / username / tên cửa hàng do controller tự sinh vì khách
     * vãng lai không có email và không bao giờ đăng nhập.
     *
     * CỐ Ý KHÔNG có rule `unique:users,phone` (khác `CreateCustomerRequest`):
     * trùng SĐT nghĩa là khách đã có sẵn trong hệ thống, controller dùng lại bản
     * ghi cũ và trả về cho FE chọn luôn. Bắn lỗi validate giữa lúc đang nhập đơn
     * chỉ tổ bắt admin gõ lại từ đầu.
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            'address_line' => ['required', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Chuẩn hoá SĐT về chữ số thuần trước khi validate.
     *
     * Toàn bộ `users.phone` đang lưu ở dạng số thuần, nên "0912 345 678" gõ ở quầy
     * phải được bóc dấu cách/gạch thì bước dò trùng trong controller mới nhận ra
     * khách cũ — không thì cùng một người lại đẻ thêm bản ghi thứ hai.
     */
    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('phone')) {
            // Về SỐ THUẦN, và quy `+84…`/`84…` về dạng `0…`. Toàn bộ 139 số đang có
            // trong DB đều là số thuần bắt đầu bằng `0`; giữ lại dấu `+` thì
            // `+84912345678` không khớp `0912345678` ở bước dò trùng bên dưới →
            // đẻ khách trùng và lưu một dạng số lệch với phần còn lại của hệ thống.
            $digits = preg_replace('/\D/', '', (string) $this->input('phone'));

            if (str_starts_with($digits, '84') && strlen($digits) >= 11) {
                $digits = '0'.substr($digits, 2);
            }

            $merge['phone'] = $digits;
        }

        foreach (['name', 'address_line', 'province'] as $field) {
            if ($this->filled($field)) {
                $merge[$field] = trim((string) $this->input($field));
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Tên khách hàng là bắt buộc.',
            'name.max' => 'Tên khách hàng không được vượt quá 255 ký tự.',
            'phone.required' => 'Số điện thoại là bắt buộc.',
            'phone.max' => 'Số điện thoại quá dài.',
            'phone.string' => 'Định dạng số điện thoại không hợp lệ.',
            'address_line.required' => 'Địa chỉ nhận hàng là bắt buộc.',
            'address_line.max' => 'Địa chỉ không được vượt quá 255 ký tự.',
            'province.max' => 'Tỉnh/Thành phố không được vượt quá 255 ký tự.',
        ];
    }
}
