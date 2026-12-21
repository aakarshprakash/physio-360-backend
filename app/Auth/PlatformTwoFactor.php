<?php

namespace App\Auth;

use App\Audit\AuditLogger;
use App\Exceptions\DomainRuleViolation;
use App\Models\PlatformAdmin;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Mpdf\QrCode\Output\Svg;
use Mpdf\QrCode\QrCode;
use PragmaRX\Google2FA\Google2FA;

/**
 * Second step of the console sign-in: a 6-digit code from an authenticator app.
 * Every operator needs one, because the console controls every clinic. Whoever
 * has none yet sets it up at the next sign-in.
 */
class PlatformTwoFactor
{
    private const SESSION_KEY = 'platform_2fa';

    private const TTL_SECONDS = 600;

    private const MAX_WRONG_CODES = 5;

    private const LOCKOUT_SECONDS = 900;

    public function __construct(private readonly Google2FA $totp, private readonly AuditLogger $audit) {}

    /**
     * The password was right: remember who it was and ask for the code.
     *
     * @return array{two_factor: string, secret?: string, qr?: string}
     */
    public function begin(Session $session, PlatformAdmin $admin): array
    {
        $secret = $admin->two_factor_secret ? null : $this->totp->generateSecretKey(32);
        $session->regenerate();
        $session->put(self::SESSION_KEY, [
            'admin' => $admin->id,
            'at' => now()->getTimestamp(),
            'secret' => $secret ? Crypt::encryptString($secret) : null,
        ]);

        if (! $secret) {
            return ['two_factor' => 'required'];
        }
        $svg = (new Svg)->output(new QrCode($this->totp->getQRCodeUrl('SYSNAC Console', $admin->email, $secret), 'M'), 220);

        return ['two_factor' => 'setup', 'secret' => $secret, 'qr' => 'data:image/svg+xml;base64,'.base64_encode($svg)];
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

        $setUp = false;
        $admin = DB::transaction(function () use ($session, $pending, $code, &$setUp) {
            $admin = PlatformAdmin::query()->lockForUpdate()->find($pending['admin']);
            $setUp = $admin && ! $admin->two_factor_secret && $pending['secret'];
            $secret = $setUp ? Crypt::decryptString($pending['secret']) : $admin?->two_factor_secret;
            if (! $secret) {
                $this->restart($session); // removed, or reset since the password was entered
            }

            $step = $this->totp->verifyKeyNewer($secret, $code, $admin->two_factor_last_step ?? 0);
            if ($step === false) {
                return null;
            }
            $admin->forceFill(['two_factor_secret' => $secret, 'two_factor_last_step' => $step])->save();

            return $admin;
        });

        if (! $admin) {
            $this->audit->record('platform_2fa_failed', PlatformAdmin::query()->find($pending['admin']));
            throw ValidationException::withMessages(['code' => 'That code is not right, or was already used. Enter the one the app shows now.']);
        }

        RateLimiter::clear($limit);
        $session->forget(self::SESSION_KEY);
        if ($setUp) {
            $this->audit->record('platform_2fa_enabled', $admin);
        }

        return $admin;
    }

    /** A lost phone: the operator sets up a new one at the next sign-in. */
    public function reset(PlatformAdmin $admin): void
    {
        $admin->forceFill(['two_factor_secret' => null, 'two_factor_last_step' => null])->save();
        RateLimiter::clear('platform-2fa:'.$admin->id);
        $this->audit->record('platform_2fa_reset', $admin);
    }

    private function restart(Session $session): never
    {
        $session->forget(self::SESSION_KEY);
        throw new DomainRuleViolation('Please enter your email and password again.', 'two_factor_expired');
    }
}
