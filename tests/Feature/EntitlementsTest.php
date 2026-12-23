<?php

use App\Audit\AuditLogger;
use App\Exceptions\DomainRuleViolation;
use App\Models\Document;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Services\Subscriptions\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Plans, add-ons and feature gates from Physio360_Pricing_Subscription_Specification.md.

beforeEach(function () {
    // Midday in India, so "today" is the same date for the clinic and the server.
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'Asia/Kolkata'));
});

/** @param array<string, int> $addons code => quantity */
function putOnPlan(Tenant $tenant, string $code, array $addons = []): void
{
    $plan = SubscriptionPlan::query()->where('code', $code)->firstOrFail();
    app(SubscriptionService::class)->assign($tenant, $plan, null, null, null, null, null, $addons);
}

function entitlementsOf(Tenant $tenant)
{
    return app(SubscriptionService::class)->entitlements($tenant);
}

it('ships the plans and add-ons from the pricing specification', function () {
    $onSale = SubscriptionPlan::query()->where('is_active', true)->orderBy('price_minor')->get();

    expect($onSale->pluck('price_minor', 'code')->all())->toBe(['free' => 0, 'starter' => 99_900, 'growth' => 199_900, 'pro' => 399_900])
        ->and($onSale->firstWhere('code', 'growth')->is_recommended)->toBeTrue()
        ->and($onSale->firstWhere('code', 'growth')->annual_price_minor)->toBe(1_999_000)
        ->and($onSale->firstWhere('code', 'pro')->max_patients)->toBeNull()
        ->and($onSale->firstWhere('code', 'free')->max_staff)->toBe(2)
        ->and(SubscriptionAddon::query()->pluck('price_minor', 'code')->all())->toMatchArray(['seat' => 19_900, 'branch' => 49_900, 'storage' => 19_900, 'api' => 29_900, 'hr_payroll' => 79_900]);
});

it('gives a clinic on trial the Growth features', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic(['plan' => 'trial']);

    actingAsStaff($owner)->getJson('/api/packages')->assertOk();
    actingAsStaff($owner)->getJson('/api/auth/me')->assertOk()
        ->assertJsonPath('data.entitlements.features.packages', true)
        ->assertJsonPath('data.entitlements.features.hr_payroll', false);
    expect(entitlementsOf($tenant)->allows('patient_portal'))->toBeTrue();
});

it('refuses a feature the plan does not include, on the server', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    putOnPlan($tenant, 'free');

    actingAsStaff($owner)->postJson('/api/settings/package-plans', [])->assertForbidden()
        ->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'packages');
    actingAsStaff($owner)->getJson('/api/attendance/today')->assertForbidden()->assertJsonPath('feature', 'hr_payroll');
});

it('does not offer online payment without the payment links feature, even with Razorpay connected', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    $tenant->forceFill(['gateway_credentials' => ['razorpay' => ['key_id' => 'rzp_test_x', 'key_secret' => 'sk', 'webhook_secret' => 'wh']]])->save();
    actingAsStaff($owner)->getJson('/api/auth/me')->assertJsonPath('data.tenant.online_payments_enabled', true);

    putOnPlan($tenant, 'free');
    actingAsStaff($owner)->getJson('/api/auth/me')->assertJsonPath('data.tenant.online_payments_enabled', false);
});

it('lets Growth use its features but sells HR & Payroll as an add-on', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    putOnPlan($tenant, 'growth');

    actingAsStaff($owner)->getJson('/api/packages')->assertOk();
    actingAsStaff($owner)->getJson('/api/attendance/today')->assertForbidden();

    putOnPlan($tenant, 'growth', ['hr_payroll' => 1]);
    actingAsStaff($owner)->getJson('/api/attendance/today')->assertOk();
});

it('adds purchased seats and storage to what the plan includes', function () {
    ['tenant' => $tenant] = clinic();
    putOnPlan($tenant, 'growth', ['seat' => 5, 'storage' => 2]);

    $e = entitlementsOf($tenant);
    expect($e->limit('staff'))->toBe(20)
        ->and($e->limit('storage_mb'))->toBe(10_240 + 2 * 10_240)
        ->and($e->limit('branches'))->toBe(3);
});

it('stops adding patients once the plan allowance is used', function () {
    ['tenant' => $tenant] = clinic();
    $plan = SubscriptionPlan::query()->create(['name' => 'Tiny', 'code' => 'tiny', 'price_minor' => 100, 'billing_cycle' => 'monthly', 'max_patients' => 1]);
    app(SubscriptionService::class)->assign($tenant, $plan, null);

    patient($tenant);

    expect(fn () => patient($tenant))->toThrow(DomainRuleViolation::class, 'active patient');
});

it('quotes a mid-term add-on purchase as a prorated, itemised order', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    putOnPlan($tenant, 'growth');

    $quote = actingAsStaff($owner)->postJson('/api/subscription/quote', ['kind' => 'addons', 'addons' => ['seat' => 2]])
        ->assertOk()->assertJsonPath('data.kind', 'addons')->json('data');

    // Bought on the first day of the term, so the whole term is charged.
    expect($quote['amount_minor'])->toBe(2 * 19_900)
        ->and($quote['lines'][0]['quantity'])->toBe(2);
});

it('puts a free plan clinic on a term that never expires', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    putOnPlan($tenant, 'free');

    $this->travelTo(CarbonImmutable::parse('2030-01-01 12:00', 'Asia/Kolkata'));

    actingAsStaff($owner)->getJson('/api/subscription')->assertOk()
        ->assertJsonPath('data.status.state', 'active')->assertJsonPath('data.status.is_free', true);
});

it('counts a reactivated patient against the plan allowance', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    $plan = SubscriptionPlan::query()->create(['name' => 'Tiny', 'code' => 'tiny', 'price_minor' => 100, 'billing_cycle' => 'monthly', 'max_patients' => 1]);
    app(SubscriptionService::class)->assign($tenant, $plan, null);

    $first = patient($tenant);
    actingAsStaff($owner)->putJson("/api/patients/{$first->id}", ['status' => 'inactive'])->assertOk();
    $second = patient($tenant); // the place is free again

    actingAsStaff($owner)->putJson("/api/patients/{$first->id}", ['status' => 'active'])
        ->assertUnprocessable()->assertJsonPath('code', 'plan_limit_reached');
    actingAsStaff($owner)->putJson("/api/patients/{$second->id}", ['city' => 'Kochi'])->assertOk(); // other edits are not limited
    expect(inTenant($tenant, fn () => $first->fresh()->status))->toBe('inactive');
});

it('keeps a downgraded clinic\'s records readable and only locks the writes', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    $patient = patient($tenant);
    putOnPlan($tenant, 'free');

    foreach (['/api/packages', "/api/patients/{$patient->id}/packages", "/api/patients/{$patient->id}/insurance-policies",
        '/api/messages', '/api/audit-logs', '/api/settings/package-plans', '/api/settings/insurance-payers'] as $url) {
        actingAsStaff($owner)->getJson($url)->assertOk();
    }

    actingAsStaff($owner)->postJson("/api/patients/{$patient->id}/insurance-policies", [])->assertForbidden()->assertJsonPath('feature', 'insurance');
    actingAsStaff($owner)->postJson('/api/settings/insurance-payers', [])->assertForbidden()->assertJsonPath('feature', 'insurance');
    actingAsStaff($owner)->postJson('/api/messages', [])->assertForbidden()->assertJsonPath('feature', 'messaging');
});

it('shows plans without advanced audit logs only the last 30 days', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    putOnPlan($tenant, 'free');
    $patient = patient($tenant);
    $this->travel(-45)->days();
    inTenant($tenant, fn () => app(AuditLogger::class)->record('probe', $patient));
    $this->travel(45)->days();
    inTenant($tenant, fn () => app(AuditLogger::class)->record('probe', $patient));

    actingAsStaff($owner)->getJson('/api/audit-logs?event=probe')->assertOk()->assertJsonCount(1, 'data');
});

it('applies the storage allowance to patient photos too', function () {
    Storage::fake(config('filesystems.private_disk'));
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    $plan = SubscriptionPlan::query()->create(['name' => 'Tiny', 'code' => 'tiny', 'price_minor' => 100, 'billing_cycle' => 'monthly', 'storage_mb' => 1]);
    app(SubscriptionService::class)->assign($tenant, $plan, null);
    $patient = patient($tenant);
    inTenant($tenant, fn () => Document::query()->create([
        'patient_id' => $patient->id, 'category' => 'other', 'original_name' => 'big.pdf', 'path' => 'x/big.pdf', 'mime' => 'application/pdf', 'size' => 1024 * 1024,
    ]));

    actingAsStaff($owner)->post("/api/patients/{$patient->id}/photo", ['photo' => UploadedFile::fake()->image('face.jpg', 200, 200)], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonPath('code', 'storage_limit_reached');
});

it('keeps basic exercise library and consent levels to the built-in content', function () {
    ['tenant' => $tenant, 'owner' => $owner] = clinic();
    putOnPlan($tenant, 'free');
    $exercise = ['name' => 'Our own band walk', 'body_region' => 'knee', 'category' => 'mobility'];
    $template = actingAsStaff($owner)->getJson('/api/settings/consent-templates')->assertOk()->json('data.0.id');

    actingAsStaff($owner)->getJson('/api/auth/me')->assertJsonPath('data.entitlements.features.exercise_library', 'basic')
        ->assertJsonPath('data.entitlements.features.digital_consent', 'basic');
    actingAsStaff($owner)->getJson('/api/exercises')->assertOk();
    actingAsStaff($owner)->postJson('/api/exercises', $exercise)->assertForbidden()
        ->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'exercise_library');
    actingAsStaff($owner)->putJson("/api/settings/consent-templates/{$template}", ['body' => 'Our own wording'])->assertForbidden()
        ->assertJsonPath('feature', 'digital_consent');
    actingAsStaff($owner)->postJson('/api/settings/consent-templates', ['name' => 'Dry needling', 'body' => 'I agree.'])->assertForbidden();

    putOnPlan($tenant, 'starter');
    actingAsStaff($owner)->postJson('/api/exercises', $exercise)->assertCreated();
    actingAsStaff($owner)->putJson("/api/settings/consent-templates/{$template}", ['body' => 'Our own wording'])->assertOk();
});
