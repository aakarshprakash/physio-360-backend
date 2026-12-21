<?php

namespace App\Http\Controllers\Api\Platform;

use App\Audit\AuditLogger;
use App\Enums\BillingCycle;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Services\Subscriptions\Entitlements;
use App\Services\Subscriptions\SubscriptionCheckout;
use App\Services\Subscriptions\SubscriptionService;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * SYSNAC console: the plans on sale, clinic subscriptions and the payments
 * received for them.
 *
 * @tags SYSNAC console
 */
class PlatformSubscriptionController extends Controller
{
    public function __construct(private readonly SubscriptionService $subscriptions, private readonly AuditLogger $audit) {}

    public function plans(): JsonResponse
    {
        $plans = SubscriptionPlan::query()->orderByDesc('is_active')->orderBy('price_minor')->orderBy('name')->get();
        $clinics = $this->subscriptions->currentFor(Tenant::query()->pluck('id')->all())->countBy('subscription_plan_id');

        return response()->json(['data' => $plans->map(fn (SubscriptionPlan $p) => $this->planPayload($p, $clinics[$p->id] ?? 0))]);
    }

    public function storePlan(Request $request): JsonResponse
    {
        $data = $this->planData($request);
        $plan = SubscriptionPlan::query()->create($data + ['code' => $this->uniqueCode($data['name'])]);
        $this->audit->record('subscription_plan_created', $plan, [], $plan->only(['name', 'price_minor', 'billing_cycle']));

        return response()->json(['data' => $this->planPayload($plan, 0)], 201);
    }

    /** Price and limit changes apply to new terms and renewals, not to terms already running. */
    public function updatePlan(Request $request, SubscriptionPlan $plan): JsonResponse
    {
        $plan->fill($this->planData($request, $plan));
        $changed = array_keys($plan->getDirty());
        $old = array_intersect_key($plan->getRawOriginal(), array_flip($changed));
        $new = array_intersect_key($plan->getAttributes(), array_flip($changed));
        $plan->save();
        $this->audit->record('subscription_plan_updated', $plan, $old, $new);

        $clinics = $this->subscriptions->currentFor(Tenant::query()->pluck('id')->all())->where('subscription_plan_id', $plan->id)->count();

        return response()->json(['data' => $this->planPayload($plan, $clinics)]);
    }

    public function addons(): JsonResponse
    {
        return response()->json(['data' => SubscriptionAddon::query()->orderBy('sort_order')->get()->map(fn (SubscriptionAddon $a) => $this->addonPayload($a))]);
    }

    /** Price, unit and availability of an add-on. A price change applies to new purchases and renewals, not terms already running. */
    public function updateAddon(Request $request, SubscriptionAddon $addon): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'unit_label' => ['sometimes', 'string', 'max:60'],
            'unit_size' => ['sometimes', 'integer', 'between:1,100000000'],
            'price_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $addon->fill($data);
        $changed = array_keys($addon->getDirty());
        $old = array_intersect_key($addon->getRawOriginal(), array_flip($changed));
        $new = array_intersect_key($addon->getAttributes(), array_flip($changed));
        $addon->save();
        $this->audit->record('subscription_addon_updated', $addon, $old, $new);

        return response()->json(['data' => $this->addonPayload($addon)]);
    }

    /** A clinic's standing, usage against its limits, term history and payments. */
    public function billing(Tenant $tenant): JsonResponse
    {
        $terms = TenantSubscription::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->latest('id')->get();
        $payments = SubscriptionPayment::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->latest('paid_on')->latest('id')->get();
        $current = $terms->first();

        $renewal = null;
        // A free term never ends, so there is nothing to renew.
        if ($current && $current->price_minor > 0) {
            $plan = SubscriptionPlan::query()->findOrFail($current->subscription_plan_id);
            $start = $this->subscriptions->renewalStart($tenant, $current);
            $renewal = [
                'starts_on' => $start->toDateString(),
                'ends_on' => $current->billing_cycle->periodEnd($start)->toDateString(),
                'price_minor' => $plan->priceFor($current->seats, $current->billing_cycle) + (int) collect($current->addons ?? [])->sum('amount_minor'),
            ];
        }

        return response()->json(['data' => [
            'status' => $this->subscriptions->status($tenant, $current)->toArray(),
            'usage' => $this->subscriptions->usage($tenant),
            'current' => $current ? $this->termPayload($current) : null,
            'renewal' => $renewal,
            'history' => $terms->map(fn (TenantSubscription $t) => $this->termPayload($t)),
            'payments' => $payments->map(fn (SubscriptionPayment $p) => $this->paymentPayload($p)),
            'orders' => SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)
                ->latest('id')->limit(20)->get()->map(fn (SubscriptionOrder $o) => SubscriptionCheckout::orderPayload($o)),
        ]]);
    }

    /** Assign a plan, or change it. Without dates it starts today and runs one billing cycle. */
    public function subscribe(Request $request, Tenant $tenant): JsonResponse
    {
        $today = $this->subscriptions->today($tenant)->toDateString();
        $data = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:subscription_plans,id'],
            'starts_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'seats' => ['nullable', 'integer', 'between:1,5000'],
            'billing_cycle' => ['nullable', Rule::enum(BillingCycle::class)],
            'addons' => ['nullable', 'array'],
            'addons.*' => ['integer', 'between:0,500'],
        ]);

        $term = $this->subscriptions->assign(
            $tenant,
            SubscriptionPlan::query()->findOrFail($data['plan_id']),
            $this->admin(),
            isset($data['starts_on']) ? CarbonImmutable::parse($data['starts_on']) : null,
            isset($data['ends_on']) ? CarbonImmutable::parse($data['ends_on']) : null,
            $data['seats'] ?? null,
            isset($data['billing_cycle']) ? BillingCycle::from($data['billing_cycle']) : null,
            $data['addons'] ?? [],
        );
        $this->recordTerm('subscription_'.$term->action, $term);

        return response()->json(['data' => $this->termPayload($term)], 201);
    }

    public function renew(Tenant $tenant): JsonResponse
    {
        $term = $this->subscriptions->renew($tenant, $this->admin());
        $this->recordTerm('subscription_renewed', $term);

        return response()->json(['data' => $this->termPayload($term)], 201);
    }

    /** Record money received. It does not change the subscription dates. */
    public function storePayment(Request $request, Tenant $tenant): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->subscriptions->today($tenant)->toDateString()],
            'method' => ['required', Rule::in(SubscriptionPayment::METHODS)],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $term = $this->subscriptions->current($tenant);
        $payment = SubscriptionPayment::query()->create($data + [
            'tenant_id' => $tenant->id,
            'tenant_subscription_id' => $term?->id,
            'currency_code' => $term?->currency_code ?? 'INR',
            'recorded_by' => $this->admin()->id,
        ]);
        $this->audit->record('subscription_payment_recorded', $payment, [], ['amount_minor' => $payment->amount_minor, 'method' => $payment->method]);

        return response()->json(['data' => $this->paymentPayload($payment)], 201);
    }

    /** Mark a payment as entered in error. It stays on record. */
    public function voidPayment(int $payment): JsonResponse
    {
        $payment = SubscriptionPayment::query()->withoutGlobalScope(TenantScope::class)->findOrFail($payment);

        if ($payment->voided_at) {
            throw new DomainRuleViolation('This payment is already voided.', 'already_voided');
        }

        // No tenant context here, so write directly; the model's tenant guard still applies.
        $payment->forceFill(['voided_at' => now()])->save();
        $this->audit->record('subscription_payment_voided', $payment, [], ['amount_minor' => $payment->amount_minor]);

        return response()->json(['data' => $this->paymentPayload($payment)]);
    }

    private function planData(Request $request, ?SubscriptionPlan $plan = null): array
    {
        $required = $plan ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:60', Rule::notIn(['Trial', 'trial', 'TRIAL']), Rule::unique('subscription_plans', 'name')->ignore($plan?->id)],
            'description' => ['nullable', 'string', 'max:255'],
            'price_minor' => [$required, 'integer', 'min:0', 'max:100000000000'],
            'annual_price_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'pricing' => ['sometimes', Rule::in(['flat', 'per_user'])],
            'billing_cycle' => [$required, Rule::enum(BillingCycle::class)],
            'max_branches' => ['nullable', 'integer', 'between:1,500'],
            'max_staff' => ['nullable', 'integer', 'between:1,5000'],
            'max_patients' => ['sometimes', 'nullable', 'integer', 'between:1,10000000'],
            'max_appointments_per_month' => ['sometimes', 'nullable', 'integer', 'between:1,10000000'],
            'storage_mb' => ['sometimes', 'nullable', 'integer', 'between:1,100000000'],
            'api_requests_daily' => ['sometimes', 'nullable', 'integer', 'between:1,100000000'],
            // Leave out for a plan that includes everything (how plans worked before entitlements).
            'features' => ['sometimes', 'nullable', 'array:'.implode(',', array_keys(Entitlements::FEATURES))],
            'features.*' => ['nullable'],
            'sort_order' => ['sometimes', 'integer', 'between:0,1000'],
            'is_recommended' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    /** Stored on the clinic as its plan label, so it never clashes with "trial". */
    private function uniqueCode(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'plan', 28, '');
        $base = $base === 'trial' ? 'plan-trial' : $base;
        $code = $base;
        $i = 2;
        while (SubscriptionPlan::query()->where('code', $code)->exists()) {
            $code = $base.'-'.$i++;
        }

        return $code;
    }

    private function recordTerm(string $event, TenantSubscription $term): void
    {
        $this->audit->record($event, $term, [], [
            'plan' => $term->plan_name,
            'starts_on' => $term->starts_on->toDateString(),
            'ends_on' => $term->ends_on->toDateString(),
        ]);
    }

    private function admin(): PlatformAdmin
    {
        /** @var PlatformAdmin $admin */
        $admin = Auth::guard('platform')->user();

        return $admin;
    }

    private function planPayload(SubscriptionPlan $p, int $clinics): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'code' => $p->code,
            'description' => $p->description,
            'currency_code' => $p->currency_code,
            'price_minor' => $p->price_minor,
            'annual_price_minor' => $p->annual_price_minor,
            'pricing' => $p->pricing,
            'billing_cycle' => $p->billing_cycle->value,
            'max_branches' => $p->max_branches,
            'max_staff' => $p->max_staff,
            'max_patients' => $p->max_patients,
            'max_appointments_per_month' => $p->max_appointments_per_month,
            'storage_mb' => $p->storage_mb,
            'api_requests_daily' => $p->api_requests_daily,
            'features' => $p->features,
            'sort_order' => $p->sort_order,
            'is_recommended' => $p->is_recommended,
            'is_active' => $p->is_active,
            'clinics_count' => $clinics,
        ];
    }

    private function addonPayload(SubscriptionAddon $a): array
    {
        return $a->only(['id', 'code', 'name', 'description', 'kind', 'resource', 'feature', 'unit_size', 'unit_label', 'currency_code', 'price_minor', 'is_active']);
    }

    private function termPayload(TenantSubscription $t): array
    {
        return [
            'id' => $t->id,
            'plan_id' => $t->subscription_plan_id,
            'plan_name' => $t->plan_name,
            'currency_code' => $t->currency_code,
            'price_minor' => $t->price_minor,
            'billing_cycle' => $t->billing_cycle->value,
            'max_branches' => $t->max_branches,
            'max_staff' => $t->max_staff,
            'max_patients' => $t->max_patients,
            'storage_mb' => $t->storage_mb,
            'addons' => $t->addons ?? [],
            'recurring_minor' => $t->recurringMinor(),
            'seats' => $t->seats,
            'starts_on' => $t->starts_on->toDateString(),
            'ends_on' => $t->ends_on->toDateString(),
            'action' => $t->action,
            'created_at' => $t->created_at?->toIso8601ZuluString(),
        ];
    }

    private function paymentPayload(SubscriptionPayment $p): array
    {
        return [
            'id' => $p->id,
            'currency_code' => $p->currency_code,
            'amount_minor' => $p->amount_minor,
            'paid_on' => $p->paid_on->toDateString(),
            'method' => $p->method,
            'reference' => $p->reference,
            'notes' => $p->notes,
            'voided_at' => $p->voided_at?->utc()->toIso8601ZuluString(),
        ];
    }
}
