<?php

namespace App\Notifications\Auth;

use App\Mail\UserRegisteredMail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class WelcomeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [10, 30, 60];

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(User $notifiable): UserRegisteredMail
    {
        return (new UserRegisteredMail($notifiable))
            ->to($notifiable->email);
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(User $notifiable): array
    {
        return [
            'type' => 'welcome',
            'title' => 'Chào mừng đến với ' . config('brand.name'),
            'message' => 'Tài khoản của bạn đã được tạo thành công. Hãy hoàn thiện hồ sơ để bắt đầu đặt đơn.',
        ];
    }
}
