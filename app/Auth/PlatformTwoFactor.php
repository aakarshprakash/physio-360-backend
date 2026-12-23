<?php

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Exceptions\DomainRuleViolation;
use App\Models\PlatformAdmin;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;

/**
 * Second step of the console sign-in: a 6-digit code from an authenticator app.
 * Every operator needs one, because the console controls every clinic. The secret
 * is only ever issued on the server (platform:create-admin, platform:reset-2fa),
 * never over the API: a stolen password alone must not be enough to enrol a phone.
 */
class PlatformTwoFactor
{
    private const SESSION_KEY = 'platform_2fa';

    private const TTL_SECONDS = 600;

    private const MAX_WRONG_CODES = 5;

    private const LOCKOUT_SECONDS = 900;

    public function __construct(private readonly Google2FA $totp, private readonly AuditLogger $audit) {}

    public const NOT_SET_UP = 'Two-factor authentication is not set up for this account. Ask an operator to run platform:reset-2fa.';

    /**
     * The password was right: remember who it was and ask for the code.
     *
     * @return array{two_factor: 'required'}
     */
    public function begin(Session $session, PlatformAdmin $admin): array
    {
        if (! $admin->two_factor_secret) {
            throw ValidationException::withMessages(['email' => self::NOT_SET_UP]);
        }
        $session->regenerate();
        $session->put(self::SESSION_KEY, ['admin' => $admin->id, 'at' => now()->getTimestamp()]);

        return ['two_factor' => 'required'];
    }

    /**
     * Give an operator a new authenticator secret (stored encrypted), replacing any old one.
     * The caller shows the secret and URI once, on the server console.
     *
     * @return array{secret: string, uri: string}
     */
    public function enroll(PlatformAdmin $admin): array
    {
        $secret = $this->totp->generateSecretKey(32);
        $admin->forceFill(['two_factor_secret' => $secret, 'two_factor_last_step' => null])->save();
        RateLimiter::clear('platform-2fa:'.$admin->id);
        $this->audit->record('platform_2fa_enabled', $admin);

        return ['secret' => $secret, 'uri' => $this->totp->getQRCodeUrl('SYSNAC Console', $admin->email, $secret)];
    }

    /** Check the code and return the operator to sign in. */
    public function verify(Session $session, string $code): PlatformAdmin
    {
        $pending = $session->get(self::SESSION_KEY);
        if (! $pending || now()->getTimestamp() - $pending['at'] > self::TTL_SECONDS) {
            $this->restart($session);
        }

        // Counted before the check, so that parallel requests cannot share a guess.
        $limit = 'platform-2fa:'.$pending['admin'];
        abort_if(RateLimiter::hit($limit, self::LOCKOUT_SECONDS) > self::MAX_WRONG_CODES, 429, 'Too many wrong codes. Try again in 15 minutes.');

        $admin = DB::transaction(function () use ($session, $pending, $code) {
            $admin = PlatformAdmin::query()->lockForUpdate()->find($pending['admin']);
            if (! $admin?->two_factor_secret) {
                $this->restart($session); // removed since the password was entered
            }

            $step = $this->totp->verifyKeyNewer($admin->two_factor_secret, $code, $admin->two_factor_last_step ?? 0);
            if ($step === false) {
                return null;
            }
            $admin->forceFill(['two_factor_last_step' => $step])->save();

            return $admin;
        });

        if (! $admin) {
            $this->audit->record('platform_2fa_failed', PlatformAdmin::query()->find($pending['admin']));
            throw ValidationException::withMessages(['code' => 'That code is not right, or was already used. Enter the one the app shows now.']);
        }

        RateLimiter::clear($limit);
        $session->forget(self::SESSION_KEY);

        return $admin;
    }

    /**
     * A lost phone: the old secret stops working at once and a new one is issued.
     *
     * @return array{secret: string, uri: string}
     */
    public function reset(PlatformAdmin $admin): array
    {
        $this->audit->record('platform_2fa_reset', $admin);

        return $this->enroll($admin);
    }

    private function restart(Session $session): never
    {
        $session->forget(self::SESSION_KEY);
        throw new DomainRuleViolation('Please enter your email and password again.', 'two_factor_expired');
    }
}
