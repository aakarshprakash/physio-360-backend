<?php

namespace App\Services\Subscriptions;

use Illuminate\Database\Eloquent\Model;

/**
 * What a clinic may use right now: limits (plan allowance plus purchased
 * add-ons; null = unlimited) and features. Built from a term snapshot or a
 * plan, never from request input.
 *
 * A clinic without any plan (it predates subscriptions) is unrestricted, and a
 * plan with no feature list (created before entitlements existed) grants
 * every feature.
 */
final readonly class Entitlements
{
    /** Limit key => the column that stores it on plans and terms. */
    public const COLUMNS = [
        'staff' => 'max_staff',
        'branches' => 'max_branches',
        'patients' => 'max_patients',
        'appointments_per_month' => 'max_appointments_per_month',
        'storage_mb' => 'storage_mb',
        'api_requests_daily' => 'api_requests_daily',
    ];

    /** Every feature, with the value a clinic gets when nothing restricts it. */
    public const FEATURES = [
        'patient_portal' => true,
        'payment_links' => true,
        'packages' => true,
        'insurance' => true,
        'messaging' => true,
        'advanced_reports' => true,
        'data_exports' => 'full',
        'audit_logs' => 'advanced',
        'hr_payroll' => true,
        'priority_support' => true,
        'support_sla' => true,
        'clinical_assessments' => 'full',
        'exercise_library' => 'full',
        'digital_consent' => 'full',
    ];

    /**
     * @param  array<string, ?int>  $included  The plan's own allowance.
     * @param  array<string, ?int>  $limits  Allowance plus purchased add-ons.
     * @param  array<string, bool|string>  $features  Resolved: a boolean, or a level such as "basic".
     * @param  list<array<string, mixed>>  $addons  Purchased add-ons.
     */
    public function __construct(
        public bool $restricted,
        public ?string $planName,
        public bool $isTrial,
        public bool $isFree,
        public array $included,
        public array $limits,
        public array $features,
        public array $addons = [],
    ) {}

    public static function unrestricted(): self
    {
        return new self(false, null, false, false, array_fill_keys(array_keys(self::COLUMNS), null), array_fill_keys(array_keys(self::COLUMNS), null), self::FEATURES);
    }

    /**
     * @param  Model  $source  A plan or a term: both carry the limit columns, "features" and a name.
     * @param  list<array<string, mixed>>  $addons
     */
    public static function from(Model $source, string $planName, array $addons, bool $isTrial = false, bool $isFree = false): self
    {
        $included = [];
        foreach (self::COLUMNS as $key => $column) {
            $included[$key] = $source->getAttribute($column) === null ? null : (int) $source->getAttribute($column);
        }

        $limits = $included;
        $features = self::normalise($source->getAttribute('features'));

        foreach ($addons as $addon) {
            $quantity = (int) ($addon['quantity'] ?? 0);
            $resource = $addon['resource'] ?? null;
            if ($resource && array_key_exists($resource, $limits) && $limits[$resource] !== null) {
                $limits[$resource] += $quantity * (int) ($addon['unit_size'] ?? 1);
            }
            if (($addon['feature'] ?? null) && $quantity > 0) {
                $features[$addon['feature']] = true;
            }
        }

        return new self(true, $planName, $isTrial, $isFree, $included, $limits, $features, $addons);
    }

    public function allows(string $feature): bool
    {
        $value = $this->features[$feature] ?? false;

        return $value !== false && $value !== 'none' && $value !== null;
    }

    public function level(string $feature): bool|string
    {
        return $this->features[$feature] ?? false;
    }

    public function limit(string $resource): ?int
    {
        return $this->limits[$resource] ?? null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'restricted' => $this->restricted,
            'plan_name' => $this->planName,
            'is_trial' => $this->isTrial,
            'is_free' => $this->isFree,
            'limits' => $this->limits,
            'included' => $this->included,
            'features' => $this->features,
            'addons' => array_map(fn (array $a) => array_intersect_key($a, array_flip(['code', 'name', 'quantity'])), $this->addons),
        ];
    }

    /** A stored feature list (null = a plan from before entitlements: everything) as a full, resolved map. */
    private static function normalise(?array $stored): array
    {
        if ($stored === null) {
            return self::FEATURES;
        }

        $features = [];
        foreach (self::FEATURES as $key => $everything) {
            $value = $stored[$key] ?? false;
            $features[$key] = is_string($everything) ? (is_string($value) ? $value : ($value ? $everything : 'none')) : (bool) $value;
        }

        return $features;
    }
}
