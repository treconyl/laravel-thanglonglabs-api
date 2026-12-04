<?php

namespace Modules\Admin\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;

class AnnouncementUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'title'        => ['sometimes', 'string', 'max:255'],
            'slug'         => ['nullable', 'string', 'max:255'],
            'content'      => ['nullable', 'string'],
            'image'        => ['nullable', 'string', 'max:1024'],
            'is_active'    => ['nullable', 'boolean'],
            'is_pinned'    => ['nullable', 'boolean'],
            'show_popup'   => ['nullable', 'boolean'],
            'published_at' => ['nullable', 'date'],
        ];
    }
}
