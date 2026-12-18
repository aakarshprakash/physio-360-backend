<?php

use App\Enums\MessageChannel;
use App\Enums\Role;
use App\Exceptions\DomainRuleViolation;
use App\Models\PlatformAdmin;
use App\Models\PlatformSetting;
use App\Models\SubscriptionPlan;
use App\Notifications\PortalInviteNotification;
use App\Services\Mail\SmtpSettings;
use App\Services\Messaging\Messenger;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner] = clinic();
    $this->admin = PlatformAdmin::query()->forceCreate(['name' => 'Ops', 'email' => 'ops@sysnac.test', 'password' => 'Secret123']);
});

/** A public IP address, so that no test needs DNS. Nothing connects to it. */
function smtp(array $overrides = []): array
{
    return array_merge(['host' => '1.1.1.1', 'port' => 587, 'username' => 'mailer', 'password' => 'app-password',
        'from_address' => 'hello@healwell.test', 'from_name' => 'Healwell'], $overrides);
}

/** Deliver "SMTP" mail into memory. */
function captureSmtp(): ArrayTransport
{
    $sent = new ArrayTransport;
    app('mail.manager')->extend('smtp', fn () => $sent);

    return $sent;
}

it('lets a clinic on the Free plan use its own mail server', function () {
    app(SubscriptionService::class)->assign($this->tenant, SubscriptionPlan::query()->where('code', 'free')->firstOrFail(), null);

    actingAsStaff($this->owner)->getJson('/api/settings/email')->assertOk()->assertJsonPath('data.smtp', null);
    $this->putJson('/api/settings/email', smtp())->assertOk()
        ->assertJsonPath('data.smtp.host', '1.1.1.1')
        ->assertJsonMissingPath('data.smtp.password');

    expect(DB::table('tenants')->where('id', $this->tenant->id)->value('gateway_credentials'))->not->toContain('app-password');
});

it('sends clinic email through the clinic\'s server and SYSNAC email through its own', function () {
    PlatformSetting::put(SmtpSettings::KEY, SmtpSettings::seal(smtp(['host' => '8.8.8.8', 'from_address' => 'no-reply@sysnac.test'])));
    actingAsStaff($this->owner)->putJson('/api/settings/email', smtp())->assertOk();

    inTenant($this->tenant->fresh(), function () {
        $clinic = app('mail.manager')->mailer()->getSymfonyTransport();
        expect($clinic)->toBeInstanceOf(EsmtpTransport::class)
            ->and($clinic->getStream()->getHost())->toBe('1.1.1.1')
            ->and($clinic->getUsername())->toBe('mailer')
            ->and($clinic->getPassword())->toBe('app-password')
            ->and($clinic->isTlsRequired())->toBeTrue()
            ->and(app('mail.manager')->mailer('platform')->getSymfonyTransport()->getStream()->getHost())->toBe('8.8.8.8');
    });
    expect(app('mail.manager')->mailer()->getSymfonyTransport()->getStream()->getHost())->toBe('8.8.8.8');
});

it('puts the clinic\'s address on messages to its patients', function () {
    actingAsStaff($this->owner)->putJson('/api/settings/email', smtp())->assertOk();
    $sent = captureSmtp();
    $patient = patient($this->tenant);

    inTenant($this->tenant->fresh(), function () use ($patient) {
        app(Messenger::class)->send(['channel' => MessageChannel::Email, 'body' => 'See you soon', 'patient' => $patient]);
        Notification::route('mail', $patient->email)->notify(new PortalInviteNotification('Healwell', 'https://x.test'));
    });

    expect($sent->messages())->toHaveCount(2)
        ->and($sent->messages()->map(fn ($m) => $m->getOriginalMessage()->getFrom()[0]->toString())->unique()->all())->toBe(['"Healwell" <hello@healwell.test>']);
});

it('refuses mail servers inside our own network', function (string $host) {
    actingAsStaff($this->owner)->putJson('/api/settings/email', smtp(['host' => $host]))->assertUnprocessable()->assertJsonValidationErrors('host');
})->with(['127.0.0.1', 'localhost', '10.0.0.5', '169.254.169.254', '192.168.1.10']);

it('checks the address again when sending, in case the name moved', function () {
    $credentials = ['smtp' => SmtpSettings::seal(smtp(['host' => '127.0.0.1']))];
    $this->tenant->forceFill(['gateway_credentials' => $credentials])->save();

    inTenant($this->tenant->fresh(), fn () => expect(fn () => app('mail.manager')->mailer())->toThrow(DomainRuleViolation::class));
});

it('keeps the saved password only for the same server and user', function () {
    actingAsStaff($this->owner)->putJson('/api/settings/email', smtp())->assertOk();

    $this->putJson('/api/settings/email', smtp(['password' => null, 'from_name' => 'Healwell Physio']))->assertOk()->assertJsonPath('data.smtp.from_name', 'Healwell Physio');
    expect(SmtpSettings::forClinic($this->tenant->fresh())['password'])->toBe('app-password');

    // Otherwise pointing it at another server would hand that server the password.
    $this->putJson('/api/settings/email', smtp(['password' => null, 'host' => '9.9.9.9']))->assertUnprocessable()->assertJsonValidationErrors('password');
});

it('sends a test email to the person asking', function () {
    actingAsStaff($this->owner)->postJson('/api/settings/email/test')->assertUnprocessable()->assertJsonPath('code', 'smtp_not_configured');

    $this->putJson('/api/settings/email', smtp())->assertOk();
    $sent = captureSmtp();
    $this->postJson('/api/settings/email/test')->assertOk()->assertJsonPath('data.sent_to', $this->owner->email);
    expect($sent->messages())->toHaveCount(1);
});

it('says why a test email failed', function () {
    PlatformSetting::put(SmtpSettings::KEY, SmtpSettings::seal(smtp(['host' => '127.0.0.1', 'port' => 2525]))); // nothing listens there

    $this->actingAs($this->admin, 'platform')->postJson('/api/platform/email/test')->assertUnprocessable()
        ->assertJsonPath('code', 'smtp_test_failed')
        ->assertJsonMissing(['password' => 'app-password']);
});

it('goes back to SYSNAC\'s server when a clinic removes its own', function () {
    actingAsStaff($this->owner)->putJson('/api/settings/email', smtp())->assertOk();
    $this->deleteJson('/api/settings/email')->assertOk()->assertJsonPath('data.smtp', null);
    expect(SmtpSettings::forClinic($this->tenant->fresh()))->toBeNull();
});

it('keeps email settings to people who manage the clinic', function () {
    $frontDesk = staff($this->tenant, Role::Receptionist);
    actingAsStaff($frontDesk)->getJson('/api/settings/email')->assertForbidden();
    actingAsStaff($frontDesk)->putJson('/api/settings/email', smtp())->assertForbidden();
    actingAsStaff($frontDesk)->postJson('/api/settings/email/test')->assertForbidden();
});

it('lets SYSNAC set up its mail server in the console and test it', function () {
    $this->getJson('/api/platform/email')->assertUnauthorized();
    $this->actingAs($this->admin, 'platform')->getJson('/api/platform/email')->assertOk()
        ->assertJsonPath('data.smtp', null)->assertJsonPath('data.can_send', false); // .env only writes mail to a log here

    $this->putJson('/api/platform/email', smtp())->assertOk()->assertJsonPath('data.can_send', true)->assertJsonMissingPath('data.smtp.password');
    expect(DB::table('platform_settings')->where('key', SmtpSettings::KEY)->value('value'))->not->toContain('app-password');

    $sent = captureSmtp();
    $this->postJson('/api/platform/email/test')->assertOk()->assertJsonPath('data.sent_to', 'ops@sysnac.test');
    expect($sent->messages())->toHaveCount(1);

    $this->deleteJson('/api/platform/email')->assertOk()->assertJsonPath('data.smtp', null);
});

it('still works with faked mail', function () {
    Mail::fake();
    Mail::raw('hi', fn ($m) => $m->to('a@b.test')->subject('x'));
    Mail::assertNothingQueued();
});
