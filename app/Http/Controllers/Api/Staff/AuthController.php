<?php

namespace App\Http\Controllers\Api\Staff;

use App\Audit\AuditLogger;
use App\Auth\DummyHash;
use App\Auth\SignupVerification;
use App\Auth\TrustedDevice;
use App\Http\Controllers\Controller;
use App\Http\Resources\BranchResource;
use App\Http\Resources\TenantResource;
use App\Http\Resources\UserResource;
use App\Models\Branch;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Mail\SmtpSettings;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\TenantProvisioner;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * @tags Staff · Auth
 */
class AuthController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly TenantContext $tenants) {}

    /**
     * Sign in (session cookie). Call GET /sanctum/csrf-cookie first.
     *
     * @unauthenticated
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $guard = Auth::guard('web');
        $email = strtolower($credentials['email']);

        // The guard skips hashing for an unknown email (its 200 ms timebox is shorter than a bcrypt check),
        // so hash anyway: the response time must not reveal which accounts exist.
        if (! User::query()->withoutGlobalScope(TenantScope::class)->where('email', $email)->exists()) {
            Hash::check($credentials['password'], DummyHash::value());
            $this->audit->loginFailed(null, $credentials['email']);
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        if (! $guard->attempt(['email' => $email, 'password' => $credentials['password']], $request->boolean('remember'))) {
            $this->audit->loginFailed($guard->getLastAttempted(), $credentials['email']);
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        /** @var User $user */
        $user = $guard->user();
        $tenant = Tenant::query()->find($user->tenant_id);

        if (! $user->is_active || ! $tenant?->isActive()) {
            $guard->logout();
            throw ValidationException::withMessages(['email' => 'This account is not active. Please contact your clinic administrator.']);
        }

        $request->session()->regenerate();
        $request->session()->put('authenticated_at', time());
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        return $this->tenants->run($tenant, function () use ($user, $request) {
            $this->audit->record('login', $user);

            return response()->json(['data' => $this->mePayload($user)])->withCookie(TrustedDevice::cookieFor($request));
        });
    }

    /**
     * Whether new clinics can start a free trial, so the app can hide the sign-up form.
     *
     * @unauthenticated
     */
    public function signupStatus(): JsonResponse
    {
        return response()->json(['data' => ['enabled' => SignupVerification::enabled()]]);
    }

    /**
     * Start a free trial, step one: emails a code to the owner. Send the same form again for a new code.
     * The answer is the same for an address that already has an account. Call GET /sanctum/csrf-cookie first.
     *
     * @unauthenticated
     */
    public function signup(Request $request, SignupVerification $verification): JsonResponse
    {
        abort_unless(SignupVerification::enabled(), 404);
        abort_if(app()->isProduction() && ! SmtpSettings::platformCanSend(), 503, 'Sign-up is not available right now. Please try again later.');

        $data = $request->validate([
            'clinic_name' => ['required', 'string', 'min:3', 'max:120'],
            'city' => ['nullable', 'string', 'max:80'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'phone' => ['required', 'string', 'regex:/^[+0-9 ()-]{7,20}$/'],
            'password' => ['required', 'string', PasswordRule::defaults()],
            'terms' => ['accepted'], // terms of service and privacy policy
            'website' => ['nullable', 'max:0'], // honeypot: real people never fill this hidden field
        ], ['terms.accepted' => 'Please accept the terms of service and privacy policy.']);

        $email = strtolower($data['email']);
        $verification->start($request->session(), ['email' => $email] + $data);

        return response()->json(['data' => ['email' => $email, 'expires_in_minutes' => SignupVerification::MINUTES]], 202);
    }

    /**
     * Start a free trial, step two: the emailed code creates the clinic with its owner and signs them in.
     *
     * @unauthenticated
     */
    public function verifySignup(Request $request, SignupVerification $verification, TenantProvisioner $provisioner): JsonResponse
    {
        abort_unless(SignupVerification::enabled(), 404);
        $code = $request->validate(['code' => ['required', 'string', 'regex:/^[0-9]{6}$/']])['code'];
        $data = $verification->confirm($request->session(), $code);

        $tenant = $provisioner->provision([
            'name' => $data['clinic_name'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'city' => $data['city'] ?? null,
            'plan' => 'trial',
            'terms_accepted_at' => now(),
            'terms_version' => config('privacy.notice_version'),
        ], [
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'],
        ]);

        /** @var User $user */
        $user = $this->tenants->run($tenant, fn () => User::query()->firstOrFail());
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('authenticated_at', time());
        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        return $this->tenants->run($tenant, function () use ($user) {
            $this->audit->record('clinic_signed_up', $user);

            return response()->json(['data' => $this->mePayload($user)], 201);
        });
    }

    /**
     * Mobile app sign-in: returns a bearer token (send as "Authorization: Bearer …").
     *
     * @unauthenticated
     */
    public function token(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:96'],
        ]);

        /** @var User|null $user */
        $user = User::query()->withoutGlobalScope(TenantScope::class)->where('email', strtolower($credentials['email']))->first();

        // Hash even for an unknown email, so the response time does not reveal which accounts exist.
        $valid = $user ? Hash::check($credentials['password'], $user->password) : Hash::check($credentials['password'], DummyHash::value()) && false;
        if (! $valid) {
            $this->audit->loginFailed($user, $credentials['email']);
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        $tenant = Tenant::query()->find($user->tenant_id);
        if (! $user->is_active || ! $tenant?->isActive()) {
            throw ValidationException::withMessages(['email' => 'This account is not active. Please contact your clinic administrator.']);
        }

        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        return $this->tenants->run($tenant, function () use ($user, $credentials, $request) {
            $token = $user->createToken(Str::limit($credentials['device_name'], 90, ''));
            $this->audit->record('login', $user, [], ['channel' => 'mobile', 'device' => $credentials['device_name']]);

            // Apps that keep cookies get the device cookie too; those that do not keep today's limits.
            return response()->json(['token' => $token->plainTextToken, 'data' => $this->mePayload($user)])->withCookie(TrustedDevice::cookieFor($request));
        });
    }

    /** Sign out: revokes the mobile token, or ends the web session. */
    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();

            return response()->json(['message' => 'Signed out.']);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    }

    /** Current user, clinic, accessible branches and effective permissions. */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->mePayload($request->user())]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'locale' => ['sometimes', 'in:en,ar,ml'],
        ]);

        $request->user()->update($data);

        return response()->json(['data' => $this->mePayload($request->user()->fresh())]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password:sanctum'],
            'password' => ['required', 'confirmed', 'different:current_password', PasswordRule::defaults()],
        ]);

        $user = $request->user();
        $current = $user->currentAccessToken();
        $user->setNewPassword($request->input('password'));

        // Sign out every other session and device.
        $user->tokens()->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->getKey()))->delete();
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logoutOtherDevices($request->input('password'));
        }

        return response()->json(['message' => 'Password updated.']);
    }

    /** @unauthenticated */
    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);
        Password::broker('users')->sendResetLink(['email' => strtolower($request->input('email'))]);

        // Same response whether or not the account exists (no enumeration).
        return response()->json(['message' => 'If that address belongs to an account, a reset link has been sent.']);
    }

    /** @unauthenticated */
    public function resetPassword(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $status = Password::broker('users')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                $user->setNewPassword($password);
                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __($status)]);
        }

        return response()->json(['message' => 'Password has been reset. You can sign in now.']);
    }

    private function mePayload(User $user): array
    {
        $user->loadMissing(['roles', 'branches']);
        $tenant = Tenant::query()->with('currency')->findOrFail($user->tenant_id);
        $branchIds = $user->accessibleBranchIds();

        return [
            'user' => new UserResource($user),
            'tenant' => new TenantResource($tenant),
            'branches' => BranchResource::collection(
                Branch::query()->where('is_active', true)->when($branchIds !== null, fn ($q) => $q->whereIn('id', $branchIds))->orderBy('name')->get()
            ),
            'permissions' => $user->getAllPermissions()->pluck('name')->values(),
            'must_change_password' => (bool) $user->must_change_password,
            'subscription' => app(SubscriptionService::class)->status($tenant)->toArray(),
            // What the plan includes, resolved on the server: web and mobile only show it, the API enforces it.
            'entitlements' => app(SubscriptionService::class)->entitlements($tenant)->toArray(),
        ];
    }
}
