<?php

namespace Modules\User\Http\Requests\Upload;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadsStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $files = $this->file('files');
        if ($files instanceof UploadedFile) {
            $this->files->set('files', [$files]);
        }
    }

    public function rules(): array
    {
        return [
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['file', 'max:307200', 'mimes:jpg,jpeg,png,psd'],
            'folder' => ['nullable', 'string', 'max:100'],
            'subfolder' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function messages(): array
    {
        return [
            'files.required' => 'Vui lòng chọn file ảnh.',
            'files.array' => 'Danh sách file không hợp lệ.',
            'files.max' => 'Tối đa 20 ảnh trong một lần tải.',
            'files.*.file' => 'File không hợp lệ.',
            'files.*.max' => 'Dung lượng tối đa 300MB.',
            'files.*.mimes' => 'Chỉ hỗ trợ JPG/PNG/PSD.',
        ];
    }
}
