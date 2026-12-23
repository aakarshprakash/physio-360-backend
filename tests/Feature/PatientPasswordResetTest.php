<?php

use App\Notifications\PortalResetCodeNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner] = clinic();
    $this->mother = patient($this->tenant, ['first_name' => 'Asha', 'email' => 'asha@example.com', 'phone' => '+91 98470 77777']);
    $this->son = patient($this->tenant, ['first_name' => 'Rahul', 'email' => null, 'phone' => '098470 77777']);
    inTenant($this->tenant, function () {
        $this->mother->forceFill(['portal_enabled' => true, 'portal_password' => 'Mother123'])->save();
        $this->son->forceFill(['portal_enabled' => true, 'portal_password' => 'Son12345'])->save();
    });
});

function portalLogin(object $t, string $login, string $password): TestResponse
{
    return freshBrowser()->postJson('/api/patient/auth/login', ['clinic' => $t->tenant->slug, 'login' => $login, 'password' => $password]);
}

/** The code the last reset email carried. */
function sentCode(): string
{
    $code = null;
    Notification::assertSentOnDemand(PortalResetCodeNotification::class, function ($n, $channels, AnonymousNotifiable $to) use (&$code) {
        $code = $n->code;

        return true;
    });

    return $code;
}

it('signs patients in by mobile number, picking the family member by password', function () {
    portalLogin($this, '9847077777', 'Son12345')->assertOk()->assertJsonPath('data.patient.id', $this->son->id);
    portalLogin($this, '+91 98470 77777', 'Mother123')->assertOk()->assertJsonPath('data.patient.id', $this->mother->id);
    portalLogin($this, 'asha@example.com', 'Mother123')->assertOk()->assertJsonPath('data.patient.id', $this->mother->id);
    portalLogin($this, '9847077777', 'Nobody123')->assertUnprocessable()->assertJsonValidationErrors('login');

    // The mobile app still sends "email".
    freshBrowser()->postJson('/api/patient/auth/login', ['clinic' => $this->tenant->slug, 'email' => 'asha@example.com', 'password' => 'Mother123'])->assertOk();
});

it('always answers forgot-password the same way', function () {
    Notification::fake();
    foreach (['asha@example.com', 'ghost@example.com', '9000000000'] as $login) {
        freshBrowser()->postJson('/api/patient/auth/forgot', ['clinic' => $this->tenant->slug, 'login' => $login])
            ->assertStatus(202)->assertJsonPath('message', 'If an account matches, a code is on its way. It expires in 10 minutes.');
    }
    freshBrowser()->postJson('/api/patient/auth/forgot', ['clinic' => 'no-such-clinic', 'login' => 'asha@example.com'])->assertStatus(202);

    Notification::assertSentOnDemandTimes(PortalResetCodeNotification::class, 1);
});

it('resets a password with the emailed code, once', function () {
    Notification::fake();
    freshBrowser()->postJson('/api/patient/auth/forgot', ['clinic' => $this->tenant->slug, 'login' => 'asha@example.com'])->assertStatus(202);
    $code = sentCode();
    $reset = fn (string $code, string $password = 'NewPass123') => freshBrowser()->postJson('/api/patient/auth/reset', [
        'clinic' => $this->tenant->slug, 'login' => 'asha@example.com', 'code' => $code, 'password' => $password, 'password_confirmation' => $password,
    ]);

    $reset($code)->assertOk();
    portalLogin($this, 'asha@example.com', 'NewPass123')->assertOk();
    portalLogin($this, 'asha@example.com', 'Mother123')->assertUnprocessable();
    $reset($code, 'Another123')->assertUnprocessable()->assertJsonPath('code', 'invalid_code'); // single use
});

it('expires reset codes and stops after five wrong tries', function () {
    Notification::fake();
    $forgot = fn () => freshBrowser()->postJson('/api/patient/auth/forgot', ['clinic' => $this->tenant->slug, 'login' => 'asha@example.com'])->assertStatus(202);
    $reset = fn (string $code) => freshBrowser()->postJson('/api/patient/auth/reset', [
        'clinic' => $this->tenant->slug, 'login' => 'asha@example.com', 'code' => $code, 'password' => 'NewPass123', 'password_confirmation' => 'NewPass123',
    ]);

    $forgot();
    $code = sentCode();
    $wrong = $code === '000000' ? '111111' : '000000';
    foreach (range(1, 5) as $ignored) {
        $reset($wrong)->assertUnprocessable()->assertJsonPath('code', 'invalid_code');
    }
    $reset($code)->assertUnprocessable()->assertJsonPath('code', 'invalid_code'); // locked after five

    Notification::fake();
    $forgot();
    $code = sentCode();
    $this->travel(11)->minutes();
    $reset($code)->assertUnprocessable()->assertJsonPath('code', 'invalid_code');
});

it('asks which family member when a shared number is reset', function () {
    Notification::fake();
    freshBrowser()->postJson('/api/patient/auth/forgot', ['clinic' => $this->tenant->slug, 'login' => '98470 77777'])->assertStatus(202);
    $code = sentCode(); // emailed to the family member who has an address
    $body = ['clinic' => $this->tenant->slug, 'login' => '98470 77777', 'code' => $code, 'password' => 'Rahul2026x', 'password_confirmation' => 'Rahul2026x'];

    freshBrowser()->postJson('/api/patient/auth/reset', $body)->assertStatus(409)
        ->assertJsonPath('code', 'choose_account')
        ->assertJsonPath('accounts', [['id' => $this->mother->id, 'first_name' => 'Asha'], ['id' => $this->son->id, 'first_name' => 'Rahul']]);

    freshBrowser()->postJson('/api/patient/auth/reset', $body + ['account_id' => $this->son->id])->assertOk(); // the code was not used up
    portalLogin($this, '9847077777', 'Rahul2026x')->assertOk()->assertJsonPath('data.patient.id', $this->son->id);
    portalLogin($this, '9847077777', 'Mother123')->assertOk()->assertJsonPath('data.patient.id', $this->mother->id);
});
