<?php

namespace App\Notifications\Auth;

use App\Mail\VerifyEmailOtpMail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class VerifyEmailOtpNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public string $otp,
        public ?int $ttlMinutes = 10
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): VerifyEmailOtpMail
    {
        return (new VerifyEmailOtpMail($notifiable, $this->otp, $this->ttlMinutes))
            ->to($notifiable->email);
    }
}
