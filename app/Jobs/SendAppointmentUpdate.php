<?php

namespace App\Jobs;

use App\Enums\MessageChannel;
use App\Exceptions\DomainRuleViolation;
use App\Models\Appointment;
use App\Notifications\AppointmentNotification;
use App\Services\Messaging\Messenger;
use App\Services\Subscriptions\SubscriptionService;
use App\Tenancy\TenantAwareJob;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/**
 * Tells the patient that staff moved or cancelled their visit: by email, as reminders are sent, and by
 * WhatsApp (or SMS) when the plan includes messaging and a gateway is set up. Opted-out patients get nothing.
 */
class SendAppointmentUpdate implements ShouldQueue
{
    use Queueable, TenantAwareJob;

    public int $tries = 3;

    public array $backoff = [30, 120];

    /** @param 'rescheduled'|'cancelled' $kind */
    public function __construct(public int $appointmentId, public string $kind)
    {
        $this->captureTenant();
    }

    public function handle(Messenger $messenger, SubscriptionService $subscriptions): void
    {
        $appointment = Appointment::query()->with(['patient', 'practitioner', 'branch', 'tenant'])->find($this->appointmentId);
        $patient = $appointment?->patient;
        if (! $patient || $patient->messaging_opted_out_at) {
            return;
        }

        if ($patient->email) {
            Notification::route('mail', $patient->email)->notify(new AppointmentNotification($appointment, $this->kind));
        }

        if (! $subscriptions->entitlements($appointment->tenant)->allows('messaging')) {
            return;
        }
        $channel = collect([MessageChannel::WhatsApp, MessageChannel::Sms])->first(fn (MessageChannel $c) => $messenger->canDeliver($appointment->tenant, $c));
        if (! $channel) {
            return;
        }

        try {
            $messenger->send([
                'channel' => $channel,
                'purpose' => 'appointment_reminder',
                'patient' => $patient,
                'appointment_id' => $appointment->id,
                'branch_id' => $appointment->branch_id,
                'body' => $this->text($appointment),
            ], allowManual: false);
        } catch (DomainRuleViolation) {
            // No usable mobile number: the email (if any) is all we can do.
        }
    }

    private function text(Appointment $a): string
    {
        $when = CarbonImmutable::parse($a->local_starts_at)->format('D j M, g:i A');

        return $this->kind === 'cancelled'
            ? "Dear {$a->patient->first_name}, your appointment at {$a->tenant->name} on {$when} has been cancelled. Please contact the clinic to book again."
            : "Dear {$a->patient->first_name}, your appointment at {$a->tenant->name} has been moved to {$when} with {$a->practitioner->name}.";
    }
}
