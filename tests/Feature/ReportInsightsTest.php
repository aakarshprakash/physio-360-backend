<?php

use App\Enums\AppointmentStatus;
use App\Enums\Role;
use App\Models\Branch;
use App\Models\PackagePlan;
use App\Services\Scheduling\BookingService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
    $this->therapist = staff($this->tenant, Role::Therapist);
    $this->patient = patient($this->tenant);
    $this->today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
});

function visitCompletedToday(string $time): int
{
    $t = test();

    return inTenant($t->tenant, function () use ($t, $time) {
        $booking = app(BookingService::class);
        $start = CarbonImmutable::parse($t->today->toDateString().' '.$time, 'Asia/Kolkata');
        $appointment = $booking->book(bookingRequest($t->patient, $t->therapist, $start, ['allowOutsideHours' => true]));
        foreach ([AppointmentStatus::CheckedIn, AppointmentStatus::Completed] as $status) {
            $appointment = $booking->transition($appointment, $status);
        }

        return $appointment->id;
    });
}

it('shows returning patients, packages sold and treatments given per therapist', function () {
    $first = visitCompletedToday('09:00');
    visitCompletedToday('11:00');

    actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", ['appointment_id' => $first, 'subjective' => 'Better', 'treatments' => ['IFT', 'Hot pack']])->assertCreated();
    actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", ['subjective' => 'Again', 'treatments' => ['IFT']])->assertCreated();

    $plan = inTenant($this->tenant, fn () => PackagePlan::query()->firstOrFail());
    $invoice = actingAsStaff($this->owner)->postJson('/api/invoices', [
        'patient_id' => $this->patient->id, 'branch_id' => $this->branch->id, 'items' => [['package_plan_id' => $plan->id]],
    ])->assertCreated()->json('data.id');
    actingAsStaff($this->owner)->postJson("/api/invoices/{$invoice}/post")->assertOk();

    $day = $this->today->toDateString();
    actingAsStaff($this->owner)->getJson("/api/reports/summary?from={$day}&to={$day}")->assertOk()
        ->assertJsonPath('data.breakdown.by_practitioner.0.id', $this->therapist->id)
        ->assertJsonPath('data.breakdown.by_practitioner.0.patients', 1)
        ->assertJsonPath('data.breakdown.by_practitioner.0.returning_patients', 1)
        ->assertJsonPath('data.breakdown.by_practitioner.0.packages_sold', 1)
        ->assertJsonPath('data.breakdown.by_treatment', [['label' => 'IFT', 'sessions' => 2], ['label' => 'Hot pack', 'sessions' => 1]])
        ->assertJsonPath('data.by_branch', []); // one branch: nothing to compare

    // A day outside the range counts nothing.
    $before = $this->today->subDays(3)->toDateString();
    actingAsStaff($this->owner)->getJson("/api/reports/summary?from={$before}&to={$before}")->assertOk()
        ->assertJsonPath('data.breakdown.by_treatment', []);
});

it('compares branches side by side when the clinic has more than one', function () {
    visitCompletedToday('09:00');
    inTenant($this->tenant, fn () => Branch::query()->create(['name' => 'Second Branch', 'code' => 'TWO']));

    $day = $this->today->toDateString();
    $rows = actingAsStaff($this->owner)->getJson("/api/reports/summary?from={$day}&to={$day}")->assertOk()->json('data.by_branch');

    expect($rows)->toHaveCount(2)
        ->and(collect($rows)->firstWhere('id', $this->branch->id)['appointments_completed'])->toBe(1)
        ->and(collect($rows)->firstWhere('name', 'Second Branch')['appointments_completed'])->toBe(0);

    // Narrowed to one branch there is nothing to compare.
    actingAsStaff($this->owner)->getJson("/api/reports/summary?from={$day}&to={$day}&branch_id={$this->branch->id}")
        ->assertJsonPath('data.by_branch', []);
});

it('lists treatments on session notes in the patient timeline', function () {
    actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", ['subjective' => 'x', 'treatments' => ['TENS']])->assertCreated();

    actingAsStaff($this->therapist)->getJson("/api/patients/{$this->patient->id}/timeline?types[]=note")->assertOk()
        ->assertJsonPath('data.0.data.treatments', ['TENS']);
});
