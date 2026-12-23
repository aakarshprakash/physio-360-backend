<?php

namespace App\Notifications;

use App\Services\Mail\SmtpMailManager;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent by SYSNAC to the clinic's owner and settings managers 3 days and 1 day before a trial or paid plan ends. */
class SubscriptionEndingNotification extends Notification
{
    /** @param list<string> $losing feature keys */
    public function __construct(
        public string $clinicName,
        public bool $isTrial,
        public ?string $planName,
        public string $endsOn,
        public int $daysLeft,
        public string $readOnlyFrom,
        public array $losing = [],
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $what = $this->isTrial ? 'free trial' : ($this->planName ? "{$this->planName} plan" : 'plan');
        $when = $this->daysLeft === 1 ? 'tomorrow' : "in {$this->daysLeft} days";

        $mail = (new MailMessage)
            ->mailer(SmtpMailManager::PLATFORM)
            ->subject("{$this->clinicName}: your Physio360 {$what} ends {$when}")
            ->line("Your clinic's Physio360 {$what} ends on {$this->endsOn}.");

        $mail = $this->isTrial
            ? $mail->line('After that the clinic moves to the Free plan. All records stay.')
            : $mail->line("Renew before {$this->readOnlyFrom} to keep working; after that the clinic becomes read-only until it renews. All records stay.");
        if ($this->losing !== []) {
            $mail = $mail->line('Features that stop: '.implode(', ', array_map(fn (string $k) => str_replace('_', ' ', $k), $this->losing)).'.');
        }

        return $mail->action($this->isTrial ? 'Choose a plan' : 'Renew now', rtrim((string) config('app.frontend_url'), '/').'/settings?section=subscription');
    }
}
