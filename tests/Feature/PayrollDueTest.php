<?php

use App\Enums\Role;
use App\Models\PayrollRun;
use App\Models\SalaryStructure;
use App\Models\SubscriptionPlan;
use App\Services\Hr\PayrollService;
use App\Services\Subscriptions\SubscriptionService;
use Carbon\CarbonImmutable;

// Payroll skips deactivated staff, so the app warns before deactivating someone who is still owed a payslip.

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-06-17 12:00', 'Asia/Kolkata'));
    ['tenant' => $this->tenant, 'owner' => $this->owner] = clinic();
    $this->therapist = staff($this->tenant, Role::Therapist, ['joined_on' => '2026-01-01']);
});

function salaryFrom(string $date): void
{
    $t = test();
    inTenant($t->tenant, fn () => SalaryStructure::query()->create(['user_id' => $t->therapist->id, 'basic_minor' => 30_000_00, 'effective_from' => $date]));
}

function payrollDue(): array
{
    return actingAsStaff(test()->owner)->getJson('/api/staff/'.test()->therapist->id)->assertOk()->json('data.payroll_due');
}

function runPayroll(string $period, bool $finalize): void
{
    $t = test();
    inTenant($t->tenant, function () use ($t, $period, $finalize) {
        $payroll = app(PayrollService::class);
        $run = $payroll->createRun($period, $t->owner->id);
        if ($finalize) {
            $payroll->finalize($run, $t->owner->id);
        }
    });
}

it('lists last month and this month until payroll is finalised', function () {
    salaryFrom('2026-01-01');
    expect(payrollDue())->toBe(['2026-05', '2026-06']);

    runPayroll('2026-05', finalize: true);
    runPayroll('2026-06', finalize: false); // a draft can still drop them
    expect(payrollDue())->toBe(['2026-06']);

    inTenant($this->tenant, fn () => app(PayrollService::class)->finalize(PayrollRun::query()->where('period', '2026-06')->firstOrFail(), $this->owner->id));
    expect(payrollDue())->toBe([]);
});

it('leaves out months before the salary started and people without one', function () {
    expect(payrollDue())->toBe([]);
    salaryFrom('2026-06-01');
    expect(payrollDue())->toBe(['2026-06']);
});

it('says nothing on a plan without payroll', function () {
    salaryFrom('2026-01-01');
    app(SubscriptionService::class)->assign($this->tenant, SubscriptionPlan::query()->where('code', 'free')->firstOrFail(), null);
    expect(payrollDue())->toBe([]);
});
