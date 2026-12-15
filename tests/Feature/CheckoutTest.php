<?php

use App\Enums\Role;
use App\Models\Branch;
use App\Models\PlatformAdmin;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00', 'Asia/Kolkata'));
    $this->admin = PlatformAdmin::query()->forceCreate(['name' => 'Ops', 'email' => 'ops@sysnac.test', 'password' => 'Secret123']);
    $this->custom = SubscriptionPlan::query()->create(['name' => 'Custom', 'code' => 'custom', 'price_minor' => 120_000, 'pricing' => 'per_user', 'billing_cycle' => 'monthly']);
    $this->platinum = SubscriptionPlan::query()->create(['name' => 'Platinum', 'code' => 'platinum', 'price_minor' => 500_000, 'billing_cycle' => 'monthly', 'max_staff' => 30]);
});

function signup(array $data = [])
{
    return freshBrowser()->postJson('/api/auth/signup', array_merge([
        'clinic_name' => 'Healwell Physio', 'city' => 'Kochi', 'name' => 'Dr. Anu', 'email' => 'anu@healwell.test',
        'phone' => '+91 98470 12345', 'password' => 'Str0ng-Passw0rd!',
    ], $data));
}

it('signs a clinic up on a 30-day trial and logs the owner in', function () {
    signup()->assertCreated()
        ->assertJsonPath('data.user.email', 'anu@healwell.test')
        ->assertJsonPath('data.subscription.is_trial', true)
        ->assertJsonPath('data.subscription.ends_on', '2026-04-09');

    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.tenant.name', 'Healwell Physio');

    signup()->assertUnprocessable()->assertJsonValidationErrors('email');
    signup(['email' => 'bot@x.test', 'website' => 'http://spam'])->assertUnprocessable()->assertJsonValidationErrors('website');
});

it('prices per-user plans by seat and starts paid time after the trial', function () {
    signup();

    $this->postJson('/api/subscription/quote', ['plan_id' => $this->custom->id, 'seats' => 5])->assertOk()
        ->assertJsonPath('data.amount_minor', 600_000)
        ->assertJsonPath('data.starts_on', '2026-04-10')
        ->assertJsonPath('data.ends_on', '2026-05-09');

    $this->postJson('/api/subscription/quote', ['plan_id' => $this->custom->id])->assertUnprocessable()->assertJsonPath('code', 'seats_required');
    $this->postJson('/api/subscription/quote', ['plan_id' => $this->platinum->id])->assertOk()->assertJsonPath('data.amount_minor', 500_000);
});

it('activates a bank-transfer order once SYSNAC approves it', function () {
    signup();
    $tenant = Tenant::query()->where('email', 'anu@healwell.test')->firstOrFail();

    $this->postJson('/api/subscription/orders', ['plan_id' => $this->custom->id, 'seats' => 3, 'method' => 'manual'])
        ->assertUnprocessable()->assertJsonPath('code', 'reference_required');
    $id = $this->postJson('/api/subscription/orders', ['plan_id' => $this->custom->id, 'seats' => 3, 'method' => 'manual', 'reference' => 'UTR123456'])
        ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.amount_minor', 360_000)->json('data.id');

    freshBrowser()->actingAs($this->admin, 'platform')->getJson('/api/platform/orders')->assertOk()
        ->assertJsonPath('meta.pending', 1)->assertJsonPath('data.0.tenant.name', 'Healwell Physio');
    freshBrowser()->actingAs($this->admin, 'platform')->postJson("/api/platform/orders/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'paid');
    freshBrowser()->actingAs($this->admin, 'platform')->postJson("/api/platform/orders/{$id}/approve")->assertOk(); // idempotent

    $billing = freshBrowser()->actingAs($this->admin, 'platform')->getJson("/api/platform/tenants/{$tenant->id}/billing")->assertOk();
    $billing->assertJsonPath('data.current.plan_name', 'Custom')->assertJsonPath('data.current.seats', 3)
        ->assertJsonPath('data.current.max_staff', 3)->assertJsonPath('data.current.price_minor', 360_000)
        ->assertJsonPath('data.current.starts_on', '2026-04-10')
        ->assertJsonPath('data.payments.0.amount_minor', 360_000)->assertJsonPath('data.payments.0.reference', 'UTR123456');

    // The plan's seat count now limits staff.
    $owner = inTenant($tenant, fn () => User::query()->firstOrFail());
    staff($tenant, Role::Therapist);
    staff($tenant, Role::Receptionist);
    actingAsStaff($owner)->postJson('/api/staff', ['name' => 'Fourth', 'email' => 'four@healwell.test', 'role' => 'receptionist', 'branch_ids' => [inTenant($tenant, fn () => Branch::query()->value('id'))]])
        ->assertUnprocessable()->assertJsonPath('code', 'plan_limit_reached');
});

it('lets SYSNAC reject an order with a reason and keeps one open order per clinic', function () {
    signup();
    $first = $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'manual', 'reference' => 'A1'])->json('data.id');
    $second = $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'manual', 'reference' => 'A2'])->json('data.id');

    expect(SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->find($first)->status)->toBe('cancelled');

    freshBrowser()->actingAs($this->admin, 'platform')->postJson("/api/platform/orders/{$second}/reject", ['reason' => 'No credit found for A2'])
        ->assertOk()->assertJsonPath('data.status', 'rejected');
    freshBrowser()->actingAs($this->admin, 'platform')->postJson("/api/platform/orders/{$second}/approve")
        ->assertUnprocessable()->assertJsonPath('code', 'order_closed');
});

it('lets a read-only clinic still renew', function () {
    signup();
    $this->travelTo(CarbonImmutable::parse('2026-05-01 12:00', 'Asia/Kolkata'));

    $this->postJson('/api/patients', ['first_name' => 'X', 'last_name' => 'Y', 'phone' => '+91 90000 00000'])->assertForbidden()->assertJsonPath('code', 'subscription_expired');
    $this->getJson('/api/subscription')->assertOk()->assertJsonPath('data.status.state', 'expired');
    $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'manual', 'reference' => 'UTR9'])->assertCreated();
});

it('pays online through SYSNAC\'s Razorpay account', function () {
    config(['services.sysnac_razorpay' => ['key_id' => 'rzp_test', 'key_secret' => 'secret', 'webhook_secret' => 'whsec']]);
    Http::fake([
        'api.razorpay.com/v1/payment_links' => Http::response(['id' => 'plink_1', 'short_url' => 'https://rzp.io/i/abc', 'status' => 'created']),
        'api.razorpay.com/v1/payment_links/plink_1' => Http::response(['id' => 'plink_1', 'status' => 'paid', 'payments' => [['payment_id' => 'pay_9', 'status' => 'captured']]]),
    ]);
    signup();

    $order = $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'online', 'return_url' => 'http://localhost:5173/settings/subscription'])
        ->assertCreated()->assertJsonPath('data.payment_url', 'https://rzp.io/i/abc')->json('data.id');

    // A forged webhook is refused; the status check on return settles it.
    $this->postJson('/api/webhooks/sysnac-razorpay', ['event' => 'payment_link.paid'], ['X-Razorpay-Signature' => 'nope'])->assertUnauthorized();
    $this->postJson("/api/subscription/orders/{$order}/refresh")->assertOk()->assertJsonPath('data.status', 'paid');
    $this->getJson('/api/subscription')->assertJsonPath('data.current.plan_name', 'Platinum')->assertJsonPath('data.orders.0.status', 'paid');
});

it('settles an online order from a signed webhook', function () {
    config(['services.sysnac_razorpay' => ['key_id' => 'rzp_test', 'key_secret' => 'secret', 'webhook_secret' => 'whsec']]);
    Http::fake(['api.razorpay.com/v1/payment_links' => Http::response(['id' => 'plink_2', 'short_url' => 'https://rzp.io/i/x'])]);
    signup();
    $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'online'])->assertCreated();

    $body = json_encode(['event' => 'payment_link.paid', 'payload' => [
        'payment_link' => ['entity' => ['id' => 'plink_2']],
        'payment' => ['entity' => ['id' => 'pay_77', 'amount' => 500_000]],
    ]]);
    $this->call('POST', '/api/webhooks/sysnac-razorpay', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsec'),
    ], $body)->assertOk();

    expect(SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->where('gateway_link_id', 'plink_2')->value('status'))->toBe('paid');
});

it('keeps payment details editable by SYSNAC only', function () {
    freshBrowser()->actingAs($this->admin, 'platform')->putJson('/api/platform/payment-details', [
        'account_name' => 'SYSNAC Technologies', 'bank_name' => 'HDFC Bank', 'account_number' => '50200012345678', 'ifsc' => 'hdfc0001234', 'upi_id' => 'sysnac@hdfcbank',
    ])->assertOk()->assertJsonPath('data.ifsc', 'HDFC0001234');

    signup();
    $this->getJson('/api/subscription')->assertOk()->assertJsonPath('data.payment.details.upi_id', 'sysnac@hdfcbank')->assertJsonPath('data.payment.online', false);
    $this->putJson('/api/platform/payment-details', ['upi_id' => 'evil@x'])->assertUnauthorized();
});
