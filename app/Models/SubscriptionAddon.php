<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Something a clinic buys on top of its plan. Platform data, not tenant-owned.
 * "quantity" add-ons raise a limit by unit_size per unit; "feature" add-ons
 * switch a feature on for the clinic.
 */
class SubscriptionAddon extends Model
{
    public const QUANTITY = 'quantity';

    public const FEATURE = 'feature';

    protected $attributes = ['currency_code' => 'INR', 'unit_size' => 1, 'is_active' => true, 'sort_order' => 0, 'description' => null, 'resource' => null, 'feature' => null];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'unit_size' => 'integer', 'is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    public function isQuantity(): bool
    {
        return $this->kind === self::QUANTITY;
    }
}
