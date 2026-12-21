<?php

namespace App\Services\Mail;

use App\Exceptions\DomainRuleViolation;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Outgoing mail servers set up in the app: SYSNAC's (console → Email) and, on
 * any plan, a clinic's own (Settings → Email). The password is write-only:
 * stored encrypted and never returned.
 */
class SmtpSettings
{
    public const KEY = 'smtp';

    /** 465 starts encrypted; the others must switch to TLS before signing in. 25 is blocked by most hosts. */
    public const PORTS = [587, 465, 2525];

    /** @return array{host: string, port: int, username: string, password: string, from_address: string, from_name: string}|null */
    public static function forClinic(Tenant $tenant): ?array
    {
        return self::open($tenant->gateway_credentials[self::KEY] ?? null);
    }

    /** @return array{host: string, port: int, username: string, password: string, from_address: string, from_name: string}|null */
    public static function forPlatform(): ?array
    {
        return self::open(PlatformSetting::get(self::KEY) ?: null);
    }

    /** Whether SYSNAC's own email (sign-up codes, support) reaches anyone, or is only written to a log. */
    public static function platformCanSend(): bool
    {
        return self::forPlatform() !== null || ! in_array(config('mail.default'), ['log', 'array'], true);
    }

    /** What a settings page may see. */
    public static function describe(?array $smtp): ?array
    {
        return $smtp ? collect($smtp)->except('password')->all() : null;
    }

    /** Validated settings, keeping the saved password when the form leaves it empty. */
    public static function fromRequest(Request $request, ?array $saved): array
    {
        $data = $request->validate([
            'host' => ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/'],
            'port' => ['required', 'integer', Rule::in(self::PORTS)],
            'username' => ['required', 'string', 'max:190'],
            'password' => ['nullable', 'string', 'max:255'],
            'from_address' => ['required', 'email', 'max:190'],
            'from_name' => ['required', 'string', 'max:120', 'not_regex:/[\r\n]/'],
        ]);

        $sameAccount = $saved && $saved['host'] === $data['host'] && $saved['username'] === $data['username'];
        $data['password'] = $data['password'] ?? ($sameAccount ? $saved['password'] : null);
        if (! $data['password']) {
            throw ValidationException::withMessages(['password' => 'Enter the password for this mail server.']);
        }

        return ['port' => (int) $data['port']] + $data;
    }

    /** @return array The settings, ready to store. */
    public static function seal(array $smtp): array
    {
        return ['password' => Crypt::encryptString($smtp['password'])] + $smtp;
    }

    /**
     * Send a short email now and report what the mail server said if it failed.
     *
     * @param  string|null  $mailer  "platform" for SYSNAC's server; null for the current clinic's
     */
    public static function sendTest(string $to, ?string $mailer = null): void
    {
        try {
            Mail::mailer($mailer)->raw('This is a test email from Physio360. Your email settings work.', fn ($m) => $m->to($to)->subject('Physio360 test email'));
        } catch (TransportExceptionInterface $e) {
            throw new DomainRuleViolation('The test email was not sent. '.Str::limit($e->getMessage(), 300), 'smtp_test_failed');
        }
    }

    private static function open(?array $stored): ?array
    {
        return $stored ? ['password' => Crypt::decryptString($stored['password'])] + $stored : null;
    }
}
