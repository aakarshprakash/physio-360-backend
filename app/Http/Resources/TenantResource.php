<?php

namespace App\Http\Resources;

use App\Enums\MessageChannel;
use App\Models\Tenant;
use App\Services\Messaging\TwilioGateway;
use App\Services\Payments\RazorpayGateway;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Http\Request;

/** @mixin Tenant */
class TenantResource extends Resource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'legal_name' => $this->legal_name,
            'email' => $this->email,
            'phone' => $this->phone,
            'tax_number' => $this->tax_number,
            'address' => $this->address,
            'country_code' => $this->country_code,
            'timezone' => $this->timezone,
            'locale' => $this->locale,
            'status' => $this->status->value,
            'plan' => $this->plan,
            'logo_url' => $this->logo_path ? url('/api/public/clinics/'.$this->slug.'/logo').'?v='.substr(hash('xxh3', $this->logo_path), 0, 8) : null,
            'currency' => [
                'code' => $this->currency->code,
                'symbol' => $this->currency->symbol,
                'exponent' => $this->currency->exponent,
            ],
            'settings' => [
                'portal_booking_enabled' => (bool) $this->setting('portal_booking_enabled', true),
                'portal_min_lead_minutes' => (int) $this->setting('portal_min_lead_minutes', 120),
                'portal_cancellation_hours' => (int) $this->setting('portal_cancellation_hours', 12),
                'reminder_hours_before' => (int) $this->setting('reminder_hours_before', 24),
                'weekly_off_days' => array_map('intval', (array) $this->setting('weekly_off_days', [0])),
                /** @var list<array{date: string, name: string}> */
                'holidays' => array_values((array) $this->setting('holidays', [])),
                'attendance_grace_minutes' => (int) $this->setting('attendance_grace_minutes', 10),
                'attendance_geofence' => (bool) $this->setting('attendance_geofence', false),
                'online_booking' => [
                    'enabled' => (bool) $this->setting('online_booking.enabled', true),
                    'mode' => (string) $this->setting('online_booking.mode', 'request'),
                    'min_lead_minutes' => (int) $this->setting('online_booking.min_lead_minutes', 120),
                    'max_days_ahead' => (int) $this->setting('online_booking.max_days_ahead', 30),
                    'allow_practitioner_choice' => (bool) $this->setting('online_booking.allow_practitioner_choice', true),
                    'intro' => $this->setting('online_booking.intro'),
                ],
                'invoice' => [
                    'terms' => $this->setting('invoice.terms'),
                    'footer_note' => $this->setting('invoice.footer_note'),
                    'bank_details' => $this->setting('invoice.bank_details'),
                    'upi_id' => $this->setting('invoice.upi_id'),
                    'signatory' => $this->setting('invoice.signatory'),
                    'accent_color' => $this->setting('invoice.accent_color'),
                ],
                'payment_reminders' => [
                    'enabled' => (bool) $this->setting('payment_reminders.enabled', false),
                    'channel' => (string) $this->setting('payment_reminders.channel', 'email'),
                    'days_after_due' => array_map('intval', (array) $this->setting('payment_reminders.days_after_due', [1, 7, 14])),
                    'include_payment_link' => (bool) $this->setting('payment_reminders.include_payment_link', false),
                ],
            ],
            // Razorpay connected and the plan includes payment links (the API refuses links without it).
            'online_payments_enabled' => app(RazorpayGateway::class)->isConfigured($this->resource)
                && app(SubscriptionService::class)->entitlements($this->resource)->allows('payment_links'),
            'messaging' => [
                'sms' => app(TwilioGateway::class)->isConfigured($this->resource, MessageChannel::Sms),
                'whatsapp' => app(TwilioGateway::class)->isConfigured($this->resource, MessageChannel::WhatsApp),
                'email' => true,
            ],
        ];
    }
}
