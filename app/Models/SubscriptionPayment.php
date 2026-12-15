<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Money SYSNAC received from a clinic, recorded by hand (no payment gateway). */
class SubscriptionPayment extends Model
{
    use BelongsToTenant;

    public const METHODS = ['bank_transfer', 'upi', 'cash', 'cheque', 'card', 'online', 'other'];

    /** Mirrors column defaults so fresh models are complete under strict mode. */
    protected $attributes = ['reference' => null, 'notes' => null, 'voided_at' => null];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_minor' => 'integer', 'paid_on' => 'immutable_date', 'voided_at' => 'datetime'];
    }
}
