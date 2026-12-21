<?php

use App\Models\AuditLog;
use App\Models\PlatformAdmin;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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

it('makes an operator set up an authenticator app at their first sign-in', function () {
    $setup = consolePassword()->assertOk()->assertJsonPath('data.two_factor', 'setup');
    $secret = $setup->json('data.secret');
    expect($setup->json('data.qr'))->toStartWith('data:image/svg+xml;base64,')
        ->and($this->admin->fresh()->two_factor_secret)->toBeNull(); // not saved until a code proves the app works
    $this->getJson('/api/platform/auth/me')->assertUnauthorized();

    consoleCode(authenticatorCode($secret))->assertOk()->assertJsonPath('data.email', 'ops@sysnac.test');
    $this->getJson('/api/platform/auth/me')->assertOk();

    expect($this->admin->fresh()->two_factor_secret)->toBe($secret)
        ->and(DB::table('platform_admins')->where('id', $this->admin->id)->value('two_factor_secret'))->not->toContain($secret)
        ->and(AuditLog::query()->pluck('event'))->toContain('platform_2fa_enabled', 'platform_login');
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

it('lets the server administrator reset a lost phone', function () {
    enrolled();
    expect(Artisan::call('platform:reset-2fa', ['email' => 'OPS@sysnac.test']))->toBe(0)
        ->and(Artisan::call('platform:reset-2fa', ['email' => 'nobody@sysnac.test']))->toBe(1);

    consolePassword()->assertOk()->assertJsonPath('data.two_factor', 'setup');
});
