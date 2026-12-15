<?php

namespace App\Services\Subscriptions;

use App\Audit\AuditLogger;
use App\Exceptions\DomainRuleViolation;
use App\Models\PlatformAdmin;
use App\Models\PlatformSetting;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * A clinic paying for its own plan: by bank transfer / UPI, which SYSNAC
 * approves once the money arrives, or online through SYSNAC's Razorpay account,
 * which activates the plan as soon as the payment is confirmed.
 */
class SubscriptionCheckout
{
    private const RAZORPAY = 'https://api.razorpay.com/v1';

    public const PAYMENT_DETAILS = 'payment_details';

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
    ) {}

    public function onlineAvailable(): bool
    {
        return filled(config('services.sysnac_razorpay.key_id')) && filled(config('services.sysnac_razorpay.key_secret'));
    }

    /** Where clinics send a bank transfer or UPI payment; set in the console. */
    public function paymentDetails(): array
    {
        return array_merge([
            'account_name' => null, 'bank_name' => null, 'account_number' => null, 'ifsc' => null,
            'upi_id' => null, 'instructions' => null,
        ], PlatformSetting::get(self::PAYMENT_DETAILS));
    }

    /**
     * What a clinic would get for a plan, and from when: a paid plan bought
     * during the trial starts when the trial ends; renewing the same plan
     * continues from the current end date; a different plan starts today.
     *
     * @return array{plan: SubscriptionPlan, seats: ?int, amount_minor: int, starts_on: CarbonImmutable, ends_on: CarbonImmutable, renewal: bool}
     */
    public function quote(Tenant $tenant, SubscriptionPlan $plan, ?int $seats, bool $checkUsage = true): array
    {
        if ($checkUsage && ! $plan->is_active) {
            throw new DomainRuleViolation('This plan is no longer offered.', 'plan_inactive');
        }

        if ($plan->isPerUser()) {
            $active = $this->subscriptions->usage($tenant)['staff'];
            if (! $seats || $seats < 1) {
                throw new DomainRuleViolation('Choose how many users you need.', 'seats_required');
            }
            if ($checkUsage && $seats < $active) {
                throw new DomainRuleViolation("You have {$active} active staff accounts. Choose at least {$active} users, or deactivate staff first.", 'seats_below_usage', ['active' => $active]);
            }
            if ($plan->max_staff !== null && $seats > $plan->max_staff) {
                throw new DomainRuleViolation("This plan is for up to {$plan->max_staff} users.", 'seats_above_plan');
            }
        } else {
            $seats = null;
            $active = $this->subscriptions->usage($tenant);
            if ($checkUsage && $plan->max_staff !== null && $active['staff'] > $plan->max_staff) {
                throw new DomainRuleViolation("This plan is for up to {$plan->max_staff} users and you have {$active['staff']} active staff accounts.", 'plan_too_small');
            }
        }

        $today = $this->subscriptions->today($tenant);
        $current = $this->subscriptions->current($tenant);
        $renewal = false;

        if ($current && $current->subscription_plan_id === $plan->id && ($current->seats ?? null) === $seats) {
            $startsOn = $this->subscriptions->renewalStart($tenant, $current);
            $renewal = true;
        } elseif (! $current && $tenant->plan === 'trial' && $tenant->trial_ends_at && $tenant->trial_ends_at->toDateString() >= $today->toDateString()) {
            $startsOn = CarbonImmutable::parse($tenant->trial_ends_at->toDateString())->addDay();
        } else {
            $startsOn = $today;
        }

        return [
            'plan' => $plan,
            'seats' => $seats,
            'amount_minor' => $plan->priceFor($seats),
            'starts_on' => $startsOn,
            'ends_on' => $plan->billing_cycle->periodEnd($startsOn),
            'renewal' => $renewal,
        ];
    }

    /** Place an order. Any earlier unpaid order is withdrawn: one at a time. */
    public function place(Tenant $tenant, User $user, SubscriptionPlan $plan, ?int $seats, string $method, ?string $reference, ?string $note, ?string $returnUrl = null): SubscriptionOrder
    {
        $quote = $this->quote($tenant, $plan, $seats);

        if ($method === 'online' && ! $this->onlineAvailable()) {
            throw new DomainRuleViolation('Online payment is not available yet. Pay by bank transfer or UPI.', 'gateway_not_configured');
        }
        if ($method === 'manual' && blank($reference)) {
            throw new DomainRuleViolation('Enter the UTR or transaction reference of your payment.', 'reference_required');
        }

        $order = DB::transaction(function () use ($tenant, $user, $plan, $quote, $method, $reference, $note) {
            SubscriptionOrder::query()->where('status', 'pending')->update(['status' => 'cancelled']);

            return SubscriptionOrder::query()->create([
                'tenant_id' => $tenant->id,
                'subscription_plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'seats' => $quote['seats'],
                'currency_code' => $plan->currency_code,
                'amount_minor' => $quote['amount_minor'],
                'billing_cycle' => $plan->billing_cycle,
                'method' => $method,
                'reference' => $method === 'manual' ? trim((string) $reference) : null,
                'note' => $note,
                'placed_by' => $user->id,
            ]);
        });

        if ($method === 'online') {
            $this->createPaymentLink($tenant, $user, $order, $returnUrl);
        }

        $this->audit->record('subscription_order_placed', $order, [], ['plan' => $order->plan_name, 'seats' => $order->seats, 'amount_minor' => $order->amount_minor, 'method' => $method]);

        return $order;
    }

    /** SYSNAC confirms the money arrived (or the gateway did): start the plan and record the payment. */
    public function approve(SubscriptionOrder $order, ?PlatformAdmin $by, ?string $gatewayPaymentId = null): SubscriptionOrder
    {
        $tenant = Tenant::query()->findOrFail($order->tenant_id);

        return $this->context->run($tenant, function () use ($order, $by, $tenant, $gatewayPaymentId) {
            return DB::transaction(function () use ($order, $by, $tenant, $gatewayPaymentId) {
                /** @var SubscriptionOrder $order */
                $order = SubscriptionOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                if ($order->status === 'paid') {
                    return $order; // a webhook and a status check can race
                }
                if (! in_array($order->status, ['pending', 'cancelled'], true) || ($order->status === 'cancelled' && ! $gatewayPaymentId)) {
                    throw new DomainRuleViolation('This order is no longer waiting for payment.', 'order_closed');
                }

                $plan = SubscriptionPlan::query()->findOrFail($order->subscription_plan_id);
                // Paid for already: honour the order even if usage or the plan changed meanwhile.
                $quote = $this->quote($tenant, $plan, $order->seats, checkUsage: false);
                $term = $quote['renewal']
                    ? $this->subscriptions->renew($tenant, $by, $order->seats)
                    : $this->subscriptions->assign($tenant, $plan, $by, $quote['starts_on'], $quote['ends_on'], $order->seats);

                $payment = SubscriptionPayment::query()->create([
                    'tenant_id' => $tenant->id,
                    'tenant_subscription_id' => $term->id,
                    'currency_code' => $order->currency_code,
                    'amount_minor' => $order->amount_minor,
                    'paid_on' => $this->subscriptions->today($tenant)->toDateString(),
                    'method' => $order->method === 'online' ? 'online' : 'bank_transfer',
                    'reference' => $gatewayPaymentId ?? $order->reference,
                    'notes' => 'Order #'.$order->id,
                    'recorded_by' => $by?->id,
                ]);

                $order->forceFill([
                    'status' => 'paid',
                    'gateway_payment_id' => $gatewayPaymentId ?? $order->gateway_payment_id,
                    'reviewed_by' => $by?->id,
                    'reviewed_at' => now(),
                    'tenant_subscription_id' => $term->id,
                    'subscription_payment_id' => $payment->id,
                ])->save();

                $this->audit->record('subscription_order_approved', $order, [], ['plan' => $order->plan_name, 'amount_minor' => $order->amount_minor, 'ends_on' => $term->ends_on->toDateString()]);

                return $order;
            });
        });
    }

    public function reject(SubscriptionOrder $order, PlatformAdmin $by, string $reason): SubscriptionOrder
    {
        $tenant = Tenant::query()->findOrFail($order->tenant_id);

        return $this->context->run($tenant, function () use ($order, $by, $reason) {
            if (! $order->isPending()) {
                throw new DomainRuleViolation('This order is no longer waiting for payment.', 'order_closed');
            }
            $order->forceFill(['status' => 'rejected', 'reviewed_by' => $by->id, 'reviewed_at' => now(), 'review_note' => $reason])->save();
            $this->audit->record('subscription_order_rejected', $order, [], ['reason' => $reason]);

            return $order;
        });
    }

    /** Ask Razorpay whether an online order has been paid (when the clinic returns from checkout). */
    public function refresh(SubscriptionOrder $order): SubscriptionOrder
    {
        if (! $order->isPending() || $order->method !== 'online' || ! $order->gateway_link_id || ! $this->onlineAvailable()) {
            return $order;
        }

        $response = $this->razorpay()->get(self::RAZORPAY.'/payment_links/'.$order->gateway_link_id);
        if ($response->successful() && $response->json('status') === 'paid') {
            $paymentId = collect($response->json('payments') ?? [])->firstWhere('status', 'captured')['payment_id'] ?? null;

            return $this->approve($order, null, $paymentId ?? 'link:'.$order->gateway_link_id);
        }

        return $order;
    }

    /** Razorpay webhook (payment_link.paid) for SYSNAC's own account. */
    public function handleWebhook(string $payload, ?string $signature): bool
    {
        $secret = (string) config('services.sysnac_razorpay.webhook_secret');
        if ($secret === '' || ! $signature || ! hash_equals(hash_hmac('sha256', $payload, $secret), $signature)) {
            return false;
        }

        $event = json_decode($payload, true) ?: [];
        if (($event['event'] ?? null) !== 'payment_link.paid') {
            return true;
        }

        $linkId = $event['payload']['payment_link']['entity']['id'] ?? null;
        $payment = $event['payload']['payment']['entity'] ?? [];
        $order = $linkId ? SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->where('gateway_link_id', $linkId)->first() : null;

        if ($order && $order->status !== 'paid' && ! empty($payment['id']) && (int) ($payment['amount'] ?? 0) >= $order->amount_minor) {
            $this->approve($order, null, $payment['id']);
        }

        return true;
    }

    private function createPaymentLink(Tenant $tenant, User $user, SubscriptionOrder $order, ?string $returnUrl): void
    {
        $response = $this->razorpay()->post(self::RAZORPAY.'/payment_links', array_filter([
            'amount' => $order->amount_minor,
            'currency' => $order->currency_code,
            'accept_partial' => false,
            'reference_id' => 'SUB-'.$order->id,
            'description' => 'Physio360 '.$order->plan_name.($order->seats ? " ({$order->seats} users)" : '').' - '.$tenant->name,
            'expire_by' => now()->addDays(3)->getTimestamp(),
            'customer' => array_filter(['name' => $user->name, 'email' => $user->email, 'contact' => $tenant->phone]),
            'notify' => ['sms' => false, 'email' => false],
            'callback_url' => $returnUrl,
            'callback_method' => $returnUrl ? 'get' : null,
            'notes' => ['tenant_id' => (string) $tenant->id, 'order_id' => (string) $order->id],
        ], fn ($v) => $v !== null && $v !== []));

        if ($response->failed()) {
            report(new \RuntimeException('SYSNAC Razorpay payment link failed: '.$response->status().' '.$response->body()));
            $order->forceFill(['status' => 'cancelled'])->save();
            throw new DomainRuleViolation('The payment provider is not responding. Please try again, or pay by bank transfer or UPI.', 'gateway_error');
        }

        $order->forceFill(['gateway_link_id' => $response->json('id'), 'gateway_link_url' => $response->json('short_url')])->save();
    }

    private function razorpay()
    {
        return Http::withBasicAuth((string) config('services.sysnac_razorpay.key_id'), (string) config('services.sysnac_razorpay.key_secret'))
            ->acceptJson()->timeout(15)->retry(2, 500, throw: false);
    }

    /** @return array<string, mixed> */
    public static function orderPayload(SubscriptionOrder $o): array
    {
        return [
            'id' => $o->id,
            'plan_id' => $o->subscription_plan_id,
            'plan_name' => $o->plan_name,
            'seats' => $o->seats,
            'currency_code' => $o->currency_code,
            'amount_minor' => $o->amount_minor,
            'billing_cycle' => $o->billing_cycle->value,
            'method' => $o->method,
            'status' => $o->status,
            'reference' => $o->reference,
            'note' => $o->note,
            'payment_url' => $o->isPending() ? $o->gateway_link_url : null,
            'review_note' => $o->review_note,
            'reviewed_at' => $o->reviewed_at?->utc()->toIso8601ZuluString(),
            'created_at' => $o->created_at?->utc()->toIso8601ZuluString(),
        ];
    }

    /** @return array<string, mixed> */
    public static function termSummary(?TenantSubscription $t): ?array
    {
        return $t ? [
            'plan_id' => $t->subscription_plan_id,
            'plan_name' => $t->plan_name,
            'seats' => $t->seats,
            'price_minor' => $t->price_minor,
            'currency_code' => $t->currency_code,
            'billing_cycle' => $t->billing_cycle->value,
            'starts_on' => $t->starts_on->toDateString(),
            'ends_on' => $t->ends_on->toDateString(),
        ] : null;
    }
}
