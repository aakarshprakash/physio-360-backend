<?php

namespace App\Http\Controllers\Api\Staff;

use App\Enums\InvoiceStatus;
use App\Enums\MessageChannel;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Resources\MessageResource;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\Messaging\Messenger;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

/**
 * Send a bill or receipt to the patient by WhatsApp, SMS or email, as a short
 * message with a signed download link that expires after LINK_DAYS.
 * Every plan can prepare a WhatsApp/SMS message to send from the clinic's own
 * phone; delivery by the system (email, Twilio) needs the messaging feature.
 *
 * @tags Staff · Billing
 */
class BillShareController extends Controller
{
    public const LINK_DAYS = 30;

    public function __construct(private readonly Messenger $messenger, private readonly SubscriptionService $subscriptions) {}

    public function invoice(Request $request, Invoice $invoice): JsonResponse
    {
        Gate::authorize('view', $invoice);
        Gate::authorize('messages.send');
        $channel = $this->channel($request);

        if (in_array($invoice->status, [InvoiceStatus::Draft, InvoiceStatus::Void], true)) {
            throw new DomainRuleViolation('Only issued invoices can be sent.', 'not_shareable');
        }

        $invoice->loadMissing(['patient', 'tenant']);
        $tenant = $invoice->tenant;
        $money = fn (int $minor) => Money::format($minor, $invoice->currency_code, $this->numberLocale($tenant));
        $due = $invoice->status === InvoiceStatus::Posted && $invoice->balance_minor > 0
            ? ' Balance due: '.$money($invoice->balance_minor).'.' : '';
        $total = $money($invoice->total_minor);
        $link = $this->link('public.invoices.pdf', $tenant, $invoice->id);

        return $this->send($channel, $invoice, "Your bill {$invoice->number} from {$tenant->name}",
            "Dear {$invoice->patient->first_name}, your bill {$invoice->number} from {$tenant->name} for {$total} is ready.{$due} View or download it here: {$link}",
            $request);
    }

    public function receipt(Request $request, Payment $payment): JsonResponse
    {
        $payment->load(['invoice.patient', 'invoice.tenant']);
        $invoice = $payment->invoice;
        Gate::authorize('view', $invoice);
        Gate::authorize('messages.send');
        $channel = $this->channel($request);

        if ($payment->type === 'refund') {
            throw new DomainRuleViolation('Refunds have no receipt to send.', 'not_shareable');
        }

        $tenant = $invoice->tenant;
        $number = $payment->receipt_number ?? 'RCT-'.$payment->id;
        $amount = Money::format($payment->amount_minor, $invoice->currency_code, $this->numberLocale($tenant));
        $link = $this->link('public.receipts.pdf', $tenant, $payment->id);

        return $this->send($channel, $invoice, "Receipt {$number} from {$tenant->name}",
            "Dear {$invoice->patient->first_name}, thank you for your payment of {$amount} to {$tenant->name}. Receipt {$number}: {$link}",
            $request);
    }

    private function channel(Request $request): MessageChannel
    {
        $request->validate(['channel' => ['required', Rule::enum(MessageChannel::class)]]);

        return MessageChannel::from($request->input('channel'));
    }

    private function send(MessageChannel $channel, Invoice $invoice, string $subject, string $body, Request $request): JsonResponse
    {
        $automated = $this->subscriptions->entitlements($invoice->tenant)->allows('messaging');
        if (! $automated && $channel === MessageChannel::Email) {
            return response()->json([
                'message' => 'This feature is not included in your clinic\'s plan. Upgrade or add it under Settings → Subscription.',
                'code' => 'feature_not_in_plan',
                'feature' => 'messaging',
            ], 403);
        }

        $message = $this->messenger->send([
            'channel' => $channel,
            'purpose' => 'general',
            'patient' => $invoice->patient,
            'invoice_id' => $invoice->id,
            'branch_id' => $invoice->branch_id,
            'subject' => $subject,
            'body' => $body,
            'sent_by' => $request->user()->id,
        ], manualOnly: ! $automated);

        return (new MessageResource($message->load(['patient:id,first_name,last_name,mrn', 'invoice:id,number', 'sender:id,name'])))
            ->response()->setStatusCode(201);
    }

    /** Relative signature, so the link works through the frontend proxy as well as on the API host. */
    private function link(string $route, Tenant $tenant, int $id): string
    {
        $path = URL::temporarySignedRoute($route, now()->addDays(self::LINK_DAYS), ['slug' => $tenant->slug, 'id' => $id], absolute: false);

        return rtrim((string) config('app.frontend_url'), '/').$path;
    }

    private function numberLocale(Tenant $tenant): string
    {
        return $tenant->country_code === 'IN' ? 'en_IN' : 'en';
    }
}
