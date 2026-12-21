<?php

namespace App\Auth;

use App\Exceptions\DomainRuleViolation;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Notifications\SignupNotification;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * A new clinic is created only once its owner types the code we emailed. Until
 * then the form waits in the visitor's session. An address that already has an
 * account gets an email saying so, while the page shows the same as always: the
 * form must not tell strangers who our customers are.
 */
class SignupVerification
{
    public const MINUTES = 15;

    public const SETTING = 'signup';

    private const SESSION_KEY = 'signup';

    private const MAX_WRONG_CODES = 5;

    private const EMAILS_PER_HOUR = 5;

    /** The SYSNAC console's switch; SELF_SIGNUP_ENABLED applies until someone uses it. */
    public static function enabled(): bool
    {
        return PlatformSetting::get(self::SETTING)['enabled'] ?? (bool) config('physio.signup.enabled');
    }

    /** @param array{email: string, password: string} $form Validated sign-up form */
    public function start(Session $session, array $form): void
    {
        abort_if(RateLimiter::hit('signup-email:'.$form['email'], 3600) > self::EMAILS_PER_HOUR, 429, 'Too many emails were sent to this address. Try again in an hour.');

        $taken = User::query()->withoutGlobalScopes()->where('email', $form['email'])->exists();
        $code = (string) random_int(100_000, 999_999);

        try {
            Notification::route('mail', $form['email'])->notify(new SignupNotification($taken ? null : $code));
        } catch (TransportExceptionInterface $e) {
            report($e);
            throw new DomainRuleViolation('We could not send the email. Check the address and try again.', 'signup_email_failed');
        }

        $session->put(self::SESSION_KEY, [
            'id' => Str::random(20),
            'at' => now()->getTimestamp(),
            'code' => Hash::make($taken ? Str::random(20) : $code),
            'form' => Crypt::encryptString(json_encode(['password' => Hash::make($form['password'])] + $form, JSON_THROW_ON_ERROR)),
        ]);
    }

    /** @return array The sign-up form, its password already hashed. */
    public function confirm(Session $session, string $code): array
    {
        $pending = $session->get(self::SESSION_KEY);
        $attempts = $pending ? RateLimiter::hit('signup-code:'.$pending['id'], self::MINUTES * 60) : 0; // before the check: parallel guesses count too
        if (! $pending || $attempts > self::MAX_WRONG_CODES || now()->getTimestamp() - $pending['at'] > self::MINUTES * 60) {
            $session->forget(self::SESSION_KEY);
            throw new DomainRuleViolation('This code has expired. Ask for a new one.', 'signup_code_expired');
        }
        if (! Hash::check($code, $pending['code'])) {
            throw ValidationException::withMessages(['code' => 'That code is not right. Check the latest email from us.']);
        }

        $session->forget(self::SESSION_KEY);
        $form = json_decode(Crypt::decryptString($pending['form']), true, flags: JSON_THROW_ON_ERROR);
        if (User::query()->withoutGlobalScopes()->where('email', $form['email'])->exists()) { // confirmed in another tab meanwhile
            throw new DomainRuleViolation('You already have an account. Sign in instead.', 'signup_done');
        }

        return $form;
    }
}
