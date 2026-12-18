<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Exceptions\DomainRuleViolation;
use App\Services\Subscriptions\Entitlements;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A plan SYSNAC sells to clinics. Platform data, not owned by any tenant. */
class SubscriptionPlan extends Model
{
    /** Mirrors column defaults so fresh models are complete under strict mode. */
    protected $attributes = [
        'pricing' => 'flat', 'is_active' => true, 'currency_code' => 'INR', 'description' => null, 'max_branches' => null, 'max_staff' => null,
        'annual_price_minor' => null, 'max_patients' => null, 'max_appointments_per_month' => null, 'storage_mb' => null,
        'api_requests_daily' => null, 'features' => null, 'sort_order' => 0, 'is_recommended' => false,
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'billing_cycle' => BillingCycle::class,
            'price_minor' => 'integer',
            'annual_price_minor' => 'integer',
            'max_branches' => 'integer',
            'max_staff' => 'integer',
            'max_patients' => 'integer',
            'max_appointments_per_month' => 'integer',
            'storage_mb' => 'integer',
            'api_requests_daily' => 'integer',
            'features' => 'array',
            'is_active' => 'boolean',
            'is_recommended' => 'boolean',
        ];
    }

    public function isPerUser(): bool
    {
        return $this->pricing === 'per_user';
    }

    /** A plan that costs nothing never expires. */
    public function isFree(): bool
    {
        return $this->price_minor === 0 && ! $this->annual_price_minor;
    }

    /** Price of one billing cycle; per-user plans charge for each staff seat. */
    public function priceFor(?int $seats, ?BillingCycle $cycle = null): int
    {
        $cycle ??= $this->billing_cycle;

        if ($cycle !== $this->billing_cycle) {
            // Only the yearly price differs; a plan sold yearly cannot be bought monthly.
            if ($cycle === BillingCycle::Yearly && $this->annual_price_minor !== null && $this->billing_cycle === BillingCycle::Monthly) {
                return $this->annual_price_minor;
            }
            throw new DomainRuleViolation("The {$this->name} plan is not sold {$cycle->value}.", 'cycle_unavailable');
        }

        return $this->isPerUser() ? $this->price_minor * max(1, (int) $seats) : $this->price_minor;
    }

    /** Staff limit for a term: the seats bought, within the plan's own cap. */
    public function staffLimitFor(?int $seats): ?int
    {
        if (! $this->isPerUser()) {
            return $this->max_staff;
        }

        return $this->max_staff === null ? $seats : min($seats, $this->max_staff);
    }

    /** @return array<string, int|null> The limit columns a term snapshots, as the plan stands today. */
    public function limitColumns(?int $seats = null): array
    {
        $columns = [];
        foreach (Entitlements::COLUMNS as $column) {
            $columns[$column] = $this->getAttribute($column);
        }
        $columns['max_staff'] = $this->staffLimitFor($seats);

        return $columns;
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(TenantSubscription::class);
    }
}
