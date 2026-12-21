<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * A clinic buying or renewing its plan. Manual orders wait for SYSNAC to see
 * the money arrive; online orders are settled by the payment gateway.
 */
class SubscriptionOrder extends Model
{
    use BelongsToTenant;

    public const METHODS = ['manual', 'online'];

    /** Mirrors column defaults so fresh models are complete under strict mode. */
    protected $attributes = [
        'status' => 'pending', 'gateway' => null, 'seats' => null, 'reference' => null, 'note' => null,
        'gateway_link_id' => null, 'gateway_link_url' => null, 'gateway_payment_id' => null,
        'reviewed_by' => null, 'reviewed_at' => null, 'review_note' => null,
        'tenant_subscription_id' => null, 'subscription_payment_id' => null,
        'kind' => 'plan', 'addons' => null, 'tax_minor' => 0,
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'seats' => 'integer',
            'amount_minor' => 'integer',
            'tax_minor' => 'integer',
            'addons' => 'array',
            'billing_cycle' => BillingCycle::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
