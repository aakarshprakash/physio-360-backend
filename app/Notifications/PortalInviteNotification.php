<?php

namespace App\Notifications;

use App\Tenancy\TenantAwareJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PortalInviteNotification extends Notification implements ShouldQueue
{
    use Queueable, TenantAwareJob; // sent later by a worker, but still through this clinic's mail server

    public function __construct(public string $clinicName, public string $url)
    {
        $this->captureTenant();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Your {$this->clinicName} patient app access")
            ->line("{$this->clinicName} has invited you to the Physio360 patient app, where you can book appointments, follow your exercise program and view invoices.")
            ->action('Activate your account', $this->url)
            ->line('This link expires in 72 hours and can be used once.');
    }
}
