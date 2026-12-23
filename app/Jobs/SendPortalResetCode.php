<?php

namespace App\Jobs;

use App\Enums\MessageChannel;
use App\Models\Message;
use App\Notifications\PortalResetCodeNotification;
use App\Services\Messaging\TwilioGateway;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\PhoneNumber;
use App\Tenancy\TenantAwareJob;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * A patient app password-reset code. Sent straight to the gateway, never through the message log:
 * staff can read that log, and must not be able to take over a patient's account with the code.
 */
class SendPortalResetCode implements ShouldQueue
{
    use Queueable, TenantAwareJob;

    public int $tries = 1; // a code that arrives late is useless; the patient asks for a new one

    /** @param  list<string>  $emails */
    public function __construct(public array $emails, public ?string $phone, public string $code)
    {
        $this->captureTenant();
    }

    public function handle(TwilioGateway $twilio, SubscriptionService $subscriptions): void
    {
        $tenant = app(TenantContext::class)->require();

        foreach ($this->emails as $email) {
            Notification::route('mail', $email)->notify(new PortalResetCodeNotification($tenant->name, $this->code));
        }

        $to = $this->phone ? PhoneNumber::e164($this->phone, $tenant->country_code) : null;
        if (! $to || ! $subscriptions->entitlements($tenant)->allows('messaging')) {
            return;
        }
        foreach ([MessageChannel::Sms, MessageChannel::WhatsApp] as $channel) {
            if (! $twilio->isConfigured($tenant, $channel)) {
                continue;
            }
            try {
                $twilio->send($tenant, (new Message)->forceFill([
                    'channel' => $channel,
                    'recipient' => $to,
                    'body' => "{$this->code} is your {$tenant->name} patient app code. It expires in 10 minutes. Do not share it.",
                ]));
            } catch (Throwable $e) {
                report($e);
            }

            return;
        }
    }
}
