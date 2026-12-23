<?php

namespace App\Http\Controllers\Api\Staff;

use App\Enums\BillingCycle;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\Entitlements;
use App\Services\Subscriptions\SubscriptionCheckout;
use App\Services\Subscriptions\SubscriptionService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The clinic's own plan: see where it stands, compare plans, buy add-ons and
 * pay, by bank transfer/UPI or online. Open even when the clinic is read-only,
 * so it can renew.
 *
 * @tags Staff · Settings
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly SubscriptionCheckout $checkout,
        private readonly TenantContext $context,
    ) {}

    public function show(): JsonResponse
    {
        Gate::authorize('settings.manage');
        $tenant = $this->context->require();
        $current = $this->subscriptions->current($tenant);

        $plans = SubscriptionPlan::query()->where('is_active', true)->orderBy('sort_order')->orderBy('price_minor')->get()
            ->map(fn (SubscriptionPlan $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'code' => $p->code,
                'description' => $p->description,
                'currency_code' => $p->currency_code,
                'price_minor' => $p->price_minor,
                'annual_price_minor' => $p->annual_price_minor,
                'pricing' => $p->pricing,
                'billing_cycle' => $p->billing_cycle->value,
                'is_free' => $p->isFree(),
                'is_recommended' => $p->is_recommended,
                'max_branches' => $p->max_branches,
                'max_staff' => $p->max_staff,
                'max_patients' => $p->max_patients,
                'max_appointments_per_month' => $p->max_appointments_per_month,
                'storage_mb' => $p->storage_mb,
                'api_requests_daily' => $p->api_requests_daily,
                'features' => Entitlements::from($p, $p->name, [])->features,
            ]);

        $addons = SubscriptionAddon::query()->where('is_active', true)->orderBy('sort_order')->get()
            ->map(fn (SubscriptionAddon $a) => $a->only(['code', 'name', 'description', 'kind', 'resource', 'feature', 'unit_size', 'unit_label', 'price_minor', 'currency_code']));

        return response()->json(['data' => [
            'status' => $this->subscriptions->status($tenant, $current)->toArray(),
            'usage' => $this->subscriptions->usage($tenant),
            'entitlements' => $this->subscriptions->entitlements($tenant, $current)->toArray(),
            'current' => SubscriptionCheckout::termSummary($current),
            'plans' => $plans,
            'addons' => $addons,
            'tax_percent' => (float) config('physio.billing.tax_percent', 0),
            'orders' => SubscriptionOrder::query()->latest('id')->limit(10)->get()->map(fn ($o) => SubscriptionCheckout::orderPayload($o)),
            'payment' => [
                'online' => $this->checkout->onlineAvailable(),
                'details' => $this->checkout->paymentDetails(),
            ],
        ]]);
    }

    /** Price, dates and an itemised total before paying. */
    public function quote(Request $request): JsonResponse
    {
        Gate::authorize('settings.manage');
        $data = $this->orderData($request);

        $quote = $this->checkout->quote($this->context->require(), $this->planFor($data), $data['seats'] ?? null, true, $this->cycle($data), $data['addons'] ?? [], $data['kind']);

        return response()->json(['data' => [
            'kind' => $quote['kind'],
            'plan_id' => $quote['plan']->id,
            'seats' => $quote['seats'],
            'billing_cycle' => $quote['cycle']->value,
            'lines' => $quote['lines'],
            'subtotal_minor' => $quote['subtotal_minor'],
            'tax_minor' => $quote['tax_minor'],
            'amount_minor' => $quote['amount_minor'],
            'currency_code' => $quote['plan']->currency_code,
            'starts_on' => $quote['starts_on']->toDateString(),
            'ends_on' => $quote['plan']->isFree() ? null : $quote['ends_on']->toDateString(),
            'renewal' => $quote['renewal'],
        ]]);
    }

    public function order(Request $request): JsonResponse
    {
        Gate::authorize('settings.manage');
        $data = $this->orderData($request) + $request->validate([
            'method' => ['required', Rule::in(SubscriptionOrder::METHODS)],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
            // Only back to our own app: the payment page must not redirect clinics to someone else's site.
            'return_url' => ['nullable', 'url:https,http', 'max:500', function ($attribute, $value, $fail) {
                if (strcasecmp((string) parse_url($value, PHP_URL_HOST), (string) parse_url(config('app.frontend_url'), PHP_URL_HOST)) !== 0) {
                    $fail('The return address must be on this app.');
                }
            }],
        ]);

        $order = $this->checkout->place(
            $this->context->require(),
            $request->user(),
            $this->planFor($data),
            $data['seats'] ?? null,
            $data['method'],
            $data['reference'] ?? null,
            $data['note'] ?? null,
            $data['return_url'] ?? null,
            $this->cycle($data),
            $data['addons'] ?? [],
            $data['kind'],
        );

        return response()->json(['data' => SubscriptionCheckout::orderPayload($order)], 201);
    }

    /** Re-check an online payment after returning from the payment page. */
    public function refresh(SubscriptionOrder $order): JsonResponse
    {
        Gate::authorize('settings.manage');

        return response()->json(['data' => SubscriptionCheckout::orderPayload($this->checkout->refresh($order))]);
    }

    public function cancel(SubscriptionOrder $order): JsonResponse
    {
        Gate::authorize('settings.manage');
        // Conditional in the database: a payment confirmed a moment ago must not be overwritten with "cancelled".
        SubscriptionOrder::query()->whereKey($order->id)->where('status', 'pending')->update(['status' => 'cancelled']);

        return response()->json(['data' => SubscriptionCheckout::orderPayload($order->refresh())]);
    }

    /** @return array<string, mixed> */
    private function orderData(Request $request): array
    {
        $data = $request->validate([
            'kind' => ['nullable', Rule::in(['plan', 'addons'])],
            'plan_id' => ['required_unless:kind,addons', 'nullable', 'integer', Rule::exists('subscription_plans', 'id')->where('is_active', true)],
            'seats' => ['nullable', 'integer', 'between:1,5000'],
            'billing_cycle' => ['nullable', Rule::enum(BillingCycle::class)],
            'addons' => ['nullable', 'array'],
            'addons.*' => ['integer', 'between:0,500'],
        ]);
        $data['kind'] ??= 'plan';

        return $data;
    }

    /** The plan being bought; for an add-on top-up, the plan the clinic is already on. */
    private function planFor(array $data): SubscriptionPlan
    {
        $planId = $data['kind'] === 'addons'
            ? $this->subscriptions->current($this->context->require())?->subscription_plan_id
            : $data['plan_id'];

        return SubscriptionPlan::query()->find($planId)
            ?? throw new DomainRuleViolation('Add-ons are bought on a paid plan. Choose a plan first.', 'no_paid_plan');
    }

    private function cycle(array $data): ?BillingCycle
    {
        return isset($data['billing_cycle']) ? BillingCycle::from($data['billing_cycle']) : null;
    }
}
