<?php

use App\Auth\TrustedDevice;
use App\Exceptions\DomainRuleViolation;
use App\Exceptions\ImmutableRecord;
use App\Http\Middleware\EnforceAbsoluteSessionTimeout;
use App\Http\Middleware\EnforceSubscription;
use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetTenantContext;
use App\Http\Middleware\TrustOwnProxyOnly;
use App\Services\Scheduling\SlotConflict;
use App\Tenancy\MissingTenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\URL;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Cookie-based SPA auth (Sanctum) for requests from SANCTUM_STATEFUL_DOMAINS.
        $middleware->statefulApi();
        // Public booking/enquiry forms are embedded on clinic websites (cross-site iframes
        // cannot rely on our cookies). They are rate-limited, honeypotted and session-less.
        $middleware->validateCsrfTokens(except: ['api/public/*']);
        $middleware->trustProxies(at: '*');
        $middleware->encryptCookies(except: [TrustedDevice::COOKIE]); // encrypted by TrustedDevice itself, also on bearer-token requests
        $middleware->prepend(TrustOwnProxyOnly::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->api(append: [EnforceAbsoluteSessionTimeout::class]);
        $middleware->alias(['tenant' => SetTenantContext::class, 'subscription' => EnforceSubscription::class, 'feature' => RequireFeature::class]);

        // Tenant context must exist before route-model binding resolves scoped models.
        $middleware->prependToPriorityList(SubstituteBindings::class, SetTenantContext::class);

        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(fn (DomainRuleViolation $e) => response()->json([
            'message' => $e->getMessage(),
            'code' => $e->errorCode,
            'context' => (object) $e->context,
        ], 422));

        $exceptions->render(fn (SlotConflict $e) => response()->json([
            'message' => $e->getMessage(),
            'code' => 'slot_conflict',
            'conflicts' => $e->conflicts,
        ], 409));

        $exceptions->render(fn (ImmutableRecord $e) => response()->json([
            'message' => $e->getMessage(),
            'code' => 'immutable_record',
        ], 409));

        $exceptions->render(fn (MissingTenantContext $e) => response()->json([
            'message' => 'Not available.',
            'code' => 'no_tenant',
        ], 403));

        // A bill or receipt link the clinic sent has run out: tell the patient what to do (other bad signatures stay a plain 403).
        $exceptions->render(function (InvalidSignatureException $e, Request $request) {
            if ($request->routeIs('public.invoices.pdf', 'public.receipts.pdf')
                && URL::hasCorrectSignature($request, absolute: false) && ! URL::signatureHasNotExpired($request)) {
                return response()->json(['message' => 'This link has expired. Ask your clinic for a new one.', 'code' => 'link_expired'], 403);
            }

            return null;
        });

        // Database-trigger rejections (SIGNAL SQLSTATE '45000').
        $exceptions->render(function (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '45000') {
                return response()->json(['message' => $e->errorInfo[2] ?? 'This record cannot be changed.', 'code' => 'immutable_record'], 409);
            }

            return null;
        });

        $exceptions->dontReport([DomainRuleViolation::class, SlotConflict::class]);
    })->create();
