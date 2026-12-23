<?php

use App\Enums\PackageStatus;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Exercise;
use App\Models\ExerciseLog;
use App\Models\Feedback;
use App\Models\Invoice;
use App\Models\LeaveType;
use App\Models\Message;
use App\Models\OnlineBooking;
use App\Models\PackagePlan;
use App\Models\Patient;
use App\Models\PatientPackage;
use App\Models\PaymentLink;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TreatmentPlan;
use App\Services\Billing\InvoiceService;
use App\Services\Scheduling\BookingService;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\Tenancy\ClinicClosure;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;

/* Regressions found by the pre-launch review: access, money, and one clinic's fault reaching another. */

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
});

/** A second branch with its own patient, and a receptionist who works only at the first one. */
function otherBranchPatient(object $t): array
{
    $other = inTenant($t->tenant, fn () => Branch::query()->create(['name' => 'Second', 'code' => 'SEC']));

    return [
        'branch' => $other,
        'patient' => patient($t->tenant, ['first_name' => 'Hidden', 'primary_branch_id' => $other->id]),
        'desk' => staff($t->tenant, Role::Receptionist, branches: [$t->branch->id]),
    ];
}

/** Posts an invoice through the real service. */
function postedInvoice(object $t, Patient $patient, array $item = ['description' => 'Visit', 'unit_price_minor' => 5000])
{
    return inTenant($t->tenant, function () use ($t, $patient, $item) {
        $service = app(InvoiceService::class);

        return $service->post($service->createDraft(['patient_id' => $patient->id, 'branch_id' => $t->branch->id, 'items' => [$item]], $t->owner->id), $t->owner->id);
    });
}

function packageItem(Tenant $tenant): array
{
    return inTenant($tenant, fn () => ['package_plan_id' => PackagePlan::query()->firstOr(
        fn () => PackagePlan::query()->create(['name' => 'Ten', 'sessions_count' => 10, 'validity_days' => 90, 'price_minor' => 100])
    )->id]);
}

/** Puts a clinic on its own monthly plan. */
function onPlan(Tenant $tenant, array $attributes = []): SubscriptionPlan
{
    $plan = SubscriptionPlan::query()->create($attributes + ['name' => 'Paid', 'code' => 'paid-test', 'price_minor' => 100_000, 'billing_cycle' => 'monthly']);
    inTenant($tenant, fn () => app(SubscriptionService::class)->assign($tenant, $plan, null));

    return $plan;
}

function clinicSettings(Tenant $tenant, array $settings): void
{
    $tenant->forceFill(['settings' => array_replace($tenant->settings ?? [], $settings)])->save();
}

// ---- Access -----------------------------------------------------------------

it('does not let staff reach another branch\'s patient by booking or billing them', function () {
    ['patient' => $hidden, 'desk' => $desk] = otherBranchPatient($this);
    $therapist = staff($this->tenant, Role::Therapist);

    actingAsStaff($desk)->postJson('/api/appointments', [
        'patient_id' => $hidden->id, 'practitioner_id' => $therapist->id, 'branch_id' => $this->branch->id,
        'local_start' => nextWorkday('10:00')->format('Y-m-d\TH:i'),
    ])->assertForbidden();
    actingAsStaff($desk)->postJson('/api/invoices', [
        'patient_id' => $hidden->id, 'branch_id' => $this->branch->id, 'items' => [['description' => 'Visit', 'unit_price_minor' => 100]],
    ])->assertForbidden();
    actingAsStaff($desk)->getJson("/api/patients/{$hidden->id}")->assertForbidden();
});

it('does not let a draft invoice be moved to a branch or patient out of reach', function () {
    ['patient' => $hidden, 'branch' => $other, 'desk' => $desk] = otherBranchPatient($this);
    $mine = patient($this->tenant);
    $id = actingAsStaff($desk)->postJson('/api/invoices', [
        'patient_id' => $mine->id, 'branch_id' => $this->branch->id, 'items' => [['description' => 'Visit', 'unit_price_minor' => 100]],
    ])->assertCreated()->json('data.id');

    actingAsStaff($desk)->putJson("/api/invoices/{$id}", ['patient_id' => $hidden->id])->assertForbidden();
    actingAsStaff($desk)->putJson("/api/invoices/{$id}", ['branch_id' => $other->id])->assertForbidden();
});

it('refuses an invoice line for another patient\'s appointment', function () {
    $patient = patient($this->tenant);
    $stranger = patient($this->tenant);
    $therapist = staff($this->tenant, Role::Therapist);
    $visit = inTenant($this->tenant, fn () => app(BookingService::class)->book(bookingRequest($stranger, $therapist, nextWorkday('11:00'))));

    actingAsStaff($this->owner)->postJson('/api/invoices', [
        'patient_id' => $patient->id, 'branch_id' => $this->branch->id,
        'items' => [['description' => 'Visit', 'unit_price_minor' => 100, 'appointment_id' => $visit->id]],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.0.appointment_id');
});

it('links an online booking only to a patient the front desk may see or who has the same phone', function () {
    ['patient' => $hidden, 'desk' => $desk] = otherBranchPatient($this);
    $booking = inTenant($this->tenant, fn () => OnlineBooking::query()->create([
        'reference' => 'BK-TEST02', 'branch_id' => $this->branch->id, 'service_id' => service($this->tenant)->id, 'practitioner_id' => staff($this->tenant, Role::Therapist)->id,
        'requested_start' => nextWorkday('10:00')->utc(), 'duration_minutes' => 30, 'name' => 'Someone Else', 'phone' => '+91 98470 22222', 'source' => 'link',
    ]));

    actingAsStaff($desk)->postJson("/api/online-bookings/{$booking->id}/confirm", ['patient_id' => $hidden->id])->assertForbidden();
    expect(inTenant($this->tenant, fn () => $booking->refresh()->status))->toBe('pending');
});

it('keeps administrators from changing or deactivating an owner', function () {
    $admin = staff($this->tenant, Role::Admin);
    $second = staff($this->tenant, Role::Owner);

    actingAsStaff($admin)->putJson("/api/staff/{$second->id}", ['is_active' => false])->assertUnprocessable()->assertJsonPath('code', 'owner_only');
    actingAsStaff($admin)->putJson("/api/staff/{$second->id}", ['name' => 'Renamed'])->assertUnprocessable();
    // 0 is a valid boolean too, and must not slip past the last-owner and self rules.
    actingAsStaff($second)->putJson("/api/staff/{$second->id}", ['is_active' => 0])->assertUnprocessable()->assertJsonPath('code', 'self_deactivation');
});

it('enforces a required password change on the server, not only on the screen', function () {
    $this->owner->forceFill(['must_change_password' => true])->save();

    actingAsStaff($this->owner)->getJson('/api/patients')->assertForbidden()->assertJsonPath('code', 'password_change_required');
    actingAsStaff($this->owner)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.must_change_password', true);
    actingAsStaff($this->owner)->putJson('/api/auth/password', [
        'current_password' => 'Secret123', 'password' => 'N3w-Secret-99', 'password_confirmation' => 'N3w-Secret-99',
    ])->assertOk();
    actingAsStaff($this->owner->fresh())->getJson('/api/patients')->assertOk();
});

it('limits password guessing per account even when the address keeps changing', function () {
    config(['app.proxy_secret' => 'shared-secret']);
    $statuses = collect(range(1, 101))->map(fn (int $i) => freshBrowser()->withHeaders(['X-Forwarded-For' => "10.1.0.{$i}", 'X-Proxy-Secret' => 'shared-secret'])
        ->postJson('/api/auth/login', ['email' => $this->owner->email, 'password' => 'wrong'])->status());

    expect($statuses->take(100)->unique()->all())->toBe([422])->and($statuses->last())->toBe(429);
});

it('ignores a forwarded address that did not come through our own proxy', function () {
    config(['app.proxy_secret' => 'shared-secret']);
    Route::get('/api/_ip', fn () => response()->json(['ip' => request()->ip()]));

    freshBrowser()->withHeaders(['X-Forwarded-For' => '203.0.113.9'])->getJson('/api/_ip')->assertJsonPath('ip', '127.0.0.1');
    freshBrowser()->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Proxy-Secret' => 'shared-secret'])->getJson('/api/_ip')->assertJsonPath('ip', '203.0.113.9');
});

it('never trusts a forwarded address when no proxy secret is configured', function () {
    config(['app.proxy_secret' => '']);
    Route::get('/api/_ip', fn () => response()->json(['ip' => request()->ip()]));

    freshBrowser()->withHeaders(['X-Forwarded-For' => '203.0.113.9'])->getJson('/api/_ip')->assertJsonPath('ip', '127.0.0.1');
    freshBrowser()->withHeaders(['X-Forwarded-For' => '203.0.113.9', 'X-Proxy-Secret' => ''])->getJson('/api/_ip')->assertJsonPath('ip', '127.0.0.1');
});

it('caps how many messages a trial clinic can send in a day', function () {
    config(['physio.messaging.trial_daily_limit' => 2]);
    $this->tenant->forceFill(['plan' => 'trial', 'trial_ends_at' => now()->addDays(5)])->save();
    $ids = collect(range(1, 3))->map(fn () => patient($this->tenant)->id);
    $send = fn (array $to) => actingAsStaff($this->owner)->postJson('/api/messages', ['channel' => 'email', 'patient_ids' => $to, 'body' => 'Hello']);

    $send([$ids[0], $ids[1]])->assertCreated();
    $send([$ids[2]])->assertUnprocessable()->assertJsonPath('code', 'message_limit');
    expect(inTenant($this->tenant, fn () => Message::query()->count()))->toBe(2);
});

// ---- Money ------------------------------------------------------------------

it('reports, instead of losing, a payment that arrives for a void invoice', function () {
    Exceptions::fake();
    $this->tenant->forceFill(['gateway_credentials' => ['razorpay' => ['key_id' => 'k', 'key_secret' => 's', 'webhook_secret' => 'whsec']]])->save();
    $invoice = postedInvoice($this, patient($this->tenant));
    inTenant($this->tenant, function () use ($invoice) {
        PaymentLink::query()->create(['invoice_id' => $invoice->id, 'gateway' => 'razorpay', 'gateway_link_id' => 'plink_1', 'short_url' => 'https://x.test', 'amount_minor' => 5000, 'status' => 'created']);
        app(InvoiceService::class)->void($invoice, 'Mistake', $this->owner->id);
    });
    $event = ['event' => 'payment_link.paid', 'payload' => ['payment_link' => ['entity' => ['id' => 'plink_1']], 'payment' => ['entity' => ['id' => 'pay_77', 'amount' => 5000]]]];

    freshBrowser()->postJson("/api/webhooks/razorpay/{$this->tenant->slug}", $event, ['X-Razorpay-Signature' => hash_hmac('sha256', json_encode($event), 'whsec')])->assertStatus(202);

    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'pay_77'));
});

it('does not let staff adjust a package of a patient in a branch they cannot see', function () {
    ['patient' => $hidden, 'desk' => $desk] = otherBranchPatient($this);
    inTenant($this->tenant, fn () => $desk->givePermissionTo('billing.void'));
    $packageOf = fn (Patient $p) => inTenant($this->tenant, function () use ($p) {
        postedInvoice($this, $p, packageItem($this->tenant));

        return PatientPackage::query()->where('patient_id', $p->id)->firstOrFail();
    });
    $adjust = fn (PatientPackage $package) => actingAsStaff($desk)->postJson("/api/packages/{$package->id}/adjust", ['sessions' => 1, 'note' => 'Goodwill']);

    $adjust($packageOf($hidden))->assertForbidden();
    expect($adjust($packageOf(patient($this->tenant)))->status())->not->toBe(403); // a patient of their own branch
});

it('does not bring a cancelled package back to life through an adjustment', function () {
    $patient = patient($this->tenant);
    $invoice = postedInvoice($this, $patient, packageItem($this->tenant));
    $package = inTenant($this->tenant, function () use ($invoice, $patient) {
        app(InvoiceService::class)->void($invoice, 'Mistake', $this->owner->id);

        return PatientPackage::query()->where('patient_id', $patient->id)->firstOrFail();
    });

    actingAsStaff($this->owner)->postJson("/api/packages/{$package->id}/adjust", ['sessions' => 5, 'note' => 'Oops'])->assertUnprocessable()->assertJsonPath('code', 'package_closed');
    inTenant($this->tenant, fn () => expect($package->refresh()->status)->toBe(PackageStatus::Cancelled)->and($package->balance())->toBe(0));
});

it('expires packages past their date and writes the unused sessions off', function () {
    $patient = patient($this->tenant);
    postedInvoice($this, $patient, packageItem($this->tenant));

    $this->travel(400)->days();
    $this->artisan('packages:expire')->assertSuccessful();

    inTenant($this->tenant, function () use ($patient) {
        $package = PatientPackage::query()->where('patient_id', $patient->id)->firstOrFail();
        expect($package->status)->toBe(PackageStatus::Expired)->and($package->balance())->toBe(0);
    });
});

it('does not give add-ons away after the paid term has ended', function () {
    onPlan($this->tenant);
    $this->travel(33)->days(); // past the end date, inside the grace period

    actingAsStaff($this->owner)->postJson('/api/subscription/quote', ['kind' => 'addons', 'addons' => ['seat' => 1]])
        ->assertUnprocessable()->assertJsonPath('code', 'term_ended');
});

it('does not throw away a bank transfer that is waiting to be checked', function () {
    $plan = onPlan($this->tenant);
    $id = actingAsStaff($this->owner)->postJson('/api/subscription/orders', ['plan_id' => $plan->id, 'method' => 'manual', 'reference' => 'UTR1'])->assertCreated()->json('data.id');
    config(['services.sysnac_razorpay.key_id' => 'k', 'services.sysnac_razorpay.key_secret' => 's']);

    actingAsStaff($this->owner)->postJson('/api/subscription/orders', ['plan_id' => $plan->id, 'method' => 'online'])->assertUnprocessable()->assertJsonPath('code', 'transfer_under_review');
    expect(inTenant($this->tenant, fn () => SubscriptionOrder::query()->findOrFail($id)->status))->toBe('pending');

    // Money may be on its way, so closing the account waits out the grace period as well.
    expect(app(ClinicClosure::class)->hasEverPaid($this->tenant))->toBeTrue();
});

it('pays a mid-month joiner only from their first day, and counts a day off once', function () {
    $month = CarbonImmutable::parse('2026-06-01', 'Asia/Kolkata');
    $this->travelTo($month->endOfMonth()->setTime(20, 0));
    $joiner = staff($this->tenant, Role::Therapist, ['joined_on' => '2026-06-16']);
    $salary = ['basic_minor' => 26_000_00, 'allowances' => [], 'deductions' => [], 'effective_from' => '2026-06-01'];
    actingAsStaff($this->owner)->putJson("/api/payroll/salaries/{$joiner->id}", $salary)->assertOk();

    // Unpaid leave, and also marked absent on the same day: one day lost, not two.
    $type = inTenant($this->tenant, fn () => LeaveType::query()->where('code', 'LOP')->value('id'));
    $leave = actingAsStaff($joiner)->postJson('/api/leave-requests', ['leave_type_id' => $type, 'start_date' => '2026-06-24', 'end_date' => '2026-06-24'])->json('data.id');
    actingAsStaff($this->owner)->postJson("/api/leave-requests/{$leave}/approve")->assertOk();
    actingAsStaff($this->owner)->postJson('/api/attendance', ['user_id' => $joiner->id, 'work_date' => '2026-06-24', 'status' => 'absent'])->assertOk();

    $slip = collect(actingAsStaff($this->owner)->postJson('/api/payroll/runs', ['period' => '2026-06'])->assertCreated()->json('data.payslips'))->firstWhere('user.id', $joiner->id);

    // June 2026 has 26 working days (Sundays off); 13 of them from the 16th.
    expect($slip['lop_days'])->toEqual(1)->and($slip['paid_days'])->toEqual(12)->and($slip['net_minor'])->toBe(12_000_00);
});

it('does not send patients reminders for bills their insurer owes', function () {
    $patient = patient($this->tenant);
    clinicSettings($this->tenant, ['payment_reminders' => ['enabled' => true, 'channel' => 'email', 'days_after_due' => [1]]]);
    postedInvoice($this, $patient);
    inTenant($this->tenant, fn () => postedInvoice($this, $patient)->forceFill(['payer_type' => 'insurance'])->saveQuietly());

    $this->travel(1)->days();
    $this->artisan('invoices:send-payment-reminders --force')->assertSuccessful();

    expect(inTenant($this->tenant, fn () => Message::query()->where('purpose', 'payment_reminder')->count()))->toBe(1);
});

// ---- Scheduling -------------------------------------------------------------

it('reminds patients, and one failed email does not stop the rest or get lost', function () {
    $therapist = staff($this->tenant, Role::Therapist);
    $visits = collect([patient($this->tenant), patient($this->tenant)])->map(fn (Patient $p, int $i) => inTenant($this->tenant,
        fn () => app(BookingService::class)->book(bookingRequest($p, $therapist, nextWorkday('10:00')->addHours($i)))));
    inTenant($this->tenant, fn () => Patient::query()->findOrFail($visits[0]->patient_id)->forceFill(['email' => 'not an address'])->saveQuietly());
    $this->travelTo(nextWorkday('08:00'));
    Exceptions::fake();

    $this->artisan('appointments:send-reminders')->assertSuccessful();

    $reminded = fn (int $i) => inTenant($this->tenant, fn () => Appointment::query()->findOrFail($visits[$i]->id)->reminder_sent_at);
    expect($reminded(0))->toBeNull()->and($reminded(1))->not->toBeNull(); // the failed one is tried again on the next run
    Exceptions::assertReportedCount(1);
});

it('applies the plan\'s monthly appointment limit to a series too', function () {
    onPlan($this->tenant, ['max_appointments_per_month' => 2]);
    $this->travelTo(CarbonImmutable::parse('2026-06-01 08:00', 'Asia/Kolkata'));

    actingAsStaff($this->owner)->postJson('/api/appointments', [
        'patient_id' => patient($this->tenant)->id, 'practitioner_id' => staff($this->tenant, Role::Therapist)->id, 'branch_id' => $this->branch->id,
        'local_start' => '2026-06-02T10:00', 'recurrence' => ['weekdays' => [2], 'count' => 4],
    ])->assertUnprocessable()->assertJsonPath('code', 'plan_limit_reached');
    expect(inTenant($this->tenant, fn () => Appointment::query()->count()))->toBe(0);
});

it('keeps an instant booking as a request when the plan is full, without telling the visitor why', function () {
    onPlan($this->tenant, ['max_appointments_per_month' => 0]);
    staff($this->tenant, Role::Therapist);
    clinicSettings($this->tenant, ['online_booking' => ['mode' => 'instant']]);
    $base = "/api/public/clinics/{$this->tenant->slug}/booking";
    $where = ['branch_id' => $this->branch->id, 'service_id' => service($this->tenant)->id];
    $start = freshBrowser()->getJson("{$base}/slots?".http_build_query($where + ['date' => nextWorkday()->toDateString()]))->json('data.0.local_start');

    $response = freshBrowser()->postJson($base, $where + ['local_start' => $start, 'name' => 'Visitor One', 'phone' => '+91 98470 22222', 'consent' => true])
        ->assertCreated()->assertJsonPath('data.status', 'pending');
    expect($response->getContent())->not->toContain('plan');
});

it('counts waiting online bookings without loading them', function () {
    inTenant($this->tenant, fn () => OnlineBooking::query()->create([
        'reference' => 'BK-TEST01', 'branch_id' => $this->branch->id, 'service_id' => service($this->tenant)->id, 'practitioner_id' => staff($this->tenant, Role::Therapist)->id,
        'requested_start' => now()->addDay(), 'duration_minutes' => 30, 'name' => 'A', 'phone' => '+91 98470 22222', 'source' => 'link',
    ]));

    actingAsStaff($this->owner)->getJson('/api/online-bookings?count_only=1')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.counts.pending', 1);
    actingAsStaff($this->owner)->getJson('/api/online-bookings')->assertOk()->assertJsonCount(1, 'data');
});

// ---- Privacy ----------------------------------------------------------------

it('erases what a patient typed into feedback and exercise logs', function () {
    $patient = patient($this->tenant);
    $therapist = staff($this->tenant, Role::Therapist);
    $visit = inTenant($this->tenant, fn () => app(BookingService::class)->book(bookingRequest($patient, $therapist, nextWorkday('11:00'))));
    inTenant($this->tenant, function () use ($patient, $therapist, $visit) {
        $visit->forceFill(['status' => 'completed'])->saveQuietly();
        Feedback::query()->create(['patient_id' => $patient->id, 'appointment_id' => $visit->id, 'practitioner_id' => $therapist->id, 'rating' => 5, 'comment' => 'I am Zorba from Kochi']);
        $plan = TreatmentPlan::query()->create(['patient_id' => $patient->id, 'practitioner_id' => $therapist->id, 'title' => 'Knee', 'start_date' => now()->toDateString()]);
        $exercise = $plan->exercises()->create(['exercise_id' => Exercise::query()->value('id')]);
        ExerciseLog::query()->create(['patient_id' => $patient->id, 'treatment_plan_exercise_id' => $exercise->id, 'performed_on' => now()->toDateString(), 'notes' => 'My daughter helped']);
        // Posted and settled: the database locks its figures, but not the note.
        $service = app(InvoiceService::class);
        $invoice = $service->post($service->createDraft(['patient_id' => $patient->id, 'branch_id' => $this->branch->id, 'notes' => 'For Zorba', 'items' => [['description' => 'Visit', 'unit_price_minor' => 5000]]], $this->owner->id), $this->owner->id);
        $service->recordPayment($invoice, 5000, PaymentMethod::Cash);
        expect($invoice->refresh()->notes)->toBe('For Zorba');
    });

    actingAsStaff($this->owner)->postJson("/api/patients/{$patient->id}/erase", ['reason' => 'Asked by the patient', 'confirm_mrn' => $patient->mrn])->assertOk();

    inTenant($this->tenant, fn () => expect(Feedback::query()->firstOrFail()->comment)->toBeNull()
        ->and(ExerciseLog::query()->firstOrFail()->notes)->toBeNull()
        ->and(Invoice::query()->firstOrFail()->notes)->toBeNull());
});

it('allows other sites only the public endpoints and the sign-up check, never with credentials', function () {
    $origin = ['Origin' => 'https://www.physio-site.example'];

    $this->getJson('/api/auth/signup', $origin)->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');

    $this->withHeaders($origin + ['Access-Control-Request-Method' => 'POST'])
        ->options('/api/public/clinics/demo/enquiries')
        ->assertHeader('Access-Control-Allow-Origin', '*');

    $this->getJson('/api/auth/me', $origin)->assertHeaderMissing('Access-Control-Allow-Origin');
});
