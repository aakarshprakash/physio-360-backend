<?php

use App\Auth\SignupVerification;
use App\Models\PlatformAdmin;
use App\Models\PlatformSetting;
use App\Models\Tenant;
use App\Notifications\SignupNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->withoutMiddleware(ThrottleRequests::class); // the limits under test are per sign-up and per mailbox
    Notification::fake();
});

function startSignup(array $data = []): TestResponse
{
    return test()->postJson('/api/auth/signup', array_merge([
        'clinic_name' => 'Healwell Physio', 'city' => 'Kochi', 'name' => 'Dr. Anu', 'email' => 'Anu@healwell.test',
        'phone' => '+91 98470 12345', 'password' => 'Str0ng-Passw0rd!', 'terms' => true,
    ], $data));
}

/** The code in the last sign-up email, or null when it says "you already have an account". */
function emailedCode(): ?string
{
    return Notification::sent(new AnonymousNotifiable, SignupNotification::class)->last()->code;
}

it('creates the clinic only after the emailed code is entered', function () {
    freshBrowser();
    startSignup()->assertStatus(202)->assertExactJson(['data' => ['email' => 'anu@healwell.test', 'expires_in_minutes' => 15]]);
    expect(Tenant::query()->count())->toBe(0);
    $this->getJson('/api/auth/me')->assertUnauthorized();

    $this->postJson('/api/auth/signup/verify', ['code' => emailedCode()])->assertCreated()->assertJsonPath('data.user.email', 'anu@healwell.test');
    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.tenant.name', 'Healwell Physio');

    freshBrowser()->postJson('/api/auth/login', ['email' => 'anu@healwell.test', 'password' => 'Str0ng-Passw0rd!'])->assertOk();
});

it('answers the same for an email that already has an account, and tells only its owner', function () {
    ['owner' => $owner] = clinic();
    freshBrowser();

    startSignup(['email' => $owner->email])->assertStatus(202)->assertExactJson(['data' => ['email' => strtolower($owner->email), 'expires_in_minutes' => 15]]);
    expect(emailedCode())->toBeNull();

    $this->postJson('/api/auth/signup/verify', ['code' => '123456'])->assertUnprocessable()->assertJsonValidationErrors('code');
    expect(Tenant::query()->count())->toBe(1);
});

it('stops guessing after five wrong codes', function () {
    freshBrowser();
    startSignup();
    $code = emailedCode();
    $wrong = $code === '111111' ? '222222' : '111111';
    foreach (range(1, 5) as $ignored) {
        $this->postJson('/api/auth/signup/verify', ['code' => $wrong])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    $this->postJson('/api/auth/signup/verify', ['code' => $code])->assertUnprocessable()->assertJsonPath('code', 'signup_code_expired');
});

it('replaces the old code when a new one is asked for', function () {
    freshBrowser();
    startSignup();
    $old = emailedCode();
    startSignup();
    $new = emailedCode();

    if ($old !== $new) {
        $this->postJson('/api/auth/signup/verify', ['code' => $old])->assertUnprocessable();
    }
    $this->postJson('/api/auth/signup/verify', ['code' => $new])->assertCreated();
    $this->postJson('/api/auth/signup/verify', ['code' => $new])->assertUnprocessable(); // works once
});

it('expires a code after fifteen minutes', function () {
    freshBrowser();
    startSignup();
    $this->travel(16)->minutes();
    $this->postJson('/api/auth/signup/verify', ['code' => emailedCode()])->assertUnprocessable()->assertJsonPath('code', 'signup_code_expired');
});

it('does not let anyone flood a mailbox with codes', function () {
    foreach (range(1, 5) as $ignored) {
        freshBrowser();
        startSignup()->assertStatus(202);
    }
    startSignup()->assertTooManyRequests();
    startSignup(['email' => 'other@healwell.test'])->assertStatus(202);
});

it('says so when production has no mail server yet', function () {
    freshBrowser();
    $this->withoutMiddleware(); // CSRF checks are off only in the test environment
    $this->app->detectEnvironment(fn () => 'production');

    startSignup()->assertStatus(503);
    Notification::assertNothingSent();
});

it('creates no clinic while SYSNAC has sign-up switched off, even with a code already emailed', function () {
    freshBrowser();
    startSignup()->assertStatus(202);
    $code = emailedCode();
    PlatformSetting::put(SignupVerification::SETTING, ['enabled' => false]);

    $this->getJson('/api/auth/signup')->assertOk()->assertExactJson(['data' => ['enabled' => false]]);
    startSignup()->assertNotFound();
    $this->postJson('/api/auth/signup/verify', ['code' => $code])->assertNotFound();
    expect(Tenant::query()->count())->toBe(0);
});

it('lets only the SYSNAC console switch sign-up off and on', function () {
    $admin = PlatformAdmin::query()->forceCreate(['name' => 'Ops', 'email' => 'ops@sysnac.test', 'password' => 'Secret123']);
    $console = fn () => freshBrowser()->actingAs($admin, 'platform');

    freshBrowser()->putJson('/api/platform/signup', ['enabled' => false])->assertUnauthorized();
    freshBrowser()->getJson('/api/auth/signup')->assertExactJson(['data' => ['enabled' => true]]);
    $console()->putJson('/api/platform/signup', [])->assertUnprocessable()->assertJsonValidationErrors('enabled');

    $console()->putJson('/api/platform/signup', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
    freshBrowser()->getJson('/api/auth/signup')->assertJsonPath('data.enabled', false);

    $console()->putJson('/api/platform/signup', ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
    freshBrowser();
    startSignup()->assertStatus(202);
});
