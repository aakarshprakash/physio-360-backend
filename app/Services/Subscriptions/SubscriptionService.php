<?php

namespace App\Services\Subscriptions;

use App\Enums\BillingCycle;
use App\Enums\SubscriptionState;
use App\Exceptions\DomainRuleViolation;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Document;
use App\Models\Patient;
use App\Models\PlatformAdmin;
use App\Models\SubscriptionAddon;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\User;
use App\Tenancy\TenantScope;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rules of SYSNAC's clinic subscriptions: terms, expiry, entitlements and plan limits.
 *
 * A clinic with no subscription is unrestricted unless it is on the free trial,
 * so clinics that existed before subscriptions are not affected. A trial gives
 * the Growth plan's features for the trial period, then the clinic is on the Free plan.
 */
class SubscriptionService
{
    /** Days a clinic stays fully usable after its end date. */
    public const GRACE_DAYS = 7;

    /** Catalogue plan whose features a trial gives, and the plan after the trial. */
    public const TRIAL_PLAN = 'growth';

    public const FREE_PLAN = 'free';

    /** A free plan never expires; a far date keeps the date columns and expiry maths unchanged. */
    public const NO_END = '2099-12-31';

    private const TRIAL_WARNING_DAYS = 7;

    private const BYTES_PER_MB = 1_048_576;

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

    /** Limits and features in force today. Server-side checks use this, never what the client claims. */
    public function entitlements(Tenant $tenant, ?TenantSubscription $term = null): Entitlements
    {
        $term ??= $this->current($tenant);

        if ($term) {
            return Entitlements::from($term, $term->plan_name, $term->addons ?? [], isFree: $term->price_minor === 0);
        }

        if ($plan = $this->implicitPlan($tenant)) {
            $trial = $this->trialActive($tenant);

            return Entitlements::from($plan, $trial ? 'Trial' : $plan->name, [], isTrial: $trial, isFree: ! $trial);
        }

        return Entitlements::unrestricted();
    }

    public function status(Tenant $tenant, ?TenantSubscription $term = null): SubscriptionStatus
    {
        $term ??= $this->current($tenant);
        $limits = $this->entitlements($tenant, $term);
        $branches = $limits->limit('branches');
        $staff = $limits->limit('staff');

        if ($term) {
            if ($term->price_minor === 0) {
                return new SubscriptionStatus(SubscriptionState::Active, isFree: true, planName: $term->plan_name, maxBranches: $branches, maxStaff: $staff);
            }

            return $this->statusFor($tenant, $term->ends_on, $term->billing_cycle->warningDays(), planName: $term->plan_name, maxBranches: $branches, maxStaff: $staff);
        }

        if ($tenant->plan === 'trial' && $tenant->trial_ends_at) {
            // The trial has ended: the clinic stays on the Free plan (when it is on sale), with all its records.
            if (! $this->trialActive($tenant) && $limits->restricted) {
                return new SubscriptionStatus(SubscriptionState::Active, isFree: true, planName: $limits->planName, maxBranches: $branches, maxStaff: $staff);
            }

            return $this->statusFor($tenant, CarbonImmutable::parse($tenant->trial_ends_at->toDateString()), self::TRIAL_WARNING_DAYS, trial: true, maxBranches: $branches, maxStaff: $staff, expiringFeatures: $this->lostOnFree($limits));
        }

        return new SubscriptionStatus(SubscriptionState::None);
    }

    /**
     * What the clinic is using now: active records, which is what plans limit,
     * this month's appointments, and stored bytes.
     *
     * @return array{branches: int, staff: int, patients: int, appointments_per_month: int, storage_bytes: int}
     */
    public function usage(Tenant $tenant): array
    {
        return [
            'branches' => $this->count($tenant, 'branches'),
            'staff' => $this->count($tenant, 'staff'),
            'patients' => $this->count($tenant, 'patients'),
            'appointments_per_month' => $this->appointmentsInMonthOf($tenant, CarbonImmutable::now($tenant->timezone)),
            'storage_bytes' => $this->storageBytes($tenant),
        ];
    }

    /** Active records of a resource. */
    public function count(Tenant $tenant, string $resource): int
    {
        return match ($resource) {
            'branches' => Branch::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->where('is_active', true)->count(),
            'staff' => User::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->where('is_active', true)->count(),
            'patients' => Patient::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->where('status', 'active')->count(),
        };
    }

    /** Appointments (not cancelled) starting in the clinic-local calendar month of $when. */
    public function appointmentsInMonthOf(Tenant $tenant, CarbonInterface $when, ?int $exceptId = null): int
    {
        $start = CarbonImmutable::instance($when)->setTimezone($tenant->timezone)->startOfMonth();

        return Appointment::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)
            ->where('status', '!=', 'cancelled')
            ->where('starts_at', '>=', $start->utc())->where('starts_at', '<', $start->addMonth()->utc())
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->count();
    }

    /** Bytes of patient documents and attachments. */
    public function storageBytes(Tenant $tenant): int
    {
        return (int) Document::query()->withoutGlobalScope(TenantScope::class)->where('tenant_id', $tenant->id)->sum('size');
    }

    /**
     * Refuse to add (or reactivate) a branch, staff member or patient beyond the plan.
     * Call first thing inside the transaction that creates the record: the lock
     * on the clinic row stops two requests both taking the last place.
     *
     * @param  'branches'|'staff'|'patients'  $resource
     */
    public function assertRoomFor(Tenant $tenant, string $resource): void
    {
        $this->lock($tenant);

        $limits = $this->entitlements($tenant);
        $limit = $limits->limit($resource);

        if ($limit === null || $this->count($tenant, $resource) < $limit) {
            return;
        }

        $noun = match ($resource) {
            'branches' => $limit === 1 ? 'active branch' : 'active branches',
            'staff' => $limit === 1 ? 'active staff member' : 'active staff members',
            'patients' => $limit === 1 ? 'active patient' : 'active patients',
        };
        $remedy = match ($resource) {
            'staff' => 'Add staff seats or upgrade your plan under Settings → Subscription.',
            'branches' => 'Add a branch or upgrade your plan under Settings → Subscription.',
            'patients' => 'Archive patients you no longer treat, or upgrade your plan under Settings → Subscription.',
        };

        throw new DomainRuleViolation(
            "Your {$limits->planName} plan allows {$limit} {$noun}. {$remedy}",
            'plan_limit_reached',
            ['resource' => $resource, 'limit' => $limit],
        );
    }

    /**
     * While the plan caps appointments a month, serialise the clinic's bookings on its row, so two bookings with
     * different practitioners cannot both take the last place. Take it before any other booking lock.
     */
    public function lockForAppointmentLimit(Tenant $tenant): void
    {
        if ($this->entitlements($tenant)->limit('appointments_per_month') !== null) {
            $this->lock($tenant);
        }
    }

    /** Refuse to book beyond the plan's appointments for the month the appointment falls in. Call under lockForAppointmentLimit(). */
    public function assertAppointmentRoom(Tenant $tenant, CarbonInterface $startsAt, ?int $exceptId = null): void
    {
        $limits = $this->entitlements($tenant);
        $limit = $limits->limit('appointments_per_month');

        if ($limit === null || $this->appointmentsInMonthOf($tenant, $startsAt, $exceptId) < $limit) {
            return;
        }

        throw new DomainRuleViolation(
            "Your {$limits->planName} plan allows {$limit} appointments a month. Upgrade your plan under Settings → Subscription to book more.",
            'plan_limit_reached',
            ['resource' => 'appointments_per_month', 'limit' => $limit],
        );
    }

    /** New uploads stop at the storage allowance; existing files stay available. */
    public function assertStorageRoom(Tenant $tenant, int $incomingBytes): void
    {
        $limitMb = $this->entitlements($tenant)->limit('storage_mb');

        if ($limitMb === null || $this->storageBytes($tenant) + $incomingBytes <= $limitMb * self::BYTES_PER_MB) {
            return;
        }

        throw new DomainRuleViolation(
            'Your clinic has used all of its document storage. Existing files stay available. Buy extra storage or upgrade your plan under Settings → Subscription to upload more.',
            'storage_limit_reached',
            ['resource' => 'storage_mb', 'limit' => $limitMb],
        );
    }

    /**
     * Resources a clinic uses beyond what a plan (with add-ons) would allow.
     *
     * @return list<array{resource: string, used: int, limit: int}> Storage is in MB, rounded up.
     */
    public function overLimits(Tenant $tenant, Entitlements $target): array
    {
        $used = [
            'staff' => $this->count($tenant, 'staff'),
            'branches' => $this->count($tenant, 'branches'),
            'patients' => $this->count($tenant, 'patients'),
            'storage_mb' => (int) ceil($this->storageBytes($tenant) / self::BYTES_PER_MB),
        ];

        $over = [];
        foreach ($used as $resource => $amount) {
            $limit = $target->limit($resource);
            if ($limit !== null && $amount > $limit) {
                $over[] = ['resource' => $resource, 'used' => $amount, 'limit' => $limit];
            }
        }

        return $over;
    }

    /**
     * Put a clinic on a plan now, or move it to a different one.
     *
     * @param  array<string, int>  $addonQuantities  code => quantity
     */
    public function assign(Tenant $tenant, SubscriptionPlan $plan, ?PlatformAdmin $by, ?CarbonImmutable $startsOn = null, ?CarbonImmutable $endsOn = null, ?int $seats = null, ?BillingCycle $cycle = null, array $addonQuantities = []): TenantSubscription
    {
        return DB::transaction(function () use ($tenant, $plan, $by, $startsOn, $endsOn, $seats, $cycle, $addonQuantities) {
            $this->lock($tenant);

            if (! $plan->is_active) {
                throw new DomainRuleViolation('This plan is no longer offered.', 'plan_inactive');
            }

            $cycle ??= $plan->billing_cycle;
            $startsOn ??= $this->today($tenant);
            $endsOn ??= $plan->isFree() ? CarbonImmutable::parse(self::NO_END) : $cycle->periodEnd($startsOn);
            if ($endsOn->lt($startsOn)) {
                throw new DomainRuleViolation('The end date cannot be before the start date.', 'invalid_period');
            }

            if ($plan->isPerUser() && ! $seats) {
                throw new DomainRuleViolation('Choose how many users this plan is for.', 'seats_required');
            }

            return $this->addTerm($tenant, $plan, $this->current($tenant) ? 'changed' : 'assigned', $startsOn, $endsOn, $by, $seats, $cycle, $this->addonLines($addonQuantities, $cycle, $plan));
        });
    }

    /**
     * Extend the current plan by one billing cycle at the plan's present price.
     * Within the grace period the new term follows on from the old one; after
     * the clinic has lapsed it starts today. Add-ons carry over unless
     * $addonQuantities says otherwise (that is how a clinic drops one).
     *
     * @param  array<string, int>|null  $addonQuantities  code => quantity
     */
    public function renew(Tenant $tenant, ?PlatformAdmin $by, ?int $seats = null, ?array $addonQuantities = null): TenantSubscription
    {
        return DB::transaction(function () use ($tenant, $by, $seats, $addonQuantities) {
            $this->lock($tenant);

            $term = $this->current($tenant)
                ?? throw new DomainRuleViolation('This clinic has no plan to renew. Assign one first.', 'no_subscription');

            if ($term->price_minor === 0) {
                throw new DomainRuleViolation('A free plan does not need renewing.', 'free_plan');
            }

            $plan = SubscriptionPlan::query()->findOrFail($term->subscription_plan_id);
            $cycle = $term->billing_cycle;
            $startsOn = $this->renewalStart($tenant, $term);
            $quantities = $addonQuantities ?? collect($term->addons ?? [])->pluck('quantity', 'code')->all();

            return $this->addTerm($tenant, $plan, 'renewed', $startsOn, $cycle->periodEnd($startsOn), $by, $seats ?? $term->seats ?? $term->max_staff, $cycle, $this->addonLines($quantities, $cycle, $plan, dropUnavailable: true));
        });
    }

    /**
     * Buy extra add-ons part-way through a term. The dates and plan stay as
     * they are; the new term row carries the larger add-on list.
     *
     * @param  array<string, int>  $extra  code => quantity to add
     */
    public function addAddons(Tenant $tenant, array $extra, ?PlatformAdmin $by): TenantSubscription
    {
        return DB::transaction(function () use ($tenant, $extra, $by) {
            $this->lock($tenant);

            $term = $this->current($tenant)
                ?? throw new DomainRuleViolation('Choose a plan before buying add-ons.', 'no_subscription');
            $plan = SubscriptionPlan::query()->findOrFail($term->subscription_plan_id);

            $lines = collect($term->addons ?? [])->keyBy('code');
            foreach ($this->addonLines($extra, $term->billing_cycle, $plan) as $line) {
                $old = $lines->get($line['code']);
                if ($old) {
                    // Units already bought keep the price they were bought at.
                    $quantity = $line['kind'] === SubscriptionAddon::FEATURE ? 1 : $old['quantity'] + $line['quantity'];
                    $line = ['quantity' => $quantity, 'amount_minor' => $old['unit_price_minor'] * $quantity] + $old;
                }
                $lines->put($line['code'], $line);
            }

            $next = $term->replicate();
            $next->forceFill(['addons' => $lines->values()->all(), 'action' => 'addons', 'created_by' => $by?->id])->save();

            return $next;
        });
    }

    /**
     * Priced add-on lines for a billing cycle (yearly is twelve months, with no discount).
     *
     * @param  array<string, int>  $quantities  code => quantity
     * @return list<array<string, mixed>>
     */
    public function addonLines(array $quantities, BillingCycle $cycle, ?SubscriptionPlan $plan = null, bool $dropUnavailable = false): array
    {
        $quantities = array_filter(array_map('intval', $quantities), fn (int $q) => $q > 0);
        if (! $quantities) {
            return [];
        }

        $catalogue = SubscriptionAddon::query()->whereIn('code', array_keys($quantities))->get()->keyBy('code');
        $lines = [];

        foreach ($quantities as $code => $quantity) {
            $addon = $catalogue->get($code);
            if (! $addon || ! $addon->is_active) {
                if ($dropUnavailable) {
                    continue; // a retired add-on simply is not renewed
                }
                throw new DomainRuleViolation('That add-on is not available.', 'addon_unavailable', ['addon' => $code]);
            }
            if ($addon->kind === SubscriptionAddon::FEATURE) {
                $quantity = 1;
                if ($plan?->features !== null && ($plan->features[$addon->feature] ?? false)) {
                    if ($dropUnavailable) {
                        continue; // the plan now includes it
                    }
                    throw new DomainRuleViolation("{$addon->name} is already included in the {$plan->name} plan.", 'addon_included', ['addon' => $code]);
                }
            }

            $unit = $addon->price_minor * ($cycle === BillingCycle::Yearly ? 12 : 1);
            $lines[] = [
                'code' => $addon->code, 'name' => $addon->name, 'kind' => $addon->kind, 'resource' => $addon->resource, 'feature' => $addon->feature,
                'unit_size' => $addon->unit_size, 'quantity' => $quantity, 'unit_price_minor' => $unit, 'amount_minor' => $unit * $quantity,
            ];
        }

        return $lines;
    }

    public function renewalStart(Tenant $tenant, TenantSubscription $term): CarbonImmutable
    {
        $today = $this->today($tenant);

        return $today->lte($term->ends_on->addDays(self::GRACE_DAYS)) ? $term->ends_on->addDay() : $today;
    }

    /**
     * Days left in the current term (including today) and the term's length:
     * what a mid-term top-up is prorated by.
     *
     * @return array{0: int, 1: int}
     */
    public function proration(Tenant $tenant, TenantSubscription $term): array
    {
        $remaining = max(0, (int) $this->today($tenant)->diffInDays($term->ends_on, false) + 1);
        $total = max(1, (int) $term->starts_on->diffInDays($term->ends_on) + 1);

        return [min($remaining, $total), $total];
    }

    /** @param  list<array<string, mixed>>  $addons */
    private function addTerm(Tenant $tenant, SubscriptionPlan $plan, string $action, CarbonImmutable $startsOn, CarbonImmutable $endsOn, ?PlatformAdmin $by, ?int $seats, BillingCycle $cycle, array $addons): TenantSubscription
    {
        $seats = $plan->isPerUser() ? max(1, (int) $seats) : null;

        $term = TenantSubscription::query()->create([
            'tenant_id' => $tenant->id,
            'subscription_plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'currency_code' => $plan->currency_code,
            'price_minor' => $plan->priceFor($seats, $cycle),
            'billing_cycle' => $cycle,
            'seats' => $seats,
            'features' => $plan->features,
            'addons' => $addons ?: null,
            'starts_on' => $startsOn->toDateString(),
            'ends_on' => $endsOn->toDateString(),
            'action' => $action,
            'created_by' => $by?->id,
        ] + $plan->limitColumns($seats));

        $tenant->update(['plan' => $plan->code]);

        return $term;
    }

    /**
     * Features the trial gives that the Free plan does not (or gives at a lower level).
     * A paid term that ends goes read-only instead of moving to Free, so it lists nothing.
     *
     * @return list<string>
     */
    private function lostOnFree(Entitlements $now): array
    {
        // Once per service instance: the console lists 25 clinics' statuses with one instance (no N+1).
        $free = once(fn () => SubscriptionPlan::query()->where('code', self::FREE_PLAN)->first());
        if (! $free) {
            return [];
        }
        $after = Entitlements::from($free, $free->name, []);

        return array_values(array_filter(array_keys(Entitlements::FEATURES), fn (string $key) => $now->allows($key) && $after->level($key) !== $now->level($key)));
    }

    private function statusFor(Tenant $tenant, CarbonImmutable $endsOn, int $warningDays, bool $trial = false, ?string $planName = null, ?int $maxBranches = null, ?int $maxStaff = null, array $expiringFeatures = []): SubscriptionStatus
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
            expiringFeatures: $expiringFeatures,
        );
    }

    private function trialActive(Tenant $tenant): bool
    {
        return $tenant->plan === 'trial' && $tenant->trial_ends_at !== null
            && $tenant->trial_ends_at->toDateString() >= $this->today($tenant)->toDateString();
    }

    /** The catalogue plan of a clinic with no paid term: the trial's, then Free. Null when the catalogue has no such plan. */
    private function implicitPlan(Tenant $tenant): ?SubscriptionPlan
    {
        if ($tenant->plan !== 'trial') {
            return null;
        }

        return SubscriptionPlan::query()->where('code', $this->trialActive($tenant) ? self::TRIAL_PLAN : self::FREE_PLAN)->first();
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
