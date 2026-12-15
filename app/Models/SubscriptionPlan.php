<?php

namespace App\Models;

use App\Enums\BillingCycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A plan SYSNAC sells to clinics. Platform data, not owned by any tenant. */
class SubscriptionPlan extends Model
{
    /** Mirrors column defaults so fresh models are complete under strict mode. */
    protected $attributes = ['pricing' => 'flat', 'is_active' => true, 'currency_code' => 'INR', 'description' => null, 'max_branches' => null, 'max_staff' => null];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'billing_cycle' => BillingCycle::class,
            'price_minor' => 'integer',
            'max_branches' => 'integer',
            'max_staff' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function isPerUser(): bool
    {
        return $this->pricing === 'per_user';
    }

    /** Price of one billing cycle; per-user plans charge for each staff seat. */
    public function priceFor(?int $seats): int
    {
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

    public function subscriptions(): HasMany
    {
        return $this->hasMany(TenantSubscription::class);
    }
}
