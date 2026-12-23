<?php

use App\Enums\AppointmentStatus;
use App\Enums\Role;
use App\Models\Appointment;
use App\Services\Scheduling\BookingService;
use Carbon\CarbonImmutable;

// Reports keep one stored total per past day. Anything that changes a past day must show at once.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-17 12:00', 'Asia/Kolkata'));
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
    $this->patient = patient($this->tenant);
    $this->day = '2026-06-07'; // older than the two days the hourly job refreshes
    reportTotals(); // stores the day as empty
});

/** @return array<string, int> */
function reportTotals(): array
{
    $day = test()->day;

    return actingAsStaff(test()->owner)->getJson("/api/reports/summary?from={$day}&to={$day}")->assertOk()->json('data.totals');
}

function backdatedInvoice(): int
{
    $t = test();
    $id = actingAsStaff($t->owner)->postJson('/api/invoices', [
        'patient_id' => $t->patient->id, 'branch_id' => $t->branch->id, 'issue_date' => $t->day, 'items' => [['service_id' => service($t->tenant)->id]],
    ])->assertCreated()->json('data.id');
    $t->postJson("/api/invoices/{$id}/post", ['issue_date' => $t->day])->assertOk()->assertJsonPath('data.issue_date', $t->day);

    return $id;
}

it('shows a backdated invoice and payment at once', function () {
    $id = backdatedInvoice();
    $this->postJson("/api/invoices/{$id}/payments", ['amount_minor' => 50_000, 'method' => 'cash', 'received_at' => $this->day.'T10:00:00+05:30'])->assertCreated();

    expect(reportTotals())->toMatchArray(['invoiced_minor' => 80_000, 'collected_minor' => 50_000]);
});

it('takes credit notes off what was invoiced, in every figure', function () {
    $id = backdatedInvoice();
    expect(reportTotals()['invoiced_minor'])->toBe(80_000);

    $this->postJson("/api/invoices/{$id}/credit-notes", ['amount_minor' => 20_000, 'reason' => 'Discount agreed later'])->assertOk();
    expect(reportTotals()['invoiced_minor'])->toBe(60_000);
    $this->getJson("/api/reports/summary?from={$this->day}&to={$this->day}")->assertJsonPath('data.breakdown.by_service.0.amount_minor', 60_000);

    $this->postJson("/api/invoices/{$id}/credit-notes", ['amount_minor' => 60_000, 'reason' => 'Cancelled'])->assertOk();
    expect(reportTotals()['invoiced_minor'])->toBe(0);
});

it('drops a voided invoice from its day', function () {
    $id = backdatedInvoice();
    reportTotals();
    $this->postJson("/api/invoices/{$id}/void", ['reason' => 'Wrong patient'])->assertOk();

    expect(reportTotals()['invoiced_minor'])->toBe(0);
});

it('counts a visit completed days later', function () {
    $therapist = staff($this->tenant, Role::Therapist);
    $appointment = inTenant($this->tenant, fn () => app(BookingService::class)->book(
        bookingRequest($this->patient, $therapist, CarbonImmutable::parse($this->day.' 23:30', 'Asia/Kolkata'), ['allowOutsideHours' => true, 'allowHoliday' => true]),
    ));
    expect(reportTotals())->toMatchArray(['appointments_total' => 1, 'appointments_completed' => 0]);

    inTenant($this->tenant, fn () => Appointment::query()->findOrFail($appointment->id)->forceFill(['status' => AppointmentStatus::Completed])->save());
    expect(reportTotals()['appointments_completed'])->toBe(1);
});
