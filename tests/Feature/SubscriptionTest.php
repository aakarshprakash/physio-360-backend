<?php

use App\Enums\Role;
use App\Models\PlatformAdmin;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\SubscriptionEndingNotification;
use App\Services\Messaging\PaymentReminderService;
use App\Services\Subscriptions\SubscriptionService;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    // Midday in India, so "today" is the same date for the clinic and the server.
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'Asia/Kolkata'));
    $this->admin = PlatformAdmin::query()->forceCreate(['name' => 'Ops', 'email' => 'ops@sysnac.test', 'password' => 'Secret123']);
});

function plan(array $overrides = []): SubscriptionPlan
{
    return SubscriptionPlan::query()->create(array_merge([
        'name' => 'Clinic', 'code' => 'clinic', 'price_minor' => 150_000, 'billing_cycle' => 'monthly',
        'max_branches' => 2, 'max_staff' => 3,
    ], $overrides));
}

/** Put a clinic on a plan whose term ends on the given date. */
function subscribedUntil(Tenant $tenant, string $endsOn, array $planOverrides = []): void
{
    $end = CarbonImmutable::parse($endsOn);
    app(SubscriptionService::class)->assign($tenant, plan($planOverrides), null, $end->subDays(29), $end);
}

function asOperator()
{
    return freshBrowser()->actingAs(test()->admin, 'platform');
}

function staffForm(int $branchId, string $email): array
{
    return ['name' => 'New Person', 'email' => $email, 'role' => Role::Receptionist->value, 'branch_ids' => [$branchId]];
}

it('manages the plans on sale', function () {
    $id = asOperator()->postJson('/api/platform/plans', [
        'name' => 'Multi Branch', 'price_minor' => 499_900, 'billing_cycle' => 'yearly', 'max_branches' => 5,
    ])->assertCreated()->assertJsonPath('data.code', 'multi-branch')->assertJsonPath('data.max_staff', null)->json('data.id');

    asOperator()->putJson("/api/platform/plans/{$id}", ['price_minor' => 599_900, 'is_active' => false])->assertOk()->assertJsonPath('data.price_minor', 599_900);
    asOperator()->getJson('/api/platform/plans')->assertOk()->assertJsonFragment(['id' => $id, 'is_active' => false]);

    asOperator()->postJson('/api/platform/plans', ['name' => 'Trial', 'price_minor' => 0, 'billing_cycle' => 'weekly', 'max_staff' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors(['name', 'billing_cycle', 'max_staff']);
});

it('keeps plan management to console operators', function () {
    ['owner' => $owner] = clinic();

    actingAsStaff($owner)->getJson('/api/platform/plans')->assertUnauthorized();
    actingAsStaff($owner)->postJson('/api/platform/plans', [])->assertUnauthorized();
});

it('assigns a plan and keeps its price and limits when the plan is later edited', function () {
    ['tenant' => $tenant] = clinic();
    $plan = plan();

    asOperator()->postJson("/api/platform/tenants/{$tenant->id}/subscription", ['plan_id' => $plan->id])
        ->assertCreated()->assertJsonPath('data.starts_on', '2026-03-10')->assertJsonPath('data.ends_on', '2026-04-09');

    $plan->update(['price_minor' => 999_900, 'max_staff' => 1]);

    asOperator()->getJson("/api/platform/tenants/{$tenant->id}/billing")->assertOk()
        ->assertJsonPath('data.status.state', 'active')
        ->assertJsonPath('data.current.price_minor', 150_000)
        ->assertJsonPath('data.current.max_staff', 3)
        ->assertJsonPath('data.usage.staff', 1)
        ->assertJsonPath('data.renewal.price_minor', 999_900);

    expect($tenant->refresh()->plan)->toBe('clinic');
});

it('renews from the day after the current term, at the plan\'s present price', function () {
    ['tenant' => $tenant] = clinic();
    subscribedUntil($tenant, '2026-03-20');
    SubscriptionPlan::query()->update(['price_minor' => 180_000]);

    asOperator()->postJson("/api/platform/tenants/{$tenant->id}/subscription/renew")->assertCreated()
        ->assertJsonPath('data.action', 'renewed')
        ->assertJsonPath('data.starts_on', '2026-03-21')
        ->assertJsonPath('data.ends_on', '2026-04-20')
        ->assertJsonPath('data.price_minor', 180_000);
});

it('gives no free days for renewing within grace, and starts today after a lapse', function (string $endedOn, string $startsOn) {
    ['tenant' => $tenant] = clinic();
    subscribedUntil($tenant, $endedOn);

    asOperator()->postJson("/api/platform/tenants/{$tenant->id}/subscription/renew")->assertCreated()->assertJsonPath('data.starts_on', $startsOn);
})->with([
    'last day of grace' => ['2026-03-03', '2026-03-04'],
    'lapsed' => ['2026-03-02', '2026-03-10'],
]);

it('cannot renew a clinic that has no plan', function () {
    ['tenant' => $tenant] = clinic();

    asOperator()->postJson("/api/platform/tenants/{$tenant->id}/subscription/renew")->assertUnprocessable()->assertJsonPath('code', 'no_subscription');
});

it('records payments by hand and can void a wrong one', function () {
    ['tenant' => $tenant] = clinic();
    subscribedUntil($tenant, '2026-04-01');

    $id = asOperator()->postJson("/api/platform/tenants/{$tenant->id}/payments", [
        'amount_minor' => 150_000, 'paid_on' => '2026-03-10', 'method' => 'upi', 'reference' => 'UTR123',
    ])->assertCreated()->json('data.id');

    asOperator()->postJson("/api/platform/tenants/{$tenant->id}/payments", ['amount_minor' => 0, 'paid_on' => '2026-03-11', 'method' => 'barter'])
        ->assertUnprocessable()->assertJsonValidationErrors(['amount_minor', 'paid_on', 'method']);

    asOperator()->postJson("/api/platform/payments/{$id}/void")->assertOk();
    asOperator()->postJson("/api/platform/payments/{$id}/void")->assertUnprocessable()->assertJsonPath('code', 'already_voided');

    expect(SubscriptionPayment::query()->withoutGlobalScope(TenantScope::class)->find($id)->voided_at)->not->toBeNull();
});

it('works out the state from the end date', function (string $endsOn, string $state, bool $readOnly) {
    ['tenant' => $tenant] = clinic();
    subscribedUntil($tenant, $endsOn);

    $status = app(SubscriptionService::class)->status($tenant);

    expect($status->state->value)->toBe($state)->and($status->isReadOnly())->toBe($readOnly);
})->with([
    'well ahead' => ['2026-03-18', 'active', false],
    'ends within a week' => ['2026-03-17', 'expiring', false],
    'ends today' => ['2026-03-10', 'expiring', false],
    'ended yesterday' => ['2026-03-09', 'grace', false],
    'seventh day of grace' => ['2026-03-03', 'grace', false],
    'after grace' => ['2026-03-02', 'expired', true],
]);

it('leaves clinics without a subscription alone', function () {
    ['tenant' => $tenant, 'owner' => $owner, 'branch' => $branch] = clinic();
    $this->travelTo(now()->addYear());

    actingAsStaff($owner)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.subscription.state', 'none');
    actingAsStaff($owner)->postJson('/api/staff', staffForm($branch->id, 'still@example.test'))->assertCreated();
});

it('moves a clinic to the Free plan when its trial ends, keeping its records', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic(['plan' => 'trial']);

    actingAsStaff($owner)->getJson('/api/auth/me')->assertJsonPath('data.subscription.is_trial', true)->assertJsonPath('data.subscription.state', 'active');
    actingAsStaff($owner)->getJson('/api/packages')->assertOk();

    $this->travelTo(now()->addDays((int) config('physio.signup.trial_days') + 8));
    actingAsStaff($owner)->getJson('/api/auth/me')->assertOk()
        ->assertJsonPath('data.subscription.state', 'active')->assertJsonPath('data.subscription.is_trial', false)
        ->assertJsonPath('data.subscription.is_free', true)->assertJsonPath('data.entitlements.features.packages', false);
    // Growth features go, nothing is made read-only or deleted.
    actingAsStaff($owner)->postJson('/api/settings/package-plans', [])->assertForbidden()->assertJsonPath('code', 'feature_not_in_plan');
    actingAsStaff($owner)->getJson('/api/packages')->assertOk();
    actingAsStaff($owner)->getJson('/api/patients')->assertOk();

    // The operator can extend the trial.
    asOperator()->putJson("/api/platform/tenants/{$tenant->id}", ['trial_ends_at' => now()->addDays(10)->toDateString()])->assertOk();
    actingAsStaff($owner)->getJson('/api/auth/me')->assertJsonPath('data.subscription.is_trial', true)->assertJsonPath('data.subscription.state', 'active');
});

it('makes a lapsed clinic read-only but lets it reach SYSNAC and secure accounts', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    $patient = patient($tenant);
    subscribedUntil($tenant, '2026-03-02');

    actingAsStaff($owner)->getJson('/api/patients')->assertOk();
    actingAsStaff($owner)->getJson("/api/patients/{$patient->id}")->assertOk();
    actingAsStaff($owner)->getJson('/api/exports/patients')->assertOk();

    actingAsStaff($owner)->postJson('/api/patients', ['first_name' => 'No'])->assertForbidden()->assertJsonPath('code', 'subscription_expired');
    actingAsStaff($owner)->putJson("/api/patients/{$patient->id}", ['first_name' => 'No'])->assertForbidden();
    actingAsStaff($owner)->deleteJson("/api/patients/{$patient->id}")->assertForbidden();

    actingAsStaff($owner)->postJson('/api/support/tickets', ['subject' => 'Please renew', 'body' => 'We would like to renew.', 'category' => 'billing', 'priority' => 'normal'])->assertCreated();
    actingAsStaff($owner)->putJson('/api/auth/password', [
        'current_password' => 'Secret123', 'password' => 'Another123', 'password_confirmation' => 'Another123',
    ])->assertOk();
    actingAsStaff($owner->refresh())->postJson('/api/auth/logout')->assertOk();
});

it('closes patient and public booking for a lapsed clinic without mentioning billing', function () {
    ['tenant' => $tenant] = clinic();
    $patient = patient($tenant);
    subscribedUntil($tenant, '2026-03-02');

    actingAsPatient($patient)->getJson('/api/patient/appointments')->assertOk();
    actingAsPatient($patient)->postJson('/api/patient/appointments', [])->assertForbidden()
        ->assertJsonPath('message', 'Online services for this clinic are unavailable at the moment. Please contact the clinic.');

    freshBrowser()->getJson("/api/public/clinics/{$tenant->slug}/booking")->assertOk()->assertJsonPath('data.settings.enabled', false);
    freshBrowser()->postJson("/api/public/clinics/{$tenant->slug}/booking", [
        'branch_id' => 1, 'service_id' => 1, 'local_start' => '2026-03-12T10:00', 'name' => 'Visitor', 'phone' => '+91 98765 43210', 'consent' => true,
    ])->assertForbidden();
    freshBrowser()->postJson("/api/public/clinics/{$tenant->slug}/enquiries", ['name' => 'Visitor', 'phone' => '+91 98765 43210', 'consent' => true])->assertForbidden();
});

it('stops branches and staff at the plan limit', function () {
    ['tenant' => $tenant, 'owner' => $owner, 'branch' => $branch] = clinic();
    subscribedUntil($tenant, '2026-04-01', ['max_branches' => 1, 'max_staff' => 2]);

    actingAsStaff($owner)->postJson('/api/staff', staffForm($branch->id, 'second@example.test'))->assertCreated();
    actingAsStaff($owner)->postJson('/api/staff', staffForm($branch->id, 'third@example.test'))
        ->assertUnprocessable()->assertJsonPath('code', 'plan_limit_reached')
        ->assertJsonPath('message', 'Your Clinic plan allows 2 active staff members. Add staff seats or upgrade your plan under Settings → Subscription.');

    actingAsStaff($owner)->postJson('/api/settings/branches', ['name' => 'Second', 'code' => 'SEC'])
        ->assertUnprocessable()->assertJsonPath('code', 'plan_limit_reached');

    // Inactive records don't count, but cannot be switched on past the limit.
    $id = actingAsStaff($owner)->postJson('/api/settings/branches', ['name' => 'Closed', 'code' => 'CLS', 'is_active' => false])->assertCreated()->json('data.id');
    actingAsStaff($owner)->putJson("/api/settings/branches/{$id}", ['is_active' => true])->assertUnprocessable();

    $second = inTenant($tenant, fn () => User::query()->where('email', 'second@example.test')->firstOrFail());
    actingAsStaff($owner)->putJson("/api/staff/{$second->id}", ['is_active' => false])->assertOk();
    actingAsStaff($owner)->postJson('/api/staff', staffForm($branch->id, 'third@example.test'))->assertCreated();
    actingAsStaff($owner)->putJson("/api/staff/{$second->id}", ['is_active' => true])->assertUnprocessable();
});

it('provisions a new clinic straight onto a plan', function () {
    plan();

    asOperator()->postJson('/api/platform/tenants', [
        'name' => 'On A Plan', 'country_code' => 'IN', 'currency_code' => 'INR', 'timezone' => 'Asia/Kolkata', 'plan' => 'clinic',
        'branch_name' => 'Main', 'branch_code' => 'MAIN', 'owner_name' => 'O', 'owner_email' => 'onplan@example.test', 'owner_password' => 'Secret123',
    ])->assertCreated();

    asOperator()->getJson('/api/platform/tenants')->assertOk()
        ->assertJsonPath('data.0.subscription.plan_name', 'Clinic')
        ->assertJsonPath('data.0.subscription.ends_on', '2026-04-09');
    asOperator()->getJson('/api/platform/metrics')->assertOk()->assertJsonPath('data.by_plan.Clinic', 1);
});

it('sends no automatic payment reminders for a lapsed clinic', function () {
    ['tenant' => $tenant] = clinic();
    subscribedUntil($tenant, '2026-03-02');
    $this->mock(PaymentReminderService::class)->shouldNotReceive('sendScheduled');

    $this->artisan('invoices:send-payment-reminders --force')->assertOk();
});

it('lets a clinic that is leaving export its lists even on a plan without exports', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    subscribedUntil($tenant, '2026-04-30', ['features' => ['data_exports' => 'none']]);

    actingAsStaff($owner)->getJson('/api/exports/patients')->assertForbidden()->assertJsonPath('feature', 'data_exports');

    // Waiting to close.
    $tenant->forceFill(['closure_requested_at' => now()])->save();
    actingAsStaff($owner)->getJson('/api/exports/patients')->assertOk();
    actingAsStaff($owner)->getJson('/api/exports/invoices')->assertOk();
    actingAsStaff($owner)->getJson('/api/reports/export')->assertForbidden();

    // Read-only after the term lapsed.
    $tenant->forceFill(['closure_requested_at' => null])->save();
    $this->travelTo(CarbonImmutable::parse('2026-05-20 12:00', 'Asia/Kolkata'));
    actingAsStaff($owner)->getJson('/api/auth/me')->assertJsonPath('data.subscription.state', 'expired');
    actingAsStaff($owner)->getJson('/api/exports/invoices')->assertOk();
});

it('warns the owner and settings managers 3 days and 1 day before a plan ends, once each', function () {
    Notification::fake();
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    $desk = staff($tenant, Role::Receptionist);
    subscribedUntil($tenant, '2026-03-13');

    $this->artisan('subscriptions:notify-ending')->expectsOutputToContain('Warned 1 clinic(s).')->assertSuccessful();
    $this->artisan('subscriptions:notify-ending')->expectsOutputToContain('Warned 0 clinic(s).');
    Notification::assertSentToTimes($owner, SubscriptionEndingNotification::class, 1);
    Notification::assertSentTo($owner, SubscriptionEndingNotification::class, fn ($n) => $n->daysLeft === 3 && ! $n->isTrial && $n->endsOn === '2026-03-13');
    Notification::assertNotSentTo($desk, SubscriptionEndingNotification::class);

    $this->travelTo(CarbonImmutable::parse('2026-03-11 12:00', 'Asia/Kolkata')); // 2 days left: not a warning day
    $this->artisan('subscriptions:notify-ending')->expectsOutputToContain('Warned 0 clinic(s).');
    $this->travelTo(CarbonImmutable::parse('2026-03-12 12:00', 'Asia/Kolkata'));
    $this->artisan('subscriptions:notify-ending')->expectsOutputToContain('Warned 1 clinic(s).');
    Notification::assertSentToTimes($owner, SubscriptionEndingNotification::class, 2);
});

it('stays quiet once the clinic has renewed', function () {
    Notification::fake();
    ['tenant' => $tenant] = clinic();
    subscribedUntil($tenant, '2026-03-13');
    subscribedUntil($tenant, '2026-04-12', ['name' => 'Clinic (renewed)', 'code' => 'clinic-renewed']); // renewed before the warning went out

    $this->artisan('subscriptions:notify-ending')->expectsOutputToContain('Warned 0 clinic(s).');
    Notification::assertNothingSent();
});

it('tells a clinic on trial which features it will lose', function () {
    Notification::fake();
    ['tenant' => $tenant, 'owner' => $owner] = clinic(['plan' => 'trial']);
    $tenant->forceFill(['trial_ends_at' => now()->addDays(3)])->save();

    $features = actingAsStaff($owner)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.subscription.is_trial', true)
        ->json('data.subscription.expiring_features');
    expect($features)->toContain('packages', 'messaging')->not->toContain('hr_payroll');

    $this->artisan('subscriptions:notify-ending')->expectsOutputToContain('Warned 1 clinic(s).');
    Notification::assertSentTo($owner, SubscriptionEndingNotification::class, fn ($n) => $n->isTrial && in_array('packages', $n->losing, true));

    // A paid plan going read-only lists no features: everything stops being editable.
    subscribedUntil($tenant, '2026-03-13');
    actingAsStaff($owner)->getJson('/api/auth/me')->assertJsonPath('data.subscription.expiring_features', []);
});
