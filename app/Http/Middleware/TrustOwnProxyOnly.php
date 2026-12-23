<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API is also reachable directly, so anyone could send X-Forwarded-For and pick the address that
 * rate limits and audit entries see. Forwarded addresses and hosts count only when our own frontend
 * proxy (functions/_proxy.ts) vouches for them with PROXY_SECRET; without a secret they never count
 * (fail closed). X-Forwarded-Proto stays: the web server in front of PHP sets it too. Must run before
 * TrustProxies.
 */
class TrustOwnProxyOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('app.proxy_secret');

        if ($secret === '' || ! hash_equals($secret, (string) $request->headers->get('X-Proxy-Secret'))) {
            foreach (['X-Forwarded-For', 'X-Forwarded-Host', 'Forwarded'] as $header) {
                $request->headers->remove($header);
            }
        }
        $request->headers->remove('X-Proxy-Secret');

        return $next($request);
    }
}
