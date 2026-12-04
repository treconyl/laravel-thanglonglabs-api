<?php

namespace Modules\Admin\Http\Requests\FrameType;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FrameTypeUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:80', Rule::unique('frame_types', 'code')->ignore($this->route('frame_type') ?? $this->route('id'))],
            'name' => ['required', 'string', 'max:255'],
            'image' => ['nullable', 'string', 'max:2048'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Mã loại khung là bắt buộc.',
            'code.string' => 'Mã loại khung không hợp lệ.',
            'code.max' => 'Mã loại khung không được vượt quá 80 ký tự.',
            'code.unique' => 'Mã loại khung đã tồn tại.',
            'name.required' => 'Tên loại khung là bắt buộc.',
            'name.string' => 'Tên loại khung không hợp lệ.',
            'name.max' => 'Tên loại khung không được vượt quá 255 ký tự.',
            'image.string' => 'Ảnh loại khung không hợp lệ.',
            'image.max' => 'Đường dẫn ảnh loại khung quá dài.',
            'is_active.boolean' => 'Trạng thái hoạt động không hợp lệ.',
        ];
    }
}
