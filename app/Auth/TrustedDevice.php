<?php

namespace App\Auth;

use App\Support\BlindIndex;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * OWASP "device cookie": a browser where someone has signed in before keeps signing in even while
 * an attacker elsewhere burns through that account's hourly attempt limit. The cookie is encrypted
 * (with APP_KEY, independently of EncryptCookies) and names the one account it was issued for.
 * Requests with it still count against the per account + address limit.
 */
final class TrustedDevice
{
    public const COOKIE = 'physio360_device';

    private const DAYS = 180;

    /**
     * Who a sign-in request is for: "email" or "login" (email or phone). Phones as their last 10 digits, because
     * sign-in matches on those (BlindIndex::phonesMatch): "0 98470…" and "+91 98470…" must share one limit.
     */
    public static function identifier(Request $request): string
    {
        $value = trim((string) ($request->input('login') ?? $request->input('email') ?? ''));

        return str_contains($value, '@') ? BlindIndex::normalizeEmail($value) : substr(BlindIndex::digits($value), -10);
    }

    /** The account a request signs in to: staff by email, patients per clinic; null for the console. */
    public static function accountKey(Request $request): ?string
    {
        $identifier = self::identifier($request);
        if ($identifier === '') {
            return null;
        }

        return match (true) {
            $request->is('api/patient/*') => 'patient:'.strtolower(trim((string) $request->input('clinic'))).':'.$identifier,
            $request->is('api/auth/*') => 'staff:'.$identifier,
            default => null,
        };
    }

    public static function trusts(Request $request): bool
    {
        $key = self::accountKey($request);
        $value = $request->cookies->get(self::COOKIE);
        if ($key === null || ! is_string($value) || $value === '') {
            return false;
        }

        try {
            $payload = json_decode(Crypt::decryptString($value), true);
        } catch (DecryptException) {
            return false;
        }

        return is_array($payload)
            && hash_equals((string) ($payload['k'] ?? ''), hash('sha256', $key))
            && (int) ($payload['exp'] ?? 0) > now()->getTimestamp();
    }

    /** Issued after a successful sign-in; null when the request names no device-trustable account. */
    public static function cookieFor(Request $request): ?Cookie
    {
        $key = self::accountKey($request);
        if ($key === null) {
            return null;
        }
        $value = Crypt::encryptString(json_encode(['k' => hash('sha256', $key), 'exp' => now()->addDays(self::DAYS)->getTimestamp()]));

        return cookie(self::COOKIE, $value, self::DAYS * 24 * 60, '/', config('session.domain'), true, true, false, 'lax');
    }
}
