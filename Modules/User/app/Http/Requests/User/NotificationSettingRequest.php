<?php

namespace Modules\User\Http\Requests\User;

use Illuminate\Foundation\Http\FormRequest;

class NotificationSettingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'telegram_notifications_enabled' => ['sometimes', 'boolean'],
            'google_notifications_enabled' => ['sometimes', 'boolean'],
            'telegram_bot_token' => ['nullable', 'string', 'max:255'],
            'telegram_chat_id' => ['nullable', 'string', 'max:255'],
            'google_notification_token' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'telegram_notifications_enabled.boolean' => 'Giá trị không hợp lệ.',
            'google_notifications_enabled.boolean' => 'Giá trị không hợp lệ.',
        ];
    }
}
