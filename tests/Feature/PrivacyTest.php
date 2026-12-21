<?php

use App\Enums\MessageChannel;
use App\Enums\Role;
use App\Exceptions\DomainRuleViolation;
use App\Models\AuditLog;
use App\Models\Enquiry;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\Patient;
use App\Models\Tenant;
use App\Services\Messaging\Messenger;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
});

// ---- Consent ---------------------------------------------------------------

it('requires consent on the public enquiry form and remembers it through conversion', function () {
    $url = "/api/public/clinics/{$this->tenant->slug}/enquiries";
    $lead = ['name' => 'Meera Nair', 'phone' => '+91 99999 11111'];

    freshBrowser()->postJson($url, $lead)->assertUnprocessable()->assertJsonValidationErrors('consent');
    freshBrowser()->postJson($url, $lead + ['consent' => true])->assertCreated();

    $enquiry = inTenant($this->tenant, fn () => Enquiry::query()->firstOrFail());
    expect($enquiry->privacy_consent_at)->not->toBeNull()->and($enquiry->privacy_notice_version)->toBe(config('privacy.notice_version'));

    // The consent given on the website form carries over to the patient record, with no re-asking.
    actingAsStaff($this->owner)->postJson("/api/enquiries/{$enquiry->id}/convert", [])->assertOk()
        ->assertJsonPath('patient.privacy_notice_version', config('privacy.notice_version'))
        ->assertJsonPath('patient.privacy_consent_at', fn ($at) => $at !== null);
});

it('requires terms at signup and records which version was accepted', function () {
    $clinic = ['clinic_name' => 'Healwell Physio', 'name' => 'Dr. Anu', 'email' => 'anu@healwell.test', 'phone' => '+91 98470 12345', 'password' => 'Str0ng-Passw0rd!'];

    freshBrowser()->postJson('/api/auth/signup', $clinic)->assertUnprocessable()->assertJsonValidationErrors('terms');
    signUpClinic($clinic + ['terms' => true])->assertCreated();

    $tenant = Tenant::query()->where('email', 'anu@healwell.test')->firstOrFail();
    expect($tenant->terms_accepted_at)->not->toBeNull()->and($tenant->terms_version)->toBe(config('privacy.notice_version'));
});

it('records staff-confirmed consent once and honours a messaging opt-out', function () {
    $payload = ['first_name' => 'Anil', 'phone' => '+91 98765 43210', 'primary_branch_id' => $this->branch->id];

    $id = actingAsStaff($this->owner)->postJson('/api/patients', $payload + ['consent_given' => true])->assertCreated()
        ->assertJsonPath('data.privacy_notice_version', config('privacy.notice_version'))->json('data.id');
    $first = actingAsStaff($this->owner)->getJson("/api/patients/{$id}")->json('data.privacy_consent_at');
    expect($first)->not->toBeNull();

    $this->travel(2)->days();
    actingAsStaff($this->owner)->putJson("/api/patients/{$id}", ['consent_given' => true])->assertOk()->assertJsonPath('data.privacy_consent_at', $first); // not overwritten

    $send = fn () => inTenant($this->tenant, fn () => app(Messenger::class)->send(['channel' => MessageChannel::Sms, 'body' => 'Reminder', 'patient' => Patient::query()->find($id)]));

    expect($send())->toBeInstanceOf(Message::class);

    actingAsStaff($this->owner)->putJson("/api/patients/{$id}", ['messaging_opted_out' => true])->assertOk();
    expect($send)->toThrow(DomainRuleViolation::class, 'opted out');

    actingAsStaff($this->owner)->putJson("/api/patients/{$id}", ['messaging_opted_out' => false])->assertOk()->assertJsonPath('data.messaging_opted_out_at', null);
    expect($send())->toBeInstanceOf(Message::class);
});

// ---- Erasure ---------------------------------------------------------------

function erase(Patient $patient, array $overrides = [], ?object $as = null)
{
    return actingAsStaff($as ?? test()->owner)->postJson("/api/patients/{$patient->id}/erase", array_merge(['reason' => 'Patient request', 'confirm_mrn' => $patient->mrn], $overrides));
}

it('erases a patient: identity and contact data go, financial records stay anonymous', function () {
    $patient = patient($this->tenant, ['first_name' => 'Zorbaxia', 'last_name' => 'Quillfeather', 'phone' => '+91 98765 11122', 'email' => 'zorbaxia@example.test', 'notes' => 'private note']);
    inTenant($this->tenant, fn () => app(Messenger::class)->send(['channel' => MessageChannel::Sms, 'body' => 'Hi Zorbaxia', 'patient' => $patient]));
    $invoiceId = actingAsStaff($this->owner)->postJson('/api/invoices', ['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'items' => [['description' => 'Assessment', 'unit_price_minor' => 50000]]])->json('data.id');
    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoiceId}/post")->assertOk();
    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoiceId}/payments", ['amount_minor' => 50000, 'method' => 'cash'])->assertCreated();

    erase($patient)->assertOk()->assertJsonStructure(['data' => ['erased_at']]);

    $erased = inTenant($this->tenant, fn () => Patient::query()->withTrashed()->findOrFail($patient->id));
    expect($erased->first_name)->toBe('Erased')
        ->and([$erased->last_name, $erased->phone, $erased->email, $erased->notes, $erased->date_of_birth, $erased->phone_index])->each->toBeNull()
        ->and($erased->erased_at)->not->toBeNull()->and($erased->trashed())->toBeTrue()->and($erased->portal_enabled)->toBeFalse()
        ->and($erased->mrn)->toBe($patient->mrn);

    inTenant($this->tenant, function () use ($patient, $invoiceId) {
        expect(Message::query()->where('patient_id', $patient->id)->count())->toBe(0)
            ->and(Invoice::query()->whereKey($invoiceId)->value('patient_id'))->toBe($patient->id); // the financial record is kept
    });

    // The append-only audit log never learned the patient's name, before or after erasure.
    $logged = AuditLog::query()->withoutGlobalScopes()->where('auditable_type', 'Patient')->where('auditable_id', $patient->id)->get()->toJson();
    expect($logged)->not->toContain('Zorbaxia')->not->toContain('Quillfeather')
        ->and(AuditLog::query()->withoutGlobalScopes()->where('event', 'patient_erased')->where('auditable_id', $patient->id)->exists())->toBeTrue();
});

it('also erases an archived patient, and only once', function () {
    $patient = patient($this->tenant);
    actingAsStaff($this->owner)->deleteJson("/api/patients/{$patient->id}")->assertNoContent();

    erase($patient)->assertOk();
    erase($patient)->assertUnprocessable()->assertJsonPath('code', 'already_erased');
});

it('needs the right permission, a matching MRN and a reason', function () {
    $patient = patient($this->tenant);

    erase($patient, as: staff($this->tenant, Role::Receptionist))->assertForbidden();
    erase($patient, as: staff($this->tenant, Role::Therapist))->assertForbidden();
    erase($patient, ['confirm_mrn' => 'P-9999'])->assertUnprocessable()->assertJsonValidationErrors('confirm_mrn');
    erase($patient, ['reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('reason');
    expect(inTenant($this->tenant, fn () => Patient::query()->findOrFail($patient->id)->erased_at))->toBeNull();

    // Admins hold the permission too.
    erase($patient, as: staff($this->tenant, Role::Admin))->assertOk();
});

it('refuses to erase while the patient has an unpaid invoice or an upcoming appointment', function () {
    $patient = patient($this->tenant);
    $invoiceId = actingAsStaff($this->owner)->postJson('/api/invoices', ['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'items' => [['description' => 'Assessment', 'unit_price_minor' => 50000]]])->json('data.id');
    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoiceId}/post")->assertOk();

    erase($patient)->assertUnprocessable()->assertJsonPath('code', 'erasure_unpaid_invoices');

    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoiceId}/void", ['reason' => 'Raised in error'])->assertOk();
    $therapist = staff($this->tenant, Role::Therapist);
    actingAsStaff($this->owner)->postJson('/api/appointments', [
        'patient_id' => $patient->id, 'practitioner_id' => $therapist->id, 'branch_id' => $this->branch->id,
        'service_id' => service($this->tenant, 'FOLLOW')->id, 'local_start' => nextWorkday('10:00')->format('Y-m-d\TH:i'),
    ])->assertCreated();

    erase($patient)->assertUnprocessable()->assertJsonPath('code', 'erasure_upcoming_appointments');
});

it('blocks erasure while a draft invoice exists, and bars invoices for an archived patient', function () {
    $patient = patient($this->tenant);
    actingAsStaff($this->owner)->postJson('/api/invoices', ['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'items' => [['description' => 'Assessment', 'unit_price_minor' => 50000]]])->assertCreated();

    erase($patient)->assertUnprocessable()->assertJsonPath('code', 'erasure_draft_invoices');

    $other = patient($this->tenant);
    actingAsStaff($this->owner)->deleteJson("/api/patients/{$other->id}")->assertNoContent();
    actingAsStaff($this->owner)->postJson('/api/invoices', ['patient_id' => $other->id, 'branch_id' => $this->branch->id, 'items' => [['description' => 'Assessment', 'unit_price_minor' => 50000]]])
        ->assertUnprocessable()->assertJsonValidationErrors('patient_id');
});

it('also deletes unlinked leads that share the erased patient\'s phone number', function () {
    $patient = patient($this->tenant, ['phone' => '+91 98765 22233']);
    freshBrowser()->postJson("/api/public/clinics/{$this->tenant->slug}/enquiries", ['name' => 'Same Person', 'phone' => '+91 98765 22233', 'consent' => true])->assertCreated();
    freshBrowser()->postJson("/api/public/clinics/{$this->tenant->slug}/enquiries", ['name' => 'Someone Else', 'phone' => '+91 98765 99999', 'consent' => true])->assertCreated();

    erase($patient)->assertOk();

    expect(inTenant($this->tenant, fn () => Enquiry::query()->pluck('name')->all()))->toBe(['Someone Else']);
});
