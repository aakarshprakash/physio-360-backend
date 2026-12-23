<?php

namespace App\Services\Subscriptions;

use App\Enums\SubscriptionState;

/** Where a clinic stands today. */
final readonly class SubscriptionStatus
{
    public function __construct(
        public SubscriptionState $state,
        public bool $isTrial = false,
        /** On the Free plan: nothing expires. */
        public bool $isFree = false,
        public ?string $planName = null,
        public ?string $endsOn = null,
        public ?string $readOnlyFrom = null,
        /** Days until the end date; negative once it has passed. */
        public ?int $daysLeft = null,
        public ?int $maxBranches = null,
        public ?int $maxStaff = null,
        /** @var list<string> Features (or feature levels) the clinic loses when its trial ends and it moves to Free. */
        public array $expiringFeatures = [],
    ) {}

    public function isReadOnly(): bool
    {
        return $this->state === SubscriptionState::Expired;
    }

    /** @return array{state: string, is_trial: bool, is_free: bool, plan_name: string|null, ends_on: string|null, read_only_from: string|null, days_left: int|null, max_branches: int|null, max_staff: int|null, expiring_features: list<string>} */
    public function toArray(): array
    {
        return [
            'state' => $this->state->value,
            'is_trial' => $this->isTrial,
            'is_free' => $this->isFree,
            'plan_name' => $this->planName,
            'ends_on' => $this->endsOn,
            'read_only_from' => $this->readOnlyFrom,
            'days_left' => $this->daysLeft,
            'max_branches' => $this->maxBranches,
            'max_staff' => $this->maxStaff,
            'expiring_features' => $this->expiringFeatures,
        ];
    }
}
