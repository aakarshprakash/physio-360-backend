<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * One term of a clinic's subscription. Rows are only ever added; the newest one
 * is current. The console reads these across tenants explicitly.
 */
class TenantSubscription extends Model
{
    use BelongsToTenant;

    /** Mirrors column defaults so fresh models are complete under strict mode. */
    protected $attributes = [
        'max_branches' => null, 'max_staff' => null, 'seats' => null, 'max_patients' => null,
        'max_appointments_per_month' => null, 'storage_mb' => null, 'api_requests_daily' => null,
        'features' => null, 'addons' => null,
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'billing_cycle' => BillingCycle::class,
            'price_minor' => 'integer',
            'max_branches' => 'integer',
            'max_staff' => 'integer',
            'max_patients' => 'integer',
            'max_appointments_per_month' => 'integer',
            'storage_mb' => 'integer',
            'api_requests_daily' => 'integer',
            'features' => 'array',
            'addons' => 'array',
            'seats' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
        ];
    }

    /** What the clinic pays each term: the plan plus its add-ons, before tax. */
    public function recurringMinor(): int
    {
        return $this->price_minor + (int) collect($this->addons ?? [])->sum('amount_minor');
    }
}
