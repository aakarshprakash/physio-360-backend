<?php

namespace App\Services\Subscriptions;

use App\Audit\AuditLogger;
use App\Enums\BillingCycle;
use App\Exceptions\DomainRuleViolation;
use App\Models\PlatformAdmin;
use App\Models\PlatformSetting;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Services\Payments\UpiGateway;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * A clinic paying for its own plan: by bank transfer / UPI, which SYSNAC
 * approves once the money arrives, or online, which activates the plan as soon
 * as the payment is confirmed. Online goes through SYSNAC's UPI Gateway for INR
 * plans when it is configured, otherwise through SYSNAC's Razorpay account.
 */
class SubscriptionCheckout
{
    private const RAZORPAY = 'https://api.razorpay.com/v1';

    public const PAYMENT_DETAILS = 'payment_details';

    /** Plain names of limited resources, for messages. */
    private const RESOURCE_NAMES = ['staff' => 'active staff accounts', 'branches' => 'active branches', 'patients' => 'active patients', 'storage_mb' => 'MB of documents'];

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly UpiGateway $upi,
    ) {}

    public function onlineAvailable(): bool
    {
        return $this->upi->isConfigured() || $this->razorpayAvailable();
    }

    private function razorpayAvailable(): bool
    {
        return filled(config('services.sysnac_razorpay.key_id')) && filled(config('services.sysnac_razorpay.key_secret'));
    }

    /** The gateway that would take an online payment in this currency, if any. */
    private function onlineGateway(string $currency): ?string
    {
        return match (true) {
            $currency === UpiGateway::CURRENCY && $this->upi->isConfigured() => UpiGateway::NAME,
            $this->razorpayAvailable() => 'razorpay',
            default => null,
        };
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
    public function quote(Tenant $tenant, SubscriptionPlan $plan, ?int $seats, bool $checkUsage = true, ?BillingCycle $cycle = null, array $addons = [], string $kind = 'plan'): array
    {
        if ($kind === 'addons') {
            return $this->quoteAddons($tenant, $addons, $checkUsage);
        }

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
        }

        $cycle ??= $plan->billing_cycle;
        $lines = $this->subscriptions->addonLines($addons, $cycle, $plan);

        // A clinic above the plan's limits (with the add-ons it is buying) must reduce usage or buy the difference first.
        if ($checkUsage && ! $plan->isPerUser()) {
            $over = $this->subscriptions->overLimits($tenant, Entitlements::from($plan, $plan->name, $lines));
            if ($over) {
                $detail = collect($over)->map(fn (array $o) => "{$o['used']} ".self::RESOURCE_NAMES[$o['resource']]." (limit {$o['limit']})")->implode(', ');

                throw new DomainRuleViolation("Your clinic is above this plan's limits: {$detail}. Reduce usage or add what you need first. Nothing is deleted.", 'plan_too_small', ['over' => $over]);
            }
        }

        $today = $this->subscriptions->today($tenant);
        $current = $this->subscriptions->current($tenant);
        $renewal = false;

        if ($current && $current->subscription_plan_id === $plan->id && ($current->seats ?? null) === $seats && $current->billing_cycle === $cycle && $current->price_minor > 0) {
            $startsOn = $this->subscriptions->renewalStart($tenant, $current);
            $renewal = true;
        } else {
            $startsOn = $today;
        }

        $planMinor = $plan->priceFor($seats, $cycle);

        return $this->priced($lines, $planMinor, "{$plan->name} plan ({$cycle->value})") + [
            'kind' => 'plan',
            'plan' => $plan,
            'seats' => $seats,
            'cycle' => $cycle,
            'starts_on' => $startsOn,
            'ends_on' => $plan->isFree() ? CarbonImmutable::parse(SubscriptionService::NO_END) : $cycle->periodEnd($startsOn),
            'renewal' => $renewal,
        ];
    }

    /**
     * Extra add-ons bought part-way through the current term: charged for the
     * days left, with the term's dates unchanged. Removals wait for renewal.
     *
     * @param  array<string, int>  $addons  code => quantity to add
     */
    private function quoteAddons(Tenant $tenant, array $addons, bool $forSale): array
    {
        $term = $this->subscriptions->current($tenant);
        if (! $term || $term->price_minor === 0) {
            throw new DomainRuleViolation('Add-ons are bought on a paid plan. Choose a plan first.', 'no_paid_plan');
        }

        $plan = SubscriptionPlan::query()->findOrFail($term->subscription_plan_id);
        $lines = $this->subscriptions->addonLines($addons, $term->billing_cycle, $plan);
        if (! $lines) {
            throw new DomainRuleViolation('Choose at least one add-on.', 'nothing_to_buy');
        }

        [$remaining, $total] = $this->subscriptions->proration($tenant, $term);
        if ($forSale && $remaining <= 0) {
            throw new DomainRuleViolation('Your plan has ended. Renew it first; add-ons can be chosen in the same order.', 'term_ended');
        }
        $prorated = array_map(fn (array $l) => ['amount_minor' => (int) ceil($l['amount_minor'] * $remaining / $total)] + $l + ['prorated' => "{$remaining}/{$total} days"], $lines);

        return $this->priced($prorated, 0, null) + [
            'kind' => 'addons',
            'plan' => $plan,
            'seats' => $term->seats,
            'cycle' => $term->billing_cycle,
            'starts_on' => $this->subscriptions->today($tenant),
            'ends_on' => $term->ends_on,
            'renewal' => false,
        ];
    }

    /**
     * Itemised total: the plan (when there is one), the add-ons, tax and the amount payable.
     *
     * @param  list<array<string, mixed>>  $addonLines
     * @return array{addons: list<array<string, mixed>>, lines: list<array<string, mixed>>, subtotal_minor: int, tax_minor: int, amount_minor: int}
     */
    private function priced(array $addonLines, int $planMinor, ?string $planLabel): array
    {
        $lines = $planLabel === null ? [] : [['code' => 'plan', 'name' => $planLabel, 'quantity' => 1, 'amount_minor' => $planMinor]];
        foreach ($addonLines as $line) {
            $lines[] = ['code' => $line['code'], 'name' => $line['name'], 'quantity' => $line['quantity'], 'amount_minor' => $line['amount_minor']];
        }

        $subtotal = $planMinor + (int) array_sum(array_column($addonLines, 'amount_minor'));
        $tax = (int) round($subtotal * (float) config('physio.billing.tax_percent', 0) / 100);

        return ['addons' => $addonLines, 'lines' => $lines, 'subtotal_minor' => $subtotal, 'tax_minor' => $tax, 'amount_minor' => $subtotal + $tax];
    }

    /** Place an order. Any earlier unpaid order is withdrawn: one at a time. */
    public function place(Tenant $tenant, User $user, SubscriptionPlan $plan, ?int $seats, string $method, ?string $reference, ?string $note, ?string $returnUrl = null, ?BillingCycle $cycle = null, array $addons = [], string $kind = 'plan'): SubscriptionOrder
    {
        $quote = $this->quote($tenant, $plan, $seats, true, $cycle, $addons, $kind);
        $plan = $quote['plan'];

        // A new order withdraws the pending one. That must not silently drop a transfer the clinic has already made;
        // sending the bank details again (a corrected reference) is fine.
        if (($method !== 'manual' || $quote['amount_minor'] === 0)
            && SubscriptionOrder::query()->where('status', 'pending')->where('method', 'manual')->exists()) {
            throw new DomainRuleViolation('Your bank transfer is still being checked. Wait for it to be approved, or cancel that order first.', 'transfer_under_review');
        }

        // Nothing to pay (the Free plan): it starts straight away.
        if ($quote['amount_minor'] === 0) {
            $order = DB::transaction(function () use ($tenant, $user, $plan, $quote, $note) {
                SubscriptionOrder::query()->where('status', 'pending')->update(['status' => 'cancelled']);

                return SubscriptionOrder::query()->create($this->orderAttributes($tenant, $user, $plan, $quote, 'manual', null, null, $note));
            });

            return $this->approve($order, null);
        }

        $gateway = $method === 'online' ? $this->onlineGateway($plan->currency_code) : null;
        if ($method === 'online' && ! $gateway) {
            throw new DomainRuleViolation('Online payment is not available yet. Pay by bank transfer or UPI.', 'gateway_not_configured');
        }
        if ($method === 'manual' && blank($reference)) {
            throw new DomainRuleViolation('Enter the UTR or transaction reference of your payment.', 'reference_required');
        }

        $order = DB::transaction(function () use ($tenant, $user, $plan, $quote, $method, $gateway, $reference, $note) {
            SubscriptionOrder::query()->where('status', 'pending')->update(['status' => 'cancelled']);

            return SubscriptionOrder::query()->create($this->orderAttributes($tenant, $user, $plan, $quote, $method, $gateway, $method === 'manual' ? trim((string) $reference) : null, $note));
        });

        if ($gateway === UpiGateway::NAME) {
            $this->createUpiOrder($tenant, $user, $order, $returnUrl);
        } elseif ($gateway) {
            $this->createPaymentLink($tenant, $user, $order, $returnUrl);
        }

        $this->audit->record('subscription_order_placed', $order, [], ['plan' => $order->plan_name, 'kind' => $order->kind, 'seats' => $order->seats, 'amount_minor' => $order->amount_minor, 'method' => $method]);

        return $order;
    }

    /** @return array<string, mixed> */
    private function orderAttributes(Tenant $tenant, User $user, SubscriptionPlan $plan, array $quote, string $method, ?string $gateway, ?string $reference, ?string $note): array
    {
        return [
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'kind' => $quote['kind'],
            'plan_name' => $plan->name,
            'seats' => $quote['seats'],
            'addons' => $quote['addons'] ?: null,
            'currency_code' => $plan->currency_code,
            'amount_minor' => $quote['amount_minor'],
            'tax_minor' => $quote['tax_minor'],
            'billing_cycle' => $quote['cycle'],
            'method' => $method,
            'gateway' => $gateway,
            'reference' => $reference,
            'note' => $note,
            'placed_by' => $user->id,
        ];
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
                // A withdrawn order may still be paid late, but never one that already activated a term (a stale cancel must not let a duplicate payment event run twice).
                if (! in_array($order->status, ['pending', 'cancelled'], true)
                    || ($order->status === 'cancelled' && (! $gatewayPaymentId || $order->tenant_subscription_id))) {
                    throw new DomainRuleViolation('This order is no longer waiting for payment.', 'order_closed');
                }

                $plan = SubscriptionPlan::query()->findOrFail($order->subscription_plan_id);
                // Paid for already: honour the order even if usage or the plan changed meanwhile.
                $quantities = collect($order->addons ?? [])->pluck('quantity', 'code')->all();
                $quote = $this->quote($tenant, $plan, $order->seats, checkUsage: false, cycle: $order->billing_cycle, addons: $quantities, kind: $order->kind);
                $term = match (true) {
                    $order->kind === 'addons' => $this->subscriptions->addAddons($tenant, $quantities, $by),
                    $quote['renewal'] => $this->subscriptions->renew($tenant, $by, $order->seats, $quantities),
                    default => $this->subscriptions->assign($tenant, $plan, $by, $quote['starts_on'], $quote['ends_on'], $order->seats, $order->billing_cycle, $quantities),
                };

                // The Free plan costs nothing, so there is no payment to record.
                $payment = $order->amount_minor === 0 ? null : SubscriptionPayment::query()->create([
                    'tenant_id' => $tenant->id,
                    'tenant_subscription_id' => $term->id,
                    'currency_code' => $order->currency_code,
                    'amount_minor' => $order->amount_minor,
                    'paid_on' => $this->subscriptions->today($tenant)->toDateString(),
                    'method' => match (true) {
                        $order->gateway === UpiGateway::NAME => 'upi',
                        $order->method === 'online' => 'online',
                        default => 'bank_transfer',
                    },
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
                    'subscription_payment_id' => $payment?->id,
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

    /** Ask the gateway whether an online order has been paid (when the clinic returns from checkout). */
    public function refresh(SubscriptionOrder $order): SubscriptionOrder
    {
        if (! $order->isPending() || $order->method !== 'online' || ! $order->gateway_link_id) {
            return $order;
        }
        if ($order->gateway === UpiGateway::NAME) {
            $data = $this->upi->isConfigured() ? $this->upi->fetchOrder($order->gateway_link_id) : null;

            return $data ? $this->settleUpi($order, $data) : $order;
        }
        if (! $this->razorpayAvailable()) {
            return $order;
        }

        $response = $this->razorpay()->get(self::RAZORPAY.'/payment_links/'.$order->gateway_link_id);
        if ($response->successful() && $response->json('status') === 'paid') {
            $paymentId = collect($response->json('payments') ?? [])->firstWhere('status', 'captured')['payment_id'] ?? null;

            return $this->activatePaid($order, $paymentId ?? 'link:'.$order->gateway_link_id);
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

        if ($order && $order->status !== 'paid' && ! empty($payment['id'])
            && ($payment['status'] ?? null) === 'captured'
            && strtoupper((string) ($payment['currency'] ?? '')) === $order->currency_code
            && (int) ($payment['amount'] ?? 0) >= $order->amount_minor) {
            $this->activatePaid($order, $payment['id']);
        }

        return true;
    }

    /** UPI Gateway webhook (order.paid). Duplicates and late deliveries are harmless: approve() is idempotent. */
    public function handleUpiWebhook(string $payload, ?string $signature): bool
    {
        if (! $this->upi->verifySignature($payload, $signature)) {
            return false;
        }

        $event = json_decode($payload, true) ?: [];
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];
        $orderId = $data['order_id'] ?? null;

        if (($event['event'] ?? null) === 'order.paid' && is_string($orderId)) {
            $order = SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)
                ->where('gateway', UpiGateway::NAME)->where('gateway_link_id', $orderId)->first();
            if ($order) {
                $this->settleUpi($order, $data);
            }
        }

        return true;
    }

    /** Activate the plan if the gateway says this order was paid in full. */
    private function settleUpi(SubscriptionOrder $order, array $data): SubscriptionOrder
    {
        $paidMinor = $this->upi->paidMinor($data);
        if ($order->status === 'paid' || $paidMinor === null || $paidMinor < $order->amount_minor
            || ($data['client_order_id'] ?? null) !== 'SUB-'.$order->id) {
            return $order;
        }

        return $this->activatePaid($order, (string) ($data['utr'] ?? $order->gateway_link_id));
    }

    private function activatePaid(SubscriptionOrder $order, string $paymentId): SubscriptionOrder
    {
        try {
            return $this->approve($order, null, $paymentId);
        } catch (DomainRuleViolation $e) {
            // Money has arrived but the plan cannot start (plan withdrawn, order closed): tell SYSNAC instead of failing silently.
            report(new \RuntimeException("Payment {$paymentId} received but order #{$order->id} was not activated: {$e->getMessage()}", 0, $e));

            return $order;
        }
    }

    private function createUpiOrder(Tenant $tenant, User $user, SubscriptionOrder $order, ?string $returnUrl): void
    {
        try {
            $created = $this->upi->createOrder(
                $order->amount_minor,
                'SUB-'.$order->id,
                ['name' => $user->name, 'email' => $user->email, 'mobile' => $tenant->phone],
                'Physio360 '.$order->plan_name,
                $returnUrl,
            );
        } catch (\Throwable $e) {
            $order->forceFill(['status' => 'cancelled'])->save();
            throw $e instanceof DomainRuleViolation ? $e : new DomainRuleViolation('The payment provider is not responding. Please try again, or pay by bank transfer or UPI.', 'gateway_error');
        }

        $order->forceFill(['gateway_link_id' => $created['order_id'], 'gateway_link_url' => $created['payment_url']])->save();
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
            'kind' => $o->kind,
            'plan_id' => $o->subscription_plan_id,
            'plan_name' => $o->plan_name,
            'seats' => $o->seats,
            'addons' => collect($o->addons ?? [])->map(fn (array $a) => array_intersect_key($a, array_flip(['code', 'name', 'quantity', 'amount_minor'])))->values()->all(),
            'currency_code' => $o->currency_code,
            'tax_minor' => $o->tax_minor,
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
            'recurring_minor' => $t->recurringMinor(),
            'addons' => collect($t->addons ?? [])->map(fn (array $a) => array_intersect_key($a, array_flip(['code', 'name', 'quantity', 'unit_price_minor', 'amount_minor'])))->values()->all(),
            'currency_code' => $t->currency_code,
            'billing_cycle' => $t->billing_cycle->value,
            'starts_on' => $t->starts_on->toDateString(),
            'ends_on' => $t->price_minor === 0 ? null : $t->ends_on->toDateString(),
        ] : null;
    }
}
