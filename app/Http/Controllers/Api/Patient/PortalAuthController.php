<?php

namespace App\Http\Controllers\Api\Patient;

use App\Audit\AuditLogger;
use App\Auth\DummyHash;
use App\Auth\TrustedDevice;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Jobs\SendPortalResetCode;
use App\Models\Patient;
use App\Models\Tenant;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\BlindIndex;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Patient identities use their own guard and provider; staff sessions and
 * permissions never apply to them.
 *
 * @tags Patient app · Auth
 */
class PortalAuthController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $tenants) {}

    /** Most accounts one login may try: a family can share a phone number. */
    private const MAX_SHARED_ACCOUNTS = 5;

    private const RESET_MINUTES = 10;

    private const RESET_MAX_TRIES = 5;

    /**
     * Sign in with the email address or mobile number ("login"; "email" still works) and password.
     * When several family members share a number, the password picks the account.
     *
     * @unauthenticated
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'clinic' => ['required', 'string', 'max:64'],
            'login' => ['required_without:email', 'nullable', 'string', 'max:190'],
            'email' => ['required_without:login', 'nullable', 'string', 'max:190'],
            'password' => ['required', 'string'],
        ]);
        $login = (string) ($data['login'] ?? $data['email']);
        $field = isset($data['login']) ? 'login' : 'email';

        $tenant = $this->activeTenant($data['clinic']);
        $this->assertPortalAvailable($tenant, $field);
        $accounts = $this->accountsFor($tenant, $login);
        $candidates = $accounts->filter(fn (Patient $p) => $p->portal_enabled && $p->portal_password);

        // Constant-ish work whether or not the account exists.
        $patient = $candidates->first(fn (Patient $p) => Hash::check($data['password'], $p->portal_password));
        if ($candidates->isEmpty()) {
            Hash::check($data['password'], DummyHash::value());
        }

        if (! $patient) {
            $this->audit->loginFailed($accounts->first(), $login);
            throw ValidationException::withMessages([$field => 'These details do not match an active patient account.']);
        }

        return $this->startSession($request, $tenant, $patient);
    }

    /**
     * Forgot password: sends a 6-digit code (10 minutes, single use) by email, and by SMS / WhatsApp when the
     * clinic has messaging. Always 202, whether or not an account matches.
     *
     * @unauthenticated
     */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['clinic' => ['required', 'string', 'max:64'], 'login' => ['required', 'string', 'max:190']]);

        $tenant = $this->activeTenant($data['clinic']);
        $accounts = $tenant && app(SubscriptionService::class)->entitlements($tenant)->allows('patient_portal')
            ? $this->accountsFor($tenant, $data['login'])->filter(fn (Patient $p) => $p->portal_enabled)->values()
            : collect();

        if ($accounts->isNotEmpty()) {
            $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
            Cache::put($this->resetKey($tenant, $data['login']), [
                'hash' => $this->codeHash($code),
                'tries' => 0,
                'patients' => $accounts->pluck('id')->all(),
                'expires' => now()->addMinutes(self::RESET_MINUTES)->getTimestamp(),
            ], now()->addMinutes(self::RESET_MINUTES));

            $phone = str_contains($data['login'], '@') ? null : $accounts->first()->phone;
            $this->tenants->run($tenant, fn () => SendPortalResetCode::dispatch($accounts->pluck('email')->filter()->unique()->values()->all(), $phone, $code));
        }

        return response()->json(['message' => 'If an account matches, a code is on its way. It expires in '.self::RESET_MINUTES.' minutes.'], 202);
    }

    /**
     * Set a new password with the code from forgot(). When the code is right but several accounts share the
     * number, answers 409 "choose_account" (the code stays valid): send again with "account_id".
     *
     * @unauthenticated
     */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'clinic' => ['required', 'string', 'max:64'],
            'login' => ['required', 'string', 'max:190'],
            'code' => ['required', 'string', 'regex:/^[0-9]{6}$/'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'account_id' => ['nullable', 'integer'],
        ]);

        $tenant = $this->activeTenant($data['clinic']);
        $key = $tenant ? $this->resetKey($tenant, $data['login']) : null;
        $lock = $key ? Cache::lock($key.':lock', 5) : null;
        if (! $key || ! $lock->block(3)) {
            throw new DomainRuleViolation('This code is not right or has expired. Ask for a new one.', 'invalid_code');
        }

        try {
            $entry = Cache::get($key);
            $remaining = (int) ($entry['expires'] ?? 0) - now()->getTimestamp();
            if (! $entry || $remaining <= 0 || $entry['tries'] >= self::RESET_MAX_TRIES) {
                throw new DomainRuleViolation('This code is not right or has expired. Ask for a new one.', 'invalid_code');
            }
            if (! hash_equals($entry['hash'], $this->codeHash($data['code']))) {
                Cache::put($key, ['tries' => $entry['tries'] + 1] + $entry, $remaining);
                throw new DomainRuleViolation('This code is not right or has expired. Ask for a new one.', 'invalid_code');
            }

            $accounts = $this->patientQuery($tenant)->whereIn('id', $entry['patients'])->where('portal_enabled', true)->get();
            if ($accounts->isEmpty()) { // the clinic turned the app off for them since the code was sent
                throw new DomainRuleViolation('This code is not right or has expired. Ask for a new one.', 'invalid_code');
            }
            $patient = count($accounts) === 1 ? $accounts->first() : $accounts->firstWhere('id', $data['account_id'] ?? null);
            if (! $patient) {
                return response()->json([
                    'message' => 'More than one account uses this number. Choose whose password to change.',
                    'code' => 'choose_account',
                    'accounts' => $accounts->map(fn (Patient $p) => ['id' => $p->id, 'first_name' => $p->first_name])->values(),
                ], 409);
            }

            Cache::forget($key);
            $this->tenants->run($tenant, function () use ($patient, $data) {
                $patient->forceFill(['portal_password' => $data['password'], 'portal_invite_token_hash' => null, 'portal_invite_expires_at' => null])->save();
                $this->audit->record('portal_password_reset', $patient);
            });
        } finally {
            $lock->release();
        }

        return response()->json(['message' => 'Your password has been changed. You can sign in now.']);
    }

    /**
     * Set a password using the one-time link from the clinic, then sign in.
     *
     * @unauthenticated
     */
    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'clinic' => ['required', 'string', 'max:64'],
            'token' => ['required', 'string', 'size:48'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $tenant = $this->activeTenant($data['clinic']);
        $this->assertPortalAvailable($tenant);
        $patient = $tenant ? $this->patientQuery($tenant)
            ->where('portal_invite_token_hash', hash('sha256', $data['token']))
            ->where('portal_invite_expires_at', '>', now())
            ->first() : null;

        if (! $patient) {
            throw ValidationException::withMessages(['token' => 'This activation link is invalid or has expired. Ask the clinic for a new one.']);
        }

        $patient->forceFill([
            'portal_password' => $data['password'],
            'portal_enabled' => true,
            'portal_invite_token_hash' => null,
            'portal_invite_expires_at' => null,
        ])->save();

        return $this->startSession($request, $tenant, $patient);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('patient')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    }

    /** Public clinic branding for the login screen. @unauthenticated */
    public function clinic(string $slug): JsonResponse
    {
        $tenant = $this->activeTenant($slug);
        abort_unless($tenant, 404);

        return response()->json(['data' => [
            'name' => $tenant->name, 'slug' => $tenant->slug, 'locale' => $tenant->locale,
            'portal_available' => app(SubscriptionService::class)->entitlements($tenant)->allows('patient_portal'),
        ]]);
    }

    /** The patient app (web and mobile) is part of the Patient Portal entitlement. */
    private function assertPortalAvailable(?Tenant $tenant, string $field = 'email'): void
    {
        if ($tenant && ! app(SubscriptionService::class)->entitlements($tenant)->allows('patient_portal')) {
            throw ValidationException::withMessages([$field => 'Online services for this clinic are unavailable at the moment. Please contact the clinic.']);
        }
    }

    /**
     * Patients of the clinic with this email address or mobile number (exact match after decryption).
     *
     * @return Collection<int, Patient>
     */
    private function accountsFor(?Tenant $tenant, string $login): Collection
    {
        if (! $tenant) {
            return collect();
        }
        if (str_contains($login, '@')) {
            $index = BlindIndex::email($login);

            return $index ? $this->patientQuery($tenant)->where('email_index', $index)->orderBy('id')->limit(self::MAX_SHARED_ACCOUNTS)->get() : collect();
        }
        $index = BlindIndex::phone($login);

        return $index ? $this->patientQuery($tenant)->where('phone_index', $index)->orderBy('id')->limit(self::MAX_SHARED_ACCOUNTS * 2)->get()
            ->filter(fn (Patient $p) => BlindIndex::phonesMatch($p->phone, $login))->take(self::MAX_SHARED_ACCOUNTS)->values() : collect();
    }

    private function resetKey(Tenant $tenant, string $login): string
    {
        $identifier = str_contains($login, '@') ? BlindIndex::normalizeEmail($login) : substr(BlindIndex::digits($login), -10);

        return 'portal-reset:'.$tenant->id.':'.hash('sha256', $identifier);
    }

    private function codeHash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function startSession(Request $request, Tenant $tenant, Patient $patient): JsonResponse
    {
        Auth::guard('patient')->login($patient);
        $request->session()->regenerate();
        $request->session()->put('authenticated_at', time());

        return $this->tenants->run($tenant, function () use ($patient, $request) {
            $patient->forceFill(['portal_last_login_at' => now()])->saveQuietly();
            $this->audit->record('portal_login', $patient);
            $response = response()->json(['data' => PortalController::profile($patient)]);
            $device = TrustedDevice::cookieFor($request); // none after activation, which names no login

            return $device ? $response->withCookie($device) : $response;
        });
    }

    private function activeTenant(string $slug): ?Tenant
    {
        $tenant = Tenant::query()->where('slug', strtolower($slug))->first();

        return $tenant?->isActive() ? $tenant : null;
    }

    private function patientQuery(Tenant $tenant)
    {
        return Patient::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id);
    }
}
