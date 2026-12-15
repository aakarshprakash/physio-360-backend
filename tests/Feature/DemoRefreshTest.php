<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Assessment;
use App\Models\ClinicalNote;
use App\Models\Enquiry;
use App\Models\Patient;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;

it('brings an old demo clinic up to date without removing anything', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-19 08:00', 'Asia/Kolkata'));
    $this->seed(DemoSeeder::class);
    $tenant = Tenant::query()->where('slug', 'demo')->firstOrFail();
    $count = fn () => app(TenantContext::class)->run($tenant, fn () => Appointment::query()->count());
    $seeded = $count();

    // Eight weeks later (a Tuesday) the demo has nothing for today.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:30', 'Asia/Kolkata'));
    $this->artisan('demo:refresh')->assertSuccessful();

    app(TenantContext::class)->run($tenant, function () {
        $today = CarbonImmutable::now('Asia/Kolkata')->startOfDay();
        $sarah = User::query()->where('email', 'sarah@physio360.test')->value('id');
        $todays = Appointment::query()->whereBetween('starts_at', [$today->utc(), $today->endOfDay()->utc()])->get();
        expect($todays->where('practitioner_id', $sarah)->count())->toBe(6)
            ->and($todays->where('status', AppointmentStatus::Completed)->isNotEmpty())->toBeTrue()
            ->and(Patient::query()->where('first_name', 'Rohan')->exists())->toBeTrue()
            ->and(Appointment::query()->where('starts_at', '>', $today->addDays(13)->utc())->exists())->toBeTrue()
            ->and(Enquiry::query()->where('name', 'Arun George')->value('next_follow_up_at'))->not->toBeNull()
            ->and(Assessment::query()->whereHas('patient', fn ($q) => $q->where('first_name', 'Anil'))->count())->toBe(2)
            ->and(ClinicalNote::query()->whereNotNull('treatment_plan_id')->where('status', 'signed')->count())->toBeGreaterThan(0)
            ->and(ClinicalNote::query()->whereNotNull('treatment_plan_id')->get()->every(fn (ClinicalNote $n) => $n->content_hash === $n->computeHash()))->toBeTrue();
    });
    expect($count())->toBeGreaterThan($seeded);

    // A second run on the same day adds nothing for today again.
    $after = $count();
    $leads = fn () => app(TenantContext::class)->run($tenant, fn () => Enquiry::query()->count());
    $leadsAfter = $leads();
    $this->artisan('demo:refresh')->assertSuccessful();
    expect($count())->toBe($after)->and($leads())->toBe($leadsAfter);
})->group('slow');
