<?php

namespace App\Notifications\Auth;

use App\Mail\ForgotPasswordMail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class PasswordResetNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public string $token,
        public string $resetUrl,
        public int $ttlMinutes = 60
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): ForgotPasswordMail
    {
        return (new ForgotPasswordMail($notifiable, $this->token, $this->resetUrl, $this->ttlMinutes))
            ->to($notifiable->email);
    }
}
