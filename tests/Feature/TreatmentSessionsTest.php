<?php

use App\Enums\Role;
use App\Models\ClinicalNote;
use App\Models\LeaveType;
use App\Services\Scheduling\BookingService;
use Carbon\CarbonImmutable;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner, 'branch' => $this->branch] = clinic();
    $this->therapist = staff($this->tenant, Role::Therapist);
    $this->desk = staff($this->tenant, Role::Receptionist);
    $this->patient = patient($this->tenant);
});

function activePlan(object $t, array $data = []): int
{
    return actingAsStaff($t->therapist)->postJson("/api/patients/{$t->patient->id}/treatment-plans", array_merge([
        'title' => 'Knee rehab', 'goals' => 'Climb stairs pain-free', 'start_date' => now()->toDateString(),
        'duration_weeks' => 4, 'frequency_per_week' => 2, 'status' => 'active',
    ], $data))->assertCreated()->json('data.id');
}

it('links sessions to the active plan, numbers them and records treatments', function () {
    $planId = activePlan($this);

    actingAsStaff($this->therapist)->getJson("/api/treatment-plans/{$planId}")->assertOk()
        ->assertJsonPath('data.planned_sessions', 8)->assertJsonPath('data.sessions_done', 0);

    foreach ([6, 4] as $pain) {
        actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", [
            'subjective' => 'Better', 'pain_score' => $pain, 'treatments' => ['IFT', 'Manual therapy'],
        ])->assertCreated()->assertJsonPath('data.treatment_plan_id', $planId)->assertJsonPath('data.treatments', ['IFT', 'Manual therapy']);
    }

    $notes = actingAsStaff($this->therapist)->getJson("/api/patients/{$this->patient->id}/notes")->assertOk()->json('data');
    expect(collect($notes)->pluck('session_number')->sort()->values()->all())->toBe([1, 2]);

    actingAsStaff($this->therapist)->getJson("/api/treatment-plans/{$planId}")->assertJsonPath('data.sessions_done', 2);

    // The common list plus what this clinic has used.
    $options = actingAsStaff($this->therapist)->getJson('/api/treatment-options')->assertOk()->json('data');
    expect($options)->toContain('IFT')->toContain('Manual therapy');

    actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", ['treatments' => ['IFT', 'IFT']])->assertUnprocessable();
});

it('keeps old signatures valid and covers treatments in new ones', function () {
    $planId = activePlan($this);
    $id = actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", [
        'subjective' => 'Stiff', 'treatments' => ['Ultrasound'], 'sign' => true,
    ])->assertCreated()->assertJsonPath('data.status', 'signed')->json('data.id');

    $note = inTenant($this->tenant, fn () => ClinicalNote::query()->findOrFail($id));
    expect($note->content_hash)->toBe($note->computeHash());

    $plain = actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", [
        'subjective' => 'No plan', 'treatment_plan_id' => null, 'sign' => true,
    ])->assertCreated()->json('data.id');
    $old = inTenant($this->tenant, fn () => ClinicalNote::query()->findOrFail($plain));
    expect($old->treatment_plan_id)->toBeNull()->and($old->content_hash)->toBe($old->computeHash());
});

it('completes the visit from the session screen', function () {
    $appointment = inTenant($this->tenant, fn () => app(BookingService::class)->book(
        bookingRequest($this->patient, $this->therapist, now('Asia/Kolkata')->addHour()->startOfHour()->toImmutable(), ['allowOutsideHours' => true])
    ));

    actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", [
        'appointment_id' => $appointment->id, 'subjective' => 'Done', 'complete_appointment' => true,
    ])->assertCreated();

    actingAsStaff($this->therapist)->getJson("/api/appointments/{$appointment->id}")->assertJsonPath('data.status', 'completed');
});

it('discharges a plan with an outcome and dates it', function () {
    $planId = activePlan($this, ['planned_sessions' => 12]);

    actingAsStaff($this->therapist)->putJson("/api/treatment-plans/{$planId}", ['status' => 'completed', 'outcome' => 'Goals met'])
        ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.outcome', 'Goals met')
        ->assertJsonPath('data.planned_sessions', 12)
        ->assertJsonPath('data.completed_on', now('Asia/Kolkata')->toDateString());

    actingAsStaff($this->therapist)->putJson("/api/treatment-plans/{$planId}", ['status' => 'active'])
        ->assertOk()->assertJsonPath('data.completed_on', null);
});

it('summarises the care journey and hides clinical steps from the front desk', function () {
    $planId = activePlan($this, ['planned_sessions' => 6]);
    actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/assessments", ['chief_complaint' => 'Knee pain', 'pain_score' => 7])->assertCreated();
    actingAsStaff($this->therapist)->postJson("/api/patients/{$this->patient->id}/notes", ['subjective' => 'Ok', 'pain_score' => 5])->assertCreated();

    actingAsStaff($this->therapist)->getJson("/api/patients/{$this->patient->id}/journey")->assertOk()
        ->assertJsonPath('data.clinical.assessments', 1)
        ->assertJsonPath('data.clinical.plan.id', $planId)
        ->assertJsonPath('data.clinical.plan.planned_sessions', 6)
        ->assertJsonPath('data.clinical.plan.sessions_done', 1)
        ->assertJsonPath('data.clinical.sessions', 1);

    $desk = actingAsStaff($this->desk)->getJson("/api/patients/{$this->patient->id}/journey")->assertOk()->json('data');
    expect($desk['appointments']['total'])->toBe(0)->and($desk['clinical'])->toBeNull();
});

it('lists upcoming leave from next year in the default view only', function () {
    $types = inTenant($this->tenant, fn () => LeaveType::query()->pluck('id', 'code'));
    $nextYear = now('Asia/Kolkata')->addYear()->startOfYear()->next(CarbonImmutable::MONDAY);

    actingAsStaff($this->therapist)->postJson('/api/leave-requests', [
        'leave_type_id' => $types['CL'], 'start_date' => $nextYear->toDateString(), 'end_date' => $nextYear->toDateString(),
    ])->assertCreated();

    expect(actingAsStaff($this->therapist)->getJson('/api/leave-requests?scope=mine')->json('data'))->toHaveCount(1)
        ->and(actingAsStaff($this->therapist)->getJson('/api/leave-requests?scope=mine&year='.now('Asia/Kolkata')->year)->json('data'))->toHaveCount(0);
});
