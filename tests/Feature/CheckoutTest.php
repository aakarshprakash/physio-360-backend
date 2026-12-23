<?php

use App\Enums\Role;
use App\Models\Branch;
use App\Models\PlatformAdmin;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\UpiGateway;
use App\Services\Subscriptions\SubscriptionService;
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
    return signUpClinic($data);
}

it('signs a clinic up on a 14-day trial and logs the owner in', function () {
    signup()->assertCreated()
        ->assertJsonPath('data.user.email', 'anu@healwell.test')
        ->assertJsonPath('data.subscription.is_trial', true)
        ->assertJsonPath('data.subscription.ends_on', '2026-03-24');

    $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.tenant.name', 'Healwell Physio');

    signup()->assertUnprocessable()->assertJsonValidationErrors('code'); // the second email has no code, it says "you already have an account"
    signup(['email' => 'bot@x.test', 'website' => 'http://spam'])->assertUnprocessable()->assertJsonValidationErrors('website');
});

it('prices per-user plans by seat and starts paid time today', function () {
    signup();

    $this->postJson('/api/subscription/quote', ['plan_id' => $this->custom->id, 'seats' => 5])->assertOk()
        ->assertJsonPath('data.amount_minor', 600_000)
        ->assertJsonPath('data.starts_on', '2026-03-10')
        ->assertJsonPath('data.ends_on', '2026-04-09');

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
        ->assertJsonPath('data.current.starts_on', '2026-03-10')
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
    // A paid plan that lapsed. (A lapsed trial moves to the Free plan instead.)
    $tenant = Tenant::query()->where('email', 'anu@healwell.test')->firstOrFail();
    app(SubscriptionService::class)->assign($tenant, $this->platinum, null, CarbonImmutable::parse('2026-01-31'), CarbonImmutable::parse('2026-03-02'));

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

it('only sends clinics back to this app after paying', function () {
    config(['services.sysnac_razorpay' => ['key_id' => 'rzp_test', 'key_secret' => 'secret', 'webhook_secret' => 'whsec']]);
    Http::fake(['api.razorpay.com/v1/payment_links' => Http::response(['id' => 'plink_3', 'short_url' => 'https://rzp.io/i/y', 'status' => 'created'])]);
    signup();

    $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'online', 'return_url' => 'https://evil.example/phish'])
        ->assertUnprocessable()->assertJsonValidationErrors('return_url');
    Http::assertNothingSent();
});

it('settles an online order from a signed webhook', function () {
    config(['services.sysnac_razorpay' => ['key_id' => 'rzp_test', 'key_secret' => 'secret', 'webhook_secret' => 'whsec']]);
    Http::fake(['api.razorpay.com/v1/payment_links' => Http::response(['id' => 'plink_2', 'short_url' => 'https://rzp.io/i/x'])]);
    signup();
    $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'online'])->assertCreated();

    $deliver = function (array $payment) {
        $body = json_encode(['event' => 'payment_link.paid', 'payload' => [
            'payment_link' => ['entity' => ['id' => 'plink_2']],
            'payment' => ['entity' => $payment],
        ]]);
        $this->call('POST', '/api/webhooks/sysnac-razorpay', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, 'whsec'),
        ], $body)->assertOk();
    };
    $status = fn () => SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->where('gateway_link_id', 'plink_2')->value('status');

    // Only a captured payment in the order's currency settles it.
    $deliver(['id' => 'pay_76', 'amount' => 500_000, 'currency' => 'USD', 'status' => 'captured']);
    $deliver(['id' => 'pay_75', 'amount' => 500_000, 'currency' => 'INR', 'status' => 'failed']);
    expect($status())->toBe('pending');

    $deliver(['id' => 'pay_77', 'amount' => 500_000, 'currency' => 'INR', 'status' => 'captured']);
    expect($status())->toBe('paid');
});

function useUpiGateway(): void
{
    config([
        'services.sysnac_razorpay' => ['key_id' => null, 'key_secret' => null, 'webhook_secret' => null],
        'services.upi_gateway' => ['base_url' => 'https://upi.test', 'api_key' => 'key_1', 'api_secret' => 'sec_1', 'webhook_secret' => 'whsec_upi'],
    ]);
}

/** A webhook as the UPI Gateway sends it: X-Signature "t=<unix>,v1=hmac(t.body)". */
function upiWebhook(array $order, string $event = 'order.paid', ?int $at = null, string $secret = 'whsec_upi')
{
    $body = json_encode(['event_id' => 'evt_'.uniqid(), 'event' => $event, 'event_sequence' => 2, 'data' => $order]);
    $t = $at ?? time();

    return test()->call('POST', '/api/webhooks/upi-gateway', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', "{$t}.{$body}", $secret),
    ], $body);
}

it('pays online through the UPI Gateway and settles on return', function () {
    useUpiGateway();
    Http::fake([
        'upi.test/api/v1/orders' => Http::response(['success' => true, 'data' => ['order_id' => 'ORDAB12', 'payment_url' => 'https://upi.test/pay/ORDAB12', 'status' => 'pending']], 201),
        'upi.test/api/v1/orders/ORDAB12' => fn () => Http::response(['success' => true, 'data' => [
            'order_id' => 'ORDAB12', 'client_order_id' => 'SUB-'.SubscriptionOrder::query()->withoutGlobalScopes()->max('id'),
            'status' => 'paid', 'amount' => '5000.00', 'utr' => '412345678901', 'test' => false,
        ]]),
    ]);
    signup();

    $order = $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'online', 'return_url' => 'http://localhost:5173/settings'])
        ->assertCreated()->assertJsonPath('data.payment_url', 'https://upi.test/pay/ORDAB12')->json('data.id');

    Http::assertSent(fn ($r) => $r->url() === 'https://upi.test/api/v1/orders' && $r->hasHeader('X-Api-Key', 'key_1')
        && $r['amount'] === '5000.00' && $r['client_order_id'] === "SUB-{$order}" && ! isset($r['redirect_url']));

    $this->postJson("/api/subscription/orders/{$order}/refresh")->assertOk()->assertJsonPath('data.status', 'paid');
    $this->getJson('/api/subscription')->assertJsonPath('data.current.plan_name', 'Platinum');
    $payment = SubscriptionPayment::query()->withoutGlobalScopes()->firstOrFail();
    expect([$payment->method, $payment->reference, $payment->amount_minor])->toBe(['upi', '412345678901', 500_000]);
});

it('settles a UPI Gateway order from a valid signed webhook only', function () {
    useUpiGateway();
    Http::fake(['upi.test/api/v1/orders' => Http::response(['data' => ['order_id' => 'ORDWH1', 'payment_url' => 'https://upi.test/pay/ORDWH1']], 201)]);
    signup();
    $id = $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'online'])->assertCreated()->json('data.id');
    $status = fn () => SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->where('gateway_link_id', 'ORDWH1')->value('status');
    $paid = ['order_id' => 'ORDWH1', 'client_order_id' => "SUB-{$id}", 'status' => 'paid', 'amount' => '5000.00', 'utr' => '999900001111', 'test' => false];

    upiWebhook($paid, secret: 'wrong')->assertUnauthorized();
    upiWebhook($paid, at: time() - 3600)->assertUnauthorized();
    upiWebhook(array_merge($paid, ['status' => 'expired']), 'order.expired')->assertOk();
    upiWebhook(array_merge($paid, ['amount' => '10.00']))->assertOk(); // underpaid: ignored
    upiWebhook(array_merge($paid, ['client_order_id' => 'SUB-0']))->assertOk(); // not this order: ignored
    upiWebhook(array_merge($paid, ['test' => true]))->assertOk(); // sandbox money: ignored
    upiWebhook(array_diff_key($paid, ['test' => 1]))->assertOk(); // does not say it is live: ignored
    expect($status())->toBe('pending');

    upiWebhook($paid)->assertOk();
    upiWebhook($paid)->assertOk(); // at-least-once delivery
    expect($status())->toBe('paid')->and(SubscriptionPayment::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('never activates a UPI payment twice, even after a stale cancel', function () {
    useUpiGateway();
    Http::fake(['upi.test/api/v1/orders' => Http::response(['data' => ['order_id' => 'ORDRC1', 'payment_url' => 'https://upi.test/pay/ORDRC1']], 201)]);
    signup();
    $id = $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'online'])->assertCreated()->json('data.id');
    $paid = ['order_id' => 'ORDRC1', 'client_order_id' => "SUB-{$id}", 'status' => 'paid', 'amount' => '5000.00', 'utr' => '777700002222', 'test' => false];

    upiWebhook($paid)->assertOk();
    $this->postJson("/api/subscription/orders/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'paid'); // too late to cancel

    // The race the review described: a stale cancel lands after the payment was recorded.
    SubscriptionOrder::query()->withoutGlobalScopes()->whereKey($id)->update(['status' => 'cancelled']);
    upiWebhook($paid)->assertOk(); // the gateway delivers the same event again

    expect(SubscriptionPayment::query()->withoutGlobalScopes()->count())->toBe(1);
});

it('does not use a non-https UPI Gateway URL when running as production', function () {
    useUpiGateway();
    config(['services.upi_gateway.base_url' => 'http://upi.test']);
    $this->app['env'] = 'production';

    expect(app(UpiGateway::class)->isConfigured())->toBeFalse();

    config(['services.upi_gateway.base_url' => 'https://upi.test']);
    expect(app(UpiGateway::class)->isConfigured())->toBeTrue();
});

it('cancels the order when the UPI Gateway cannot create it', function () {
    useUpiGateway();
    Http::fake(['upi.test/api/v1/orders' => Http::response(['message' => 'down'], 500)]);
    signup();

    $this->postJson('/api/subscription/orders', ['plan_id' => $this->platinum->id, 'method' => 'online'])
        ->assertUnprocessable()->assertJsonPath('code', 'gateway_error');
    expect(SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->value('status'))->toBe('cancelled');
});

it('keeps payment details editable by SYSNAC only', function () {
    freshBrowser()->actingAs($this->admin, 'platform')->putJson('/api/platform/payment-details', [
        'account_name' => 'SYSNAC Technologies', 'bank_name' => 'HDFC Bank', 'account_number' => '50200012345678', 'ifsc' => 'hdfc0001234', 'upi_id' => 'sysnac@hdfcbank',
    ])->assertOk()->assertJsonPath('data.ifsc', 'HDFC0001234');

    signup();
    $this->getJson('/api/subscription')->assertOk()->assertJsonPath('data.payment.details.upi_id', 'sysnac@hdfcbank')->assertJsonPath('data.payment.online', false);
    $this->putJson('/api/platform/payment-details', ['upi_id' => 'evil@x'])->assertUnauthorized();
});
