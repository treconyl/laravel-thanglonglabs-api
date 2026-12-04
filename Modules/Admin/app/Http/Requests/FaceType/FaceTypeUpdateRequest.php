<?php

namespace Modules\Admin\Http\Requests\FaceType;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FaceTypeUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:80', Rule::unique('face_types', 'code')->ignore($this->route('face_type') ?? $this->route('id'))],
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Mã mặt ảnh là bắt buộc.',
            'code.string' => 'Mã mặt ảnh không hợp lệ.',
            'code.max' => 'Mã mặt ảnh không được vượt quá 80 ký tự.',
            'code.unique' => 'Mã mặt ảnh đã tồn tại.',
            'name.required' => 'Tên mặt ảnh là bắt buộc.',
            'name.string' => 'Tên mặt ảnh không hợp lệ.',
            'name.max' => 'Tên mặt ảnh không được vượt quá 255 ký tự.',
            'is_active.boolean' => 'Trạng thái hoạt động không hợp lệ.',
        ];
    }
}
