<?php

namespace App\Http\Middleware;

use App\Services\Subscriptions\SubscriptionService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks a route when the clinic's plan does not include a feature
 * ("feature:patient_portal"). Applies to web, mobile and the patient app
 * alike, because it runs on the API. Must run after "tenant".
 */
class RequireFeature
{
    public function __construct(private readonly TenantContext $context, private readonly SubscriptionService $subscriptions) {}

    /**
     * $option "full": the "basic" level of a feature is not enough ("feature:exercise_library,full").
     * $option "leaving": a read-only clinic, or one waiting to close, is let through anyway, so it can take its data with it.
     */
    public function handle(Request $request, Closure $next, string $feature, ?string $option = null): Response
    {
        $tenant = $this->context->require();
        $entitlements = $this->subscriptions->entitlements($tenant);
        if ($option === 'full' ? $entitlements->level($feature) === 'full' : $entitlements->allows($feature)) {
            return $next($request);
        }
        if ($option === 'leaving' && ($tenant->closure_requested_at !== null || $this->subscriptions->status($tenant)->isReadOnly())) {
            return $next($request);
        }

        return response()->json([
            // Patients are not told about the clinic's billing.
            'message' => $request->is('api/patient/*')
                ? 'This service is not available for this clinic.'
                : 'This feature is not included in your clinic\'s plan. Upgrade or add it under Settings → Subscription.',
            'code' => 'feature_not_in_plan',
            'feature' => $feature,
        ], 403);
    }
}
