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

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if ($this->subscriptions->entitlements($this->context->require())->allows($feature)) {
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
