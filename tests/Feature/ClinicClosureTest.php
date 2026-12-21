<?php

use App\Enums\Role;
use App\Enums\TenantStatus;
use App\Models\AuditLog;
use App\Models\Enquiry;
use App\Models\Patient;
use App\Models\PlatformAdmin;
use App\Models\SalaryStructure;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake(config('filesystems.private_disk'));
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
});

function closeClinic(?User $as = null, array $overrides = [])
{
    return actingAsStaff($as ?? test()->owner)->postJson('/api/settings/clinic/closure', array_merge(['password' => 'Secret123', 'confirm_name' => test()->tenant->name], $overrides));
}

function markPaid(Tenant $tenant): void
{
    inTenant($tenant, fn () => SubscriptionPayment::query()->create(['tenant_id' => $tenant->id, 'currency_code' => 'INR', 'amount_minor' => 99900, 'paid_on' => now()->toDateString(), 'method' => 'cash']));
}

it('closes a clinic that never paid at once and erases its personal data', function () {
    $therapist = staff($this->tenant, Role::Therapist, ['name' => 'Zelphira Staffname', 'phone' => '+91 90000 11111']);
    $patient = patient($this->tenant, ['first_name' => 'Zorbaxia', 'phone' => '+91 98765 11122']);
    freshBrowser()->postJson("/api/public/clinics/{$this->tenant->slug}/enquiries", ['name' => 'Lead Person', 'phone' => '+91 98765 33344', 'consent' => true])->assertCreated();
    // A draft bill must not block someone from leaving.
    actingAsStaff($this->owner)->postJson('/api/invoices', ['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'items' => [['description' => 'Visit', 'unit_price_minor' => 50000]]])->assertCreated();
    inTenant($this->tenant, fn () => SalaryStructure::query()->create(['user_id' => $therapist->id, 'basic_minor' => 100, 'effective_from' => '2026-01-01', 'bank_account' => '1234567890', 'tax_id' => 'ABCDE1234F']));
    $disk = Storage::disk(config('filesystems.private_disk'));
    $disk->put("tenants/{$this->tenant->id}/branding/logo.png", 'x');

    actingAsStaff($this->owner)->getJson('/api/settings/clinic/closure')->assertOk()->assertJsonPath('data.immediate', true);
    closeClinic()->assertOk()->assertJsonPath('data.closed', true);

    $tenant = $this->tenant->refresh();
    expect($tenant->status)->toBe(TenantStatus::Closed)->and($tenant->closed_at)->not->toBeNull()
        ->and([$tenant->email, $tenant->phone, $tenant->settings])->each->toBeNull()
        ->and($disk->exists("tenants/{$tenant->id}/branding/logo.png"))->toBeFalse();

    inTenant($tenant, function () use ($patient, $therapist) {
        expect(Patient::query()->withTrashed()->findOrFail($patient->id)->first_name)->toBe('Erased')
            ->and(Enquiry::query()->count())->toBe(0)
            ->and(User::query()->where('is_active', true)->count())->toBe(0)
            ->and($therapist->refresh()->name)->toBe('Former staff')->and($therapist->phone)->toBeNull()
            ->and(SalaryStructure::query()->firstOrFail()->bank_account)->toBeNull();
    });

    // Nobody gets back in, and the erasure itself did not copy names into the permanent log.
    freshBrowser()->postJson('/api/auth/login', ['email' => $this->owner->email, 'password' => 'Secret123'])->assertUnprocessable();
    actingAsStaff($this->owner->refresh())->getJson('/api/auth/me')->assertForbidden()->assertJsonPath('code', 'tenant_closed');
    $logged = AuditLog::query()->withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereIn('event', ['patient_erased', 'clinic_closed'])->get()->toJson();
    expect($logged)->toContain('clinic_closed')->not->toContain('Zorbaxia')->not->toContain('Zelphira');
});

it('gives a paying clinic 30 days to change its mind before anything is erased', function () {
    markPaid($this->tenant);
    $patient = patient($this->tenant, ['first_name' => 'Anil']);

    closeClinic()->assertOk()->assertJsonPath('data.closed', false)->assertJsonPath('data.immediate', false);
    $this->travel(29)->days();
    $this->artisan('clinics:close-due')->assertSuccessful();
    expect($this->tenant->refresh()->status)->toBe(TenantStatus::Active);

    actingAsStaff($this->owner)->deleteJson('/api/settings/clinic/closure')->assertOk()->assertJsonPath('data.closes_at', null);
    $this->travel(40)->days();
    $this->artisan('clinics:close-due')->assertSuccessful();
    expect($this->tenant->refresh()->status)->toBe(TenantStatus::Active);

    closeClinic()->assertOk();
    $this->travel(31)->days();
    $this->artisan('clinics:close-due')->assertSuccessful();
    expect($this->tenant->refresh()->closed_at)->not->toBeNull()
        ->and(inTenant($this->tenant, fn () => Patient::query()->withTrashed()->findOrFail($patient->id)->first_name))->toBe('Erased');
});

it('finishes an interrupted closure on the next run and never touches another clinic', function () {
    $patient = patient($this->tenant, ['first_name' => 'Anil']);
    ['tenant' => $other, 'owner' => $otherOwner] = clinic();
    $otherPatient = patient($other, ['first_name' => 'Untouched']);
    $this->tenant->forceFill(['status' => TenantStatus::Closed, 'closure_requested_at' => now()])->save(); // stopped half way

    $this->artisan('clinics:close-due')->assertSuccessful();

    expect($this->tenant->refresh()->closed_at)->not->toBeNull()
        ->and(inTenant($this->tenant, fn () => Patient::query()->withTrashed()->findOrFail($patient->id)->first_name))->toBe('Erased')
        ->and($other->refresh()->status)->toBe(TenantStatus::Active)
        ->and(inTenant($other, fn () => $otherOwner->refresh()->is_active))->toBeTrue()
        ->and(inTenant($other, fn () => Patient::query()->findOrFail($otherPatient->id)->first_name))->toBe('Untouched');
});

it('needs the owner, their password and the clinic name', function () {
    closeClinic(staff($this->tenant, Role::Admin))->assertForbidden();
    closeClinic(overrides: ['password' => 'wrong'])->assertUnprocessable()->assertJsonValidationErrors('password');
    closeClinic(overrides: ['confirm_name' => 'Other Clinic'])->assertUnprocessable()->assertJsonValidationErrors('confirm_name');
    expect($this->tenant->refresh()->status)->toBe(TenantStatus::Active)->and($this->tenant->closure_requested_at)->toBeNull();
});

it('does not let the console reopen a closed clinic or fake a closure', function () {
    $admin = PlatformAdmin::query()->forceCreate(['name' => 'Ops', 'email' => 'ops@sysnac.test', 'password' => 'Secret123']);
    $put = fn (string $status) => freshBrowser()->actingAs($admin, 'platform')->putJson("/api/platform/tenants/{$this->tenant->id}", ['status' => $status]);

    $put('closed')->assertUnprocessable();
    closeClinic()->assertOk();
    $put('active')->assertUnprocessable();
    expect($this->tenant->refresh()->status)->toBe(TenantStatus::Closed);
});
