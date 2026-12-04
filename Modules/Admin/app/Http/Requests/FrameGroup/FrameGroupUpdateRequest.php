<?php

namespace Modules\Admin\Http\Requests\FrameGroup;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FrameGroupUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:80', Rule::unique('frame_groups', 'code')->ignore($this->route('frame_group') ?? $this->route('id'))],
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Mã khung là bắt buộc.',
            'code.string' => 'Mã khung không hợp lệ.',
            'code.max' => 'Mã khung không được vượt quá 80 ký tự.',
            'code.unique' => 'Mã khung đã tồn tại.',
            'name.required' => 'Tên khung là bắt buộc.',
            'name.string' => 'Tên khung không hợp lệ.',
            'name.max' => 'Tên khung không được vượt quá 255 ký tự.',
            'is_active.boolean' => 'Trạng thái hoạt động không hợp lệ.',
        ];
    }
}
