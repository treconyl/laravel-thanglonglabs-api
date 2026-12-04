<?php

namespace Modules\User\Http\Requests\Upload;

use Illuminate\Foundation\Http\FormRequest;

class UploadDeleteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'path' => ['required', 'string', 'max:2048'],
        ];
    }

    public function messages(): array
    {
        return [
            'path.required' => 'Vui lòng cung cấp đường dẫn ảnh.',
            'path.string' => 'Đường dẫn ảnh không hợp lệ.',
            'path.max' => 'Đường dẫn ảnh không hợp lệ.',
        ];
    }
}
