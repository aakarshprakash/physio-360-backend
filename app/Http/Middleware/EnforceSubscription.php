<?php

namespace App\Http\Middleware;

use App\Services\Subscriptions\SubscriptionService;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a clinic whose subscription has lapsed read-only: everything can still
 * be viewed, printed and exported, but nothing new is saved. Must run after
 * "tenant".
 */
class EnforceSubscription
{
    /** Writes that stay open: leaving, securing the account and asking SYSNAC for a renewal. */
    private const ALWAYS_ALLOWED = [
        'api/auth/logout',
        'api/auth/password',
        'api/auth/profile',
        'api/support/*',
        'api/subscription/*',
        'api/settings/clinic/closure', // leaving must not need a renewal first
        'api/patient/auth/logout',
    ];

    public function __construct(private readonly TenantContext $context, private readonly SubscriptionService $subscriptions) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()
            && ! $request->is(...self::ALWAYS_ALLOWED)
            && $this->subscriptions->status($this->context->require())->isReadOnly()) {
            return response()->json([
                // Patients are not told about the clinic's billing.
                'message' => $request->is('api/patient/*')
                    ? 'Online services for this clinic are unavailable at the moment. Please contact the clinic.'
                    : 'Your clinic\'s subscription has expired, so the account is read-only. Renew it under Settings → Subscription.',
                'code' => 'subscription_expired',
            ], 403);
        }

        return $next($request);
    }
}
