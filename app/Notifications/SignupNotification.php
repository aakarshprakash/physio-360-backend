<?php

namespace App\Notifications;

use App\Auth\SignupVerification;
use App\Services\Mail\SmtpMailManager;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The sign-up code, or (no code) a note that this address already has an account. */
class SignupNotification extends Notification
{
    public function __construct(public ?string $code) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)->mailer(SmtpMailManager::PLATFORM);
        if ($this->code) {
            return $message->subject("{$this->code} is your Physio360 code")
                ->line('Enter this code to finish creating your clinic:')
                ->line("**{$this->code}**")
                ->line('It works for '.SignupVerification::MINUTES.' minutes. If you did not sign up, ignore this email.');
        }

        return $message->subject('You already have a Physio360 account')
            ->line('Someone, probably you, tried to sign up with this email address. It already has an account.')
            ->action('Sign in', rtrim(config('app.frontend_url'), '/').'/login')
            ->line('Forgot your password? Reset it from the sign-in page. If this was not you, ignore this email.');
    }
}
