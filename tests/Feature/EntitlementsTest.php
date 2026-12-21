<?php

use App\Exceptions\DomainRuleViolation;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Services\Subscriptions\SubscriptionService;
use Carbon\CarbonImmutable;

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

    actingAsStaff($owner)->getJson('/api/packages')->assertForbidden()
        ->assertJsonPath('code', 'feature_not_in_plan')->assertJsonPath('feature', 'packages');
    actingAsStaff($owner)->getJson('/api/attendance/today')->assertForbidden()->assertJsonPath('feature', 'hr_payroll');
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
