<?php

use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Models\Message;
use App\Services\Billing\InvoiceService;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
    $this->patient = patient($this->tenant, ['first_name' => 'Anil', 'phone' => '+91 98470 12345']);
    $this->service = service($this->tenant, 'FOLLOW');
});

function billToShare(bool $paid = false): array
{
    $t = test();

    return inTenant($t->tenant, function () use ($t, $paid) {
        $invoices = app(InvoiceService::class);
        $invoice = $invoices->createDraft(['patient_id' => $t->patient->id, 'branch_id' => $t->branch->id, 'items' => [['service_id' => $t->service->id]]], $t->owner->id);
        $invoices->post($invoice, $t->owner->id);
        $payment = $paid ? $invoices->recordPayment($invoice->refresh(), 30000, PaymentMethod::Upi) : null;

        return [$invoice->refresh(), $payment];
    });
}

/** The download link at the end of a message, as a path the test client can request. */
function signedLinkIn(string $body): string
{
    preg_match('~https?://[^\s]+~', $body, $m);

    return parse_url($m[0], PHP_URL_PATH).'?'.parse_url($m[0], PHP_URL_QUERY);
}

it('sends a bill on WhatsApp with a signed download link', function () {
    [$invoice] = billToShare();

    $res = actingAsStaff($this->owner)->postJson("/api/invoices/{$invoice->id}/share", ['channel' => 'whatsapp'])->assertCreated()
        ->assertJsonPath('data.status', 'manual');

    $body = $res->json('data.body');
    expect($body)->toContain('Dear Anil')->toContain($invoice->number)->toContain('Balance due')
        ->and($res->json('data.share_url'))->toStartWith('https://wa.me/919847012345?text=');

    $link = signedLinkIn($body);
    freshBrowser()->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf');

    // Tampering with the id or dropping the signature is refused.
    freshBrowser()->get(str_replace("/invoices/{$invoice->id}/", '/invoices/'.($invoice->id + 1).'/', $link))->assertForbidden();
    freshBrowser()->get(strtok($link, '?'))->assertForbidden();
});

it('sends a receipt by email and the link opens the receipt', function () {
    [$invoice, $payment] = billToShare(paid: true);

    $res = actingAsStaff($this->owner)->postJson("/api/payments/{$payment->id}/share", ['channel' => 'email'])->assertCreated();
    expect($res->json('data.body'))->toContain('thank you for your payment');

    freshBrowser()->get(signedLinkIn($res->json('data.body')))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(inTenant($this->tenant, fn () => Message::query()->where('invoice_id', $invoice->id)->count()))->toBe(1);
});

it('refuses drafts, bad channels and staff who cannot see billing', function () {
    $draft = inTenant($this->tenant, fn () => app(InvoiceService::class)->createDraft(
        ['patient_id' => $this->patient->id, 'branch_id' => $this->branch->id, 'items' => [['service_id' => $this->service->id]]], $this->owner->id,
    ));
    actingAsStaff($this->owner)->postJson("/api/invoices/{$draft->id}/share", ['channel' => 'sms'])->assertUnprocessable()
        ->assertJsonPath('code', 'not_shareable');

    [$invoice] = billToShare();
    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoice->id}/share", ['channel' => 'fax'])->assertUnprocessable();
    actingAsStaff(staff($this->tenant, Role::Therapist))->postJson("/api/invoices/{$invoice->id}/share", ['channel' => 'sms'])->assertForbidden();
});
