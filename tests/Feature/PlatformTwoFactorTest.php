<?php

use App\Auth\DummyHash;
use App\Models\AuditLog;
use App\Models\PlatformAdmin;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    $this->admin = PlatformAdmin::query()->forceCreate(['name' => 'Ops', 'email' => 'ops@sysnac.test', 'password' => 'Secret123']);
});

function consolePassword(string $password = 'Secret123'): TestResponse
{
    return test()->postJson('/api/platform/auth/login', ['email' => 'ops@sysnac.test', 'password' => $password]);
}

function consoleCode(string $code): TestResponse
{
    return test()->postJson('/api/platform/auth/two-factor', ['code' => $code]);
}

/** The code an authenticator app shows now, or $steps × 30 seconds later. */
function authenticatorCode(string $secret, int $steps = 0): string
{
    $app = new Google2FA;

    return $app->oathTotp($secret, $app->getTimestamp() + $steps);
}

function enrolled(): string
{
    $secret = (new Google2FA)->generateSecretKey(32);
    test()->admin->forceFill(['two_factor_secret' => $secret])->save();

    return $secret;
}

it('never hands out an authenticator secret at sign-in', function () {
    $response = consolePassword()->assertUnprocessable()
        ->assertJsonValidationErrors(['email' => 'Two-factor authentication is not set up for this account. Ask an operator to run platform:reset-2fa.']);
    expect($response->json())->not->toHaveKeys(['data', 'data.secret', 'data.qr'])
        ->and($response->getContent())->not->toContain('otpauth');

    consoleCode('123456')->assertUnprocessable()->assertJsonPath('code', 'two_factor_expired'); // nothing pending
    $this->getJson('/api/platform/auth/me')->assertUnauthorized();
});

it('enrols the authenticator app on the server when an operator is created', function () {
    expect(Artisan::call('platform:create-admin', ['email' => 'new@sysnac.test', 'name' => 'New', '--password' => 'Secret123']))->toBe(0);
    preg_match('/secret=([A-Z2-7]+)/', Artisan::output(), $m);
    $secret = $m[1] ?? null;
    $admin = PlatformAdmin::query()->where('email', 'new@sysnac.test')->firstOrFail();

    expect($secret)->not->toBeNull()
        ->and($admin->two_factor_secret)->toBe($secret)
        ->and(DB::table('platform_admins')->where('id', $admin->id)->value('two_factor_secret'))->not->toContain($secret)
        ->and(AuditLog::query()->pluck('event'))->toContain('platform_2fa_enabled');

    $this->postJson('/api/platform/auth/login', ['email' => 'new@sysnac.test', 'password' => 'Secret123'])
        ->assertOk()->assertExactJson(['data' => ['two_factor' => 'required']]);
    consoleCode(authenticatorCode($secret))->assertOk()->assertJsonPath('data.email', 'new@sysnac.test');

    // Resetting the password keeps the enrolled app.
    Artisan::call('platform:create-admin', ['email' => 'new@sysnac.test', 'name' => 'New', '--password' => 'Secret456']);
    expect(Artisan::output())->not->toContain('otpauth')->and($admin->fresh()->two_factor_secret)->toBe($secret);
});

it('does not sign in with the password alone', function () {
    $secret = enrolled();

    consolePassword()->assertOk()->assertExactJson(['data' => ['two_factor' => 'required']]);
    $this->getJson('/api/platform/tenants')->assertUnauthorized();

    consoleCode(authenticatorCode($secret))->assertOk();
    $this->getJson('/api/platform/tenants')->assertOk();
});

it('refuses a code without the password step', function () {
    consoleCode(authenticatorCode(enrolled()))->assertUnprocessable()->assertJsonPath('code', 'two_factor_expired');
});

it('refuses a wrong password before asking for a code', function () {
    enrolled();
    consolePassword('Wrong1234')->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('accepts each code once', function () {
    $secret = enrolled();
    $code = authenticatorCode($secret);
    consolePassword();
    consoleCode($code)->assertOk();

    freshBrowser();
    consolePassword();
    consoleCode($code)->assertUnprocessable()->assertJsonValidationErrors('code');
    consoleCode(authenticatorCode($secret, 1))->assertOk();
});

it('stops guessing after five wrong codes, even with a right one', function () {
    $this->withoutMiddleware(ThrottleRequests::class); // the limit under test is per operator, not per address
    $secret = enrolled();
    consolePassword();
    $wrong = authenticatorCode($secret, 500);
    foreach (range(1, 5) as $ignored) {
        consoleCode($wrong)->assertUnprocessable();
    }

    freshBrowser();
    consolePassword(); // signing in again does not buy more guesses
    consoleCode(authenticatorCode($secret))->assertTooManyRequests();
});

it('expires the password step after ten minutes', function () {
    $secret = enrolled();
    consolePassword();
    $this->travel(11)->minutes();

    consoleCode(authenticatorCode($secret))->assertUnprocessable()->assertJsonPath('code', 'two_factor_expired');
});

it('lets the server administrator replace a lost phone', function () {
    $old = enrolled();
    expect(Artisan::call('platform:reset-2fa', ['email' => 'OPS@sysnac.test']))->toBe(0);
    preg_match('/secret=([A-Z2-7]+)/', Artisan::output(), $m);
    expect(Artisan::call('platform:reset-2fa', ['email' => 'nobody@sysnac.test']))->toBe(1);
    $new = $m[1];
    expect($new)->not->toBe($old)->and($this->admin->fresh()->two_factor_secret)->toBe($new);

    consolePassword()->assertOk()->assertExactJson(['data' => ['two_factor' => 'required']]);
    consoleCode(authenticatorCode($old))->assertUnprocessable()->assertJsonValidationErrors('code');
    consoleCode(authenticatorCode($new))->assertOk();
});

it('checks a password hash even for an unknown operator email, so timing does not reveal accounts', function () {
    $dummy = DummyHash::value();
    Hash::partialMock()->shouldReceive('check')->once()->with('Whatever1', $dummy)->andReturn(false);

    $this->postJson('/api/platform/auth/login', ['email' => 'nobody@sysnac.test', 'password' => 'Whatever1'])->assertUnprocessable()->assertJsonValidationErrors('email');
});
