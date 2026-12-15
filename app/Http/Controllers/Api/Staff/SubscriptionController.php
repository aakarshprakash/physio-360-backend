<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlan;
use App\Services\Subscriptions\SubscriptionCheckout;
use App\Services\Subscriptions\SubscriptionService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The clinic's own plan: see where it stands, compare plans and pay, by bank
 * transfer/UPI or online. Open even when the clinic is read-only, so it can renew.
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

        $plans = SubscriptionPlan::query()->where('is_active', true)->orderBy('price_minor')->get()
            ->map(fn (SubscriptionPlan $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'description' => $p->description,
                'currency_code' => $p->currency_code,
                'price_minor' => $p->price_minor,
                'pricing' => $p->pricing,
                'billing_cycle' => $p->billing_cycle->value,
                'max_branches' => $p->max_branches,
                'max_staff' => $p->max_staff,
            ]);

        return response()->json(['data' => [
            'status' => $this->subscriptions->status($tenant, $current)->toArray(),
            'usage' => $this->subscriptions->usage($tenant),
            'current' => SubscriptionCheckout::termSummary($current),
            'plans' => $plans,
            'orders' => SubscriptionOrder::query()->latest('id')->limit(10)->get()->map(fn ($o) => SubscriptionCheckout::orderPayload($o)),
            'payment' => [
                'online' => $this->checkout->onlineAvailable(),
                'details' => $this->checkout->paymentDetails(),
            ],
        ]]);
    }

    /** Price and dates for a plan before paying. */
    public function quote(Request $request): JsonResponse
    {
        Gate::authorize('settings.manage');
        $data = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('subscription_plans', 'id')->where('is_active', true)],
            'seats' => ['nullable', 'integer', 'between:1,5000'],
        ]);

        $quote = $this->checkout->quote($this->context->require(), SubscriptionPlan::query()->findOrFail($data['plan_id']), $data['seats'] ?? null);

        return response()->json(['data' => [
            'plan_id' => $quote['plan']->id,
            'seats' => $quote['seats'],
            'amount_minor' => $quote['amount_minor'],
            'currency_code' => $quote['plan']->currency_code,
            'starts_on' => $quote['starts_on']->toDateString(),
            'ends_on' => $quote['ends_on']->toDateString(),
            'renewal' => $quote['renewal'],
        ]]);
    }

    public function order(Request $request): JsonResponse
    {
        Gate::authorize('settings.manage');
        $data = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('subscription_plans', 'id')->where('is_active', true)],
            'seats' => ['nullable', 'integer', 'between:1,5000'],
            'method' => ['required', Rule::in(SubscriptionOrder::METHODS)],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'],
            'return_url' => ['nullable', 'url:https,http', 'max:500'],
        ]);

        $order = $this->checkout->place(
            $this->context->require(),
            $request->user(),
            SubscriptionPlan::query()->findOrFail($data['plan_id']),
            $data['seats'] ?? null,
            $data['method'],
            $data['reference'] ?? null,
            $data['note'] ?? null,
            $data['return_url'] ?? null,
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
        if ($order->isPending()) {
            $order->forceFill(['status' => 'cancelled'])->save();
        }

        return response()->json(['data' => SubscriptionCheckout::orderPayload($order)]);
    }
}
