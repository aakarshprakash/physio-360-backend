<?php

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Models\DailySummary;
use App\Services\Billing\InvoiceService;
use App\Services\Scheduling\BookingService;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
    $this->therapist = staff($this->tenant, Role::Therapist);
    $this->patient = patient($this->tenant);
    $this->service = service($this->tenant, 'FOLLOW');
});

function paidVisitToday(): void
{
    $t = test();
    inTenant($t->tenant, function () use ($t) {
        $booking = app(BookingService::class);
        $appointment = $booking->book(bookingRequest($t->patient, $t->therapist, now('Asia/Kolkata')->startOfHour()->toImmutable(), ['allowOutsideHours' => true, 'serviceId' => $t->service->id]));
        foreach ([AppointmentStatus::CheckedIn, AppointmentStatus::Completed] as $s) {
            $appointment = $booking->transition($appointment, $s);
        }

        $invoices = app(InvoiceService::class);
        $invoice = $invoices->createDraft(['patient_id' => $t->patient->id, 'branch_id' => $t->branch->id, 'items' => [['service_id' => $t->service->id, 'appointment_id' => $appointment->id]]], $t->owner->id);
        $invoices->post($invoice, $t->owner->id);
        $invoices->recordPayment($invoice->refresh(), 50000, PaymentMethod::Upi);
    });
}

it('summarises revenue, appointments and outstanding balances', function () {
    paidVisitToday();
    $today = now('Asia/Kolkata')->toDateString();

    actingAsStaff($this->owner)->getJson("/api/reports/summary?from={$today}&to={$today}")->assertOk()
        ->assertJsonPath('data.totals.invoiced_minor', 80000)
        ->assertJsonPath('data.totals.collected_minor', 50000)
        ->assertJsonPath('data.totals.appointments_completed', 1)
        ->assertJsonPath('data.breakdown.by_service.0.label', 'Follow-up Session')
        ->assertJsonPath('data.breakdown.by_practitioner.0.revenue_minor', 80000)
        ->assertJsonPath('data.aging.0.amount_minor', 30000);
});

it('shows dashboard KPIs for today', function () {
    paidVisitToday();

    actingAsStaff($this->owner)->getJson('/api/dashboard')->assertOk()
        ->assertJsonPath('data.kpis.today_appointments.value', 1)
        ->assertJsonPath('data.kpis.revenue_month_minor.value', 50000)
        ->assertJsonPath('data.kpis.pending_payments.count', 1)
        ->assertJsonPath('data.kpis.pending_payments.amount_minor', 30000)
        ->assertJsonCount(1, 'data.today')
        ->assertJsonCount(14, 'data.revenue_trend');
});

it('materialises daily summaries on schedule and lazily for past days', function () {
    paidVisitToday();

    Artisan::call('reports:summarize', ['--days' => 3]);

    inTenant($this->tenant, function () {
        expect(DailySummary::query()->count())->toBe(3)
            ->and((int) DailySummary::query()->where('date', now('Asia/Kolkata')->toDateString())->value('collected_minor'))->toBe(50000);
    });
});

it('exports CSV safely', function () {
    patient($this->tenant, ['first_name' => '=HYPERLINK("http://evil")']);

    $csv = actingAsStaff($this->owner)->get('/api/exports/patients')->assertOk()->streamedContent();

    expect($csv)->toStartWith("\xEF\xBB\xBFMRN,")
        ->toContain("'=HYPERLINK")
        ->and(substr_count($csv, "\n"))->toBe(3);

    $this->assertDatabaseHas('audit_logs', ['tenant_id' => $this->tenant->id, 'event' => 'exported']);
});

it('exports reports as Excel and PDF', function () {
    paidVisitToday();
    patient($this->tenant, ['first_name' => '=SUM(A1)']);

    $xlsx = actingAsStaff($this->owner)->get('/api/reports/export?format=xlsx')->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->streamedContent();
    expect(substr($xlsx, 0, 2))->toBe('PK'); // a zip, as xlsx files are

    $pdf = actingAsStaff($this->owner)->get('/api/reports/export?format=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
    expect(substr($pdf, 0, 5))->toBe('%PDF-');

    $patients = actingAsStaff($this->owner)->get('/api/exports/patients?format=xlsx')->assertOk()->streamedContent();
    $zip = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($zip, $patients);
    $archive = new ZipArchive;
    $archive->open($zip);
    $sheet = $archive->getFromName('xl/worksheets/sheet1.xml');
    expect($sheet)->toContain('<t>=SUM(A1)</t>')->not->toContain('<f>');
    $archive->close();
    unlink($zip);

    actingAsStaff($this->owner)->get('/api/exports/invoices?format=pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    actingAsStaff($this->owner)->getJson('/api/exports/invoices?format=docx')->assertUnprocessable();
});

it('manages services with integer prices and validates colours', function () {
    $id = actingAsStaff($this->owner)->postJson('/api/settings/services', [
        'name' => 'Cupping', 'duration_minutes' => 30, 'price_minor' => 70000, 'tax_rate_bp' => 1800, 'color' => '#AABBCC',
    ])->assertCreated()->json('data.id');

    actingAsStaff($this->owner)->putJson("/api/settings/services/{$id}", ['color' => 'red'])->assertJsonValidationErrors('color');
    actingAsStaff($this->owner)->putJson("/api/settings/services/{$id}", ['is_active' => false])->assertOk();
    actingAsStaff($this->owner)->getJson('/api/settings/services')->assertJsonMissing(['name' => 'Cupping']);
});

it('stores payment gateway secrets write-only and encrypted', function () {
    actingAsStaff($this->owner)->putJson('/api/settings/clinic', ['razorpay' => ['key_id' => 'rzp_live_1', 'key_secret' => 'very-secret', 'webhook_secret' => 'wh']])
        ->assertOk()->assertJsonPath('data.online_payments_enabled', true)->assertJsonMissing(['key_secret' => 'very-secret']);

    expect(DB::table('tenants')->where('id', $this->tenant->id)->value('gateway_credentials'))->not->toContain('very-secret');
});

it('adds staff with roles and branch access, protecting the last owner', function () {
    Notification::fake();

    $res = actingAsStaff($this->owner)->postJson('/api/staff', [
        'name' => 'Dr. New', 'email' => 'new@example.test', 'role' => 'therapist', 'branch_ids' => [$this->branch->id], 'is_practitioner' => true,
    ])->assertCreated()->assertJsonPath('data.roles', ['therapist']);

    $admin = staff($this->tenant, Role::Admin);
    actingAsStaff($admin)->postJson('/api/staff', [
        'name' => 'Sneaky', 'email' => 'sneaky@example.test', 'role' => 'owner', 'branch_ids' => [$this->branch->id],
    ])->assertUnprocessable()->assertJsonPath('code', 'owner_only');

    actingAsStaff($this->owner)->putJson("/api/staff/{$this->owner->id}", ['is_active' => false])->assertUnprocessable()->assertJsonPath('code', 'self_deactivation');
    actingAsStaff($this->owner)->putJson("/api/staff/{$this->owner->id}", ['role' => 'admin'])->assertUnprocessable()->assertJsonPath('code', 'last_owner');
});

it('replaces working hours and rejects overlaps', function () {
    $hours = [['branch_id' => $this->branch->id, 'weekday' => 1, 'start_time' => '08:00', 'end_time' => '12:00']];

    actingAsStaff($this->owner)->putJson("/api/staff/{$this->therapist->id}/working-hours", ['hours' => $hours])->assertOk()->assertJsonCount(1, 'data');
    actingAsStaff($this->owner)->putJson("/api/staff/{$this->therapist->id}/working-hours", ['hours' => [...$hours, ['branch_id' => $this->branch->id, 'weekday' => 1, 'start_time' => '11:00', 'end_time' => '13:00']]])
        ->assertUnprocessable()->assertJsonPath('code', 'invalid_hours');
});

it('works a past day out again when a late change lands on it', function () {
    $day = now('Asia/Kolkata')->subDays(5)->startOfDay()->toImmutable();
    $date = $day->toDateString();
    $this->travelTo($day->setTime(9, 0));
    $appointment = inTenant($this->tenant, fn () => app(BookingService::class)->book(bookingRequest($this->patient, $this->therapist, $day->setTime(11, 0), ['allowOutsideHours' => true, 'serviceId' => $this->service->id])));
    $this->travelBack();

    $totals = fn () => actingAsStaff($this->owner)->getJson("/api/reports/summary?from={$date}&to={$date}")->assertOk()->json('data.totals');
    expect($totals())->toMatchArray(['appointments_no_show' => 0, 'invoiced_minor' => 0, 'collected_minor' => 0])
        ->and(inTenant($this->tenant, fn () => DailySummary::query()->where('date', $date)->exists()))->toBeTrue();

    // A late no-show, a bill posted with that issue date, and a payment entered afterwards for that day.
    inTenant($this->tenant, fn () => app(BookingService::class)->transition($appointment, AppointmentStatus::NoShow));
    $invoiceId = actingAsStaff($this->owner)->postJson('/api/invoices', [
        'patient_id' => $this->patient->id, 'branch_id' => $this->branch->id, 'items' => [['service_id' => $this->service->id]],
    ])->assertCreated()->json('data.id');
    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoiceId}/post", ['issue_date' => $date])->assertOk();
    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoiceId}/payments", ['amount_minor' => 20000, 'method' => 'cash', 'received_at' => $date])->assertCreated();

    expect($totals())->toMatchArray(['appointments_no_show' => 1, 'invoiced_minor' => 80000, 'collected_minor' => 20000]);

    // A credit note on that older bill.
    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoiceId}/credit-notes", ['amount_minor' => 10000, 'reason' => 'Goodwill'])->assertOk();
    expect($totals()['invoiced_minor'])->toBe(70000);
});
