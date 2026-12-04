<?php

namespace Modules\User\Http\Requests\Upload;

use Illuminate\Foundation\Http\FormRequest;

class UploadStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required_without_all:image,files', 'file', 'max:307200', 'mimes:jpg,jpeg,png,psd'],
            'image' => ['required_without_all:file,files', 'file', 'max:307200', 'mimes:jpg,jpeg,png,psd'],
            'files' => ['required_without_all:file,image', 'file', 'max:307200', 'mimes:jpg,jpeg,png,psd'],
            'folder' => ['nullable', 'string', 'max:100'],
            'subfolder' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required_without_all' => 'Vui lòng chọn file ảnh.',
            'file.file' => 'File không hợp lệ.',
            'file.max' => 'Dung lượng tối đa 300MB.',
            'file.mimes' => 'Chỉ hỗ trợ JPG/PNG/PSD.',
            'image.required_without_all' => 'Vui lòng chọn file ảnh.',
            'image.file' => 'File không hợp lệ.',
            'image.max' => 'Dung lượng tối đa 300MB.',
            'image.mimes' => 'Chỉ hỗ trợ JPG/PNG/PSD.',
            'files.required_without_all' => 'Vui lòng chọn file ảnh.',
            'files.file' => 'File không hợp lệ.',
            'files.max' => 'Dung lượng tối đa 300MB.',
            'files.mimes' => 'Chỉ hỗ trợ JPG/PNG/PSD.',
        ];
    }
}
