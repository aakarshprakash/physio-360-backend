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

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'billing_cycle' => BillingCycle::class,
            'price_minor' => 'integer',
            'max_branches' => 'integer',
            'max_staff' => 'integer',
            'seats' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
        ];
    }
}
