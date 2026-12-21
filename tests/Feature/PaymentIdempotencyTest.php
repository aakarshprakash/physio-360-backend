<?php

use App\Models\Payment;
use Illuminate\Support\Str;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
    $this->invoice = unpaidInvoice(); // ₹800.00
    $this->key = (string) Str::uuid();
});

function unpaidInvoice(): int
{
    $t = test();
    $id = actingAsStaff($t->owner)->postJson('/api/invoices', [
        'patient_id' => patient($t->tenant)->id, 'branch_id' => $t->branch->id, 'items' => [['service_id' => service($t->tenant)->id]],
    ])->json('data.id');
    $t->postJson("/api/invoices/{$id}/post")->assertOk();

    return $id;
}

it('records a payment once when the form is sent twice', function () {
    $body = ['amount_minor' => 30_000, 'method' => 'cash', 'idempotency_key' => $this->key];

    $first = $this->postJson("/api/invoices/{$this->invoice}/payments", $body)->assertCreated();
    $this->postJson("/api/invoices/{$this->invoice}/payments", $body)->assertCreated()
        ->assertJsonPath('data.id', $first->json('data.id'))
        ->assertJsonPath('invoice.amount_paid_minor', 30_000);

    expect(inTenant($this->tenant, fn () => Payment::query()->count()))->toBe(1);
});

it('answers the repeat even when the first payment settled the invoice', function () {
    $body = ['amount_minor' => 80_000, 'method' => 'upi', 'idempotency_key' => $this->key];
    $this->postJson("/api/invoices/{$this->invoice}/payments", $body)->assertCreated();
    $this->postJson("/api/invoices/{$this->invoice}/payments", $body)->assertCreated()->assertJsonPath('invoice.balance_minor', 0);
});

it('records two equal payments from two forms', function () {
    foreach ([$this->key, (string) Str::uuid(), null, null] as $key) { // older apps send no key
        $this->postJson("/api/invoices/{$this->invoice}/payments", ['amount_minor' => 10_000, 'method' => 'cash', 'idempotency_key' => $key])->assertCreated();
    }
    expect(inTenant($this->tenant, fn () => Payment::query()->count()))->toBe(4);
});

it('says so when the form was changed after it was already recorded', function () {
    $this->postJson("/api/invoices/{$this->invoice}/payments", ['amount_minor' => 10_000, 'method' => 'cash', 'idempotency_key' => $this->key])->assertCreated();

    $this->postJson("/api/invoices/{$this->invoice}/payments", ['amount_minor' => 20_000, 'method' => 'cash', 'idempotency_key' => $this->key])
        ->assertUnprocessable()->assertJsonPath('code', 'payment_already_recorded');
    $other = unpaidInvoice();
    $this->postJson("/api/invoices/{$other}/payments", ['amount_minor' => 10_000, 'method' => 'cash', 'idempotency_key' => $this->key])
        ->assertUnprocessable()->assertJsonPath('code', 'payment_already_recorded');
});

it('refunds once when the form is sent twice', function () {
    $this->postJson("/api/invoices/{$this->invoice}/payments", ['amount_minor' => 80_000, 'method' => 'cash'])->assertCreated();
    $body = ['amount_minor' => 30_000, 'method' => 'cash', 'reason' => 'Overcharged', 'idempotency_key' => $this->key];

    $this->postJson("/api/invoices/{$this->invoice}/refunds", $body)->assertCreated();
    $this->postJson("/api/invoices/{$this->invoice}/refunds", $body)->assertCreated()->assertJsonPath('invoice.amount_paid_minor', 50_000);
});
