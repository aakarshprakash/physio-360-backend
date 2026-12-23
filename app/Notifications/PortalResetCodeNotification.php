<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PortalResetCodeNotification extends Notification
{
    public function __construct(public string $clinicName, public string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Your {$this->clinicName} patient app code")
            ->line("Use this code to set a new password for the {$this->clinicName} patient app:")
            ->line("**{$this->code}**")
            ->line('It expires in 10 minutes and works once. If you did not ask for it, you can ignore this email.');
    }
}
