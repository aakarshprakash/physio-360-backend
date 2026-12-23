<?php

use App\Auth\TrustedDevice;
use App\Enums\Role;
use App\Models\AuditLog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
    $this->patient = patient($this->tenant, ['email' => 'meera@example.com', 'phone' => '+91 98470 55555']);
    inTenant($this->tenant, fn () => $this->patient->forceFill(['portal_enabled' => true, 'portal_password' => 'Patient123'])->save());
});

function auditEvents(object $t, string $event): Collection
{
    return AuditLog::query()->where('tenant_id', $t->tenant->id)->where('event', $event)->get();
}

// ---- Reads of patient data ----------------------------------------------------

it('logs who viewed a patient record, without any patient data', function () {
    actingAsStaff($this->owner)->getJson("/api/patients/{$this->patient->id}")->assertOk();
    actingAsStaff($this->owner)->getJson("/api/patients/{$this->patient->id}/notes")->assertOk();
    actingAsStaff($this->owner)->getJson("/api/patients/{$this->patient->id}/timeline")->assertOk();
    actingAsStaff($this->owner)->getJson('/api/patients')->assertOk(); // lists are not logged

    $viewed = auditEvents($this, 'viewed');
    expect($viewed)->toHaveCount(3)
        ->and($viewed->pluck('auditable_type')->unique()->all())->toBe(['Patient'])
        ->and($viewed->pluck('auditable_id')->unique()->all())->toBe([$this->patient->id])
        ->and($viewed->pluck('actor_id')->unique()->all())->toBe([$this->owner->id])
        ->and($viewed->pluck('new_values')->filter()->all())->toBe([]);
});

it('logs repeated views of the same screen once per window', function () {
    actingAsStaff($this->owner)->getJson("/api/patients/{$this->patient->id}")->assertOk();
    actingAsStaff($this->owner)->getJson("/api/patients/{$this->patient->id}")->assertOk();
    expect(auditEvents($this, 'viewed'))->toHaveCount(1);

    $this->travel(11)->minutes();
    actingAsStaff($this->owner)->getJson("/api/patients/{$this->patient->id}")->assertOk();
    expect(auditEvents($this, 'viewed'))->toHaveCount(2);
});

it('still serves the record when the audit log cannot be written', function () {
    AuditLog::creating(fn () => throw new RuntimeException('audit store down'));

    actingAsStaff($this->owner)->getJson("/api/patients/{$this->patient->id}")->assertOk()->assertJsonPath('data.id', $this->patient->id);
});

// ---- Failed sign-ins -------------------------------------------------------------

it('records failed staff and patient sign-ins in the clinic log, never the password', function () {
    freshBrowser()->postJson('/api/auth/login', ['email' => strtoupper($this->owner->email), 'password' => 'Wrong-pass-1'])->assertUnprocessable();
    freshBrowser()->postJson('/api/auth/token', ['email' => $this->owner->email, 'password' => 'Wrong-pass-2', 'device_name' => 'Pixel'])->assertUnprocessable();
    freshBrowser()->postJson('/api/patient/auth/login', ['clinic' => $this->tenant->slug, 'login' => 'meera@example.com', 'password' => 'Wrong-pass-3'])->assertUnprocessable();

    $failed = auditEvents($this, 'login_failed');
    expect($failed)->toHaveCount(3)
        ->and($failed->where('auditable_type', 'User')->pluck('new_values.email')->unique()->all())->toBe([strtolower($this->owner->email)])
        ->and($failed->firstWhere('auditable_type', 'Patient')->auditable_id)->toBe($this->patient->id)
        ->and($failed->every(fn ($row) => $row->ip_address === '127.0.0.1'))->toBeTrue()
        ->and(json_encode($failed->toArray()))->not->toContain('Wrong-pass');
});

it('sends failed sign-ins for unknown addresses and console operators to the application log', function () {
    Log::spy();
    freshBrowser()->postJson('/api/auth/login', ['email' => 'nobody@example.test', 'password' => 'Secret123'])->assertUnprocessable();
    freshBrowser()->postJson('/api/platform/auth/login', ['email' => 'ops@sysnac.test', 'password' => 'Secret123'])->assertUnprocessable();

    Log::shouldHaveReceived('warning')->with('Failed sign-in', Mockery::on(fn ($c) => $c['email'] === 'nobody@example.test' && $c['ip'] === '127.0.0.1'))->once();
    Log::shouldHaveReceived('warning')->with('Failed sign-in', Mockery::on(fn ($c) => $c['email'] === 'ops@sysnac.test'))->once();
    expect(AuditLog::query()->where('event', 'login_failed')->count())->toBe(0);
});

// ---- Trusted devices and the per-account limit -------------------------------------

/** Spend an account's hourly sign-in allowance, as an attacker elsewhere would. */
function exhaustAccountLimit(string $identifier): void
{
    foreach (range(1, 100) as $ignored) {
        RateLimiter::hit(md5('login'.'account:'.$identifier), 3600);
    }
}

function withDevice(?string $cookie): TestCase
{
    $t = freshBrowser();
    $t->withCredentials();
    (fn () => $this->unencryptedCookies = [])->call($t);

    return $cookie ? $t->withUnencryptedCookie(TrustedDevice::COOKIE, $cookie) : $t;
}

function deviceCookie(TestResponse $response): string
{
    $cookie = $response->assertOk()->getCookie(TrustedDevice::COOKIE, false);
    expect($cookie->isHttpOnly())->toBeTrue()->and($cookie->isSecure())->toBeTrue()->and($cookie->getSameSite())->toBe('lax');

    return $cookie->getValue();
}

it('lets a staff member\'s own device sign in while their account limit is spent elsewhere', function () {
    $colleague = staff($this->tenant, Role::Receptionist);
    $mine = deviceCookie(freshBrowser()->postJson('/api/auth/login', ['email' => $this->owner->email, 'password' => 'Secret123']));
    $theirs = deviceCookie(freshBrowser()->postJson('/api/auth/login', ['email' => $colleague->email, 'password' => 'Secret123']));
    exhaustAccountLimit(strtolower($this->owner->email));

    $attempt = fn (?string $cookie) => withDevice($cookie)->postJson('/api/auth/login', ['email' => $this->owner->email, 'password' => 'Secret123']);
    $attempt(null)->assertTooManyRequests();
    $attempt($theirs)->assertTooManyRequests(); // a device trusted for someone else does not count
    $attempt('not-a-real-cookie')->assertTooManyRequests();
    $attempt($mine)->assertOk();
});

it('lets a patient\'s own device sign in while their account limit is spent elsewhere', function () {
    $login = fn (?string $cookie = null) => withDevice($cookie)->postJson('/api/patient/auth/login', ['clinic' => $this->tenant->slug, 'login' => '+91 98470 55555', 'password' => 'Patient123']);
    $mine = deviceCookie($login());
    exhaustAccountLimit('9847055555');

    $login()->assertTooManyRequests();
    $login($mine)->assertOk()->assertJsonPath('data.patient.id', $this->patient->id);
});

it('counts every way of writing a phone number against one account limit', function () {
    exhaustAccountLimit('9847055555');

    foreach (['+91 98470 55555', '09847055555', '0009847055555', '919847055555'] as $variant) {
        freshBrowser()->postJson('/api/patient/auth/login', ['clinic' => $this->tenant->slug, 'login' => $variant, 'password' => 'wrong'])->assertTooManyRequests();
    }
});

it('keeps the per account and address limit for trusted devices too', function () {
    $mine = deviceCookie(freshBrowser()->postJson('/api/auth/login', ['email' => $this->owner->email, 'password' => 'Secret123']));
    $statuses = collect(range(1, 5))->map(fn () => withDevice($mine)->postJson('/api/auth/login', ['email' => $this->owner->email, 'password' => 'wrong'])->status());

    expect($statuses->take(4)->unique()->all())->toBe([422])->and($statuses->last())->toBe(429);
});
