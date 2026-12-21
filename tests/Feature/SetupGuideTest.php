<?php

use App\Enums\Role;

beforeEach(function () {
    ['tenant' => $this->tenant, 'owner' => $this->owner] = clinic();
});

function guideSteps($response): array
{
    return collect($response->json('data.steps'))->pluck('done', 'key')->all();
}

it('shows a new clinic its setup steps, with none done yet', function () {
    $res = actingAsStaff($this->owner)->getJson('/api/setup-guide')->assertOk()
        ->assertJsonPath('data.total', 7)
        ->assertJsonPath('data.dismissed', false);

    expect(guideSteps($res)['patient'])->toBeFalse()->and(guideSteps($res)['team'])->toBeFalse();
});

it('ticks steps by itself when the clinic does the work', function () {
    patient($this->tenant, ['first_name' => 'Anil']);
    $this->tenant->forceFill(['phone' => '+91 98470 12345', 'address' => 'MG Road, Kochi'])->save();

    $steps = guideSteps(actingAsStaff($this->owner)->getJson('/api/setup-guide')->assertOk());

    expect($steps['patient'])->toBeTrue()->and($steps['profile'])->toBeTrue()->and($steps['invoice'])->toBeFalse();
});

it('lets the owner mark a step done and hide the guide', function () {
    $res = actingAsStaff($this->owner)->postJson('/api/setup-guide', ['done' => 'booking'])->assertOk();
    expect(guideSteps($res)['booking'])->toBeTrue();

    actingAsStaff($this->owner)->postJson('/api/setup-guide', ['dismissed' => true])->assertOk()->assertJsonPath('data.dismissed', true);
    actingAsStaff($this->owner)->getJson('/api/setup-guide')->assertJsonPath('data.dismissed', true);
});

it('rejects unknown steps and non-managers', function () {
    actingAsStaff($this->owner)->postJson('/api/setup-guide', ['done' => 'nonsense'])->assertUnprocessable();

    $therapist = staff($this->tenant, Role::Therapist);
    actingAsStaff($therapist)->getJson('/api/setup-guide')->assertForbidden();
});
