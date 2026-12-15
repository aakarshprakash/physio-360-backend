<?php

namespace App\Services\Subscriptions;

use App\Enums\SubscriptionState;
use App\Exceptions\DomainRuleViolation;
use App\Models\Branch;
use App\Models\PlatformAdmin;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules of SYSNAC's clinic subscriptions: terms, expiry and plan limits.
 *
 * A clinic with no subscription is unrestricted unless it is on the free trial,
 * so clinics that existed before subscriptions are not affected.
 */
class SubscriptionService
{
    /** Days a clinic stays fully usable after its end date. */
    public const GRACE_DAYS = 7;

    private const TRIAL_WARNING_DAYS = 7;

    public function today(Tenant $tenant): CarbonImmutable
    {
        // A plain date, comparable with the date columns.
        return CarbonImmutable::parse(CarbonImmutable::now($tenant->timezone)->toDateString());
    }

    public function current(Tenant $tenant): ?TenantSubscription
    {
        return $this->termsOf($tenant)->latest('id')->first();
    }

    /**
     * Current term of several clinics, keyed by tenant id (console listings).
     *
     * @param  array<int, int>  $tenantIds
     * @return Collection<int, TenantSubscription>
     */
    public function currentFor(array $tenantIds): Collection
    {
        return TenantSubscription::query()->withoutGlobalScope(TenantScope::class)
            ->whereIn('tenant_id', $tenantIds)->orderBy('id')->get()
            ->keyBy('tenant_id'); // later rows win
    }

    public function status(Tenant $tenant, ?TenantSubscription $term = null): SubscriptionStatus
    {
        $term ??= $this->current($tenant);

        if ($term) {
            return $this->statusFor($tenant, $term->ends_on, $term->billing_cycle->warningDays(), planName: $term->plan_name, maxBranches: $term->max_branches, maxStaff: $term->max_staff);
        }

        if ($tenant->plan === 'trial' && $tenant->trial_ends_at) {
            return $this->statusFor($tenant, CarbonImmutable::parse($tenant->trial_ends_at->toDateString()), self::TRIAL_WARNING_DAYS, trial: true);
        }

        return new SubscriptionStatus(SubscriptionState::None);
    }

    /** @return array{branches: int, staff: int} Active records, which is what plans limit. */
    public function usage(Tenant $tenant): array
    {
        return [
            'branches' => Branch::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->where('is_active', true)->count(),
            'staff' => User::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->where('is_active', true)->count(),
        ];
    }

    /**
     * Refuse to add (or reactivate) a branch or staff member beyond the plan.
     * Call first thing inside the transaction that creates the record: the lock
     * on the clinic row stops two requests both taking the last place.
     *
     * @param  'branches'|'staff'  $resource
     */
    public function assertRoomFor(Tenant $tenant, string $resource): void
    {
        $this->lock($tenant);

        $term = $this->current($tenant);
        $limit = $resource === 'branches' ? $term?->max_branches : $term?->max_staff;

        if ($limit === null || $this->usage($tenant)[$resource] < $limit) {
            return;
        }

        $noun = $resource === 'branches' ? ($limit === 1 ? 'active branch' : 'active branches') : ($limit === 1 ? 'active staff member' : 'active staff members');

        throw new DomainRuleViolation(
            "Your {$term->plan_name} plan allows {$limit} {$noun}. Upgrade your plan under Settings → Subscription to add more.",
            'plan_limit_reached',
            ['resource' => $resource, 'limit' => $limit],
        );
    }

    /** Put a clinic on a plan now, or move it to a different one. */
    public function assign(Tenant $tenant, SubscriptionPlan $plan, ?PlatformAdmin $by, ?CarbonImmutable $startsOn = null, ?CarbonImmutable $endsOn = null, ?int $seats = null): TenantSubscription
    {
        return DB::transaction(function () use ($tenant, $plan, $by, $startsOn, $endsOn, $seats) {
            $this->lock($tenant);

            if (! $plan->is_active) {
                throw new DomainRuleViolation('This plan is no longer offered.', 'plan_inactive');
            }

            $startsOn ??= $this->today($tenant);
            $endsOn ??= $plan->billing_cycle->periodEnd($startsOn);
            if ($endsOn->lt($startsOn)) {
                throw new DomainRuleViolation('The end date cannot be before the start date.', 'invalid_period');
            }

            if ($plan->isPerUser() && ! $seats) {
                throw new DomainRuleViolation('Choose how many users this plan is for.', 'seats_required');
            }

            return $this->addTerm($tenant, $plan, $this->current($tenant) ? 'changed' : 'assigned', $startsOn, $endsOn, $by, $seats);
        });
    }

    /**
     * Extend the current plan by one billing cycle at the plan's present price.
     * Within the grace period the new term follows on from the old one; after
     * the clinic has lapsed it starts today.
     */
    public function renew(Tenant $tenant, ?PlatformAdmin $by, ?int $seats = null): TenantSubscription
    {
        return DB::transaction(function () use ($tenant, $by, $seats) {
            $this->lock($tenant);

            $term = $this->current($tenant)
                ?? throw new DomainRuleViolation('This clinic has no plan to renew. Assign one first.', 'no_subscription');

            $startsOn = $this->renewalStart($tenant, $term);
            $plan = SubscriptionPlan::query()->findOrFail($term->subscription_plan_id);

            return $this->addTerm($tenant, $plan, 'renewed', $startsOn, $plan->billing_cycle->periodEnd($startsOn), $by, $seats ?? $term->seats ?? $term->max_staff);
        });
    }

    public function renewalStart(Tenant $tenant, TenantSubscription $term): CarbonImmutable
    {
        $today = $this->today($tenant);

        return $today->lte($term->ends_on->addDays(self::GRACE_DAYS)) ? $term->ends_on->addDay() : $today;
    }

    private function addTerm(Tenant $tenant, SubscriptionPlan $plan, string $action, CarbonImmutable $startsOn, CarbonImmutable $endsOn, ?PlatformAdmin $by, ?int $seats = null): TenantSubscription
    {
        $seats = $plan->isPerUser() ? max(1, (int) $seats) : null;

        $term = TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'currency_code' => $plan->currency_code,
            'price_minor' => $plan->priceFor($seats),
            'billing_cycle' => $plan->billing_cycle,
            'max_branches' => $plan->max_branches,
            'max_staff' => $plan->staffLimitFor($seats),
            'seats' => $seats,
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $endsOn->toDateString(),
            'action' => $action,
            'created_by' => $by?->id,
        ]);

        $tenant->update(['plan' => $plan->code]);

        return $term;
    }

    private function statusFor(Tenant $tenant, CarbonImmutable $endsOn, int $warningDays, bool $trial = false, ?string $planName = null, ?int $maxBranches = null, ?int $maxStaff = null): SubscriptionStatus
    {
        $daysLeft = (int) $this->today($tenant)->diffInDays($endsOn, false);

        $state = match (true) {
            $daysLeft < -self::GRACE_DAYS => SubscriptionState::Expired,
            $daysLeft < 0 => SubscriptionState::Grace,
            $daysLeft <= $warningDays => SubscriptionState::Expiring,
            default => SubscriptionState::Active,
        };

        return new SubscriptionStatus(
            state: $state,
            isTrial: $trial,
            planName: $trial ? 'Trial' : $planName,
            endsOn: $endsOn->toDateString(),
            readOnlyFrom: $endsOn->addDays(self::GRACE_DAYS + 1)->toDateString(),
            daysLeft: $daysLeft,
            maxBranches: $maxBranches,
            maxStaff: $maxStaff,
        );
    }

    private function termsOf(Tenant $tenant)
    {
        return TenantSubscription::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id);
    }

    private function lock(Tenant $tenant): void
    {
        Tenant::query()->whereKey($tenant->id)->lockForUpdate()->value('id');
    }
}
