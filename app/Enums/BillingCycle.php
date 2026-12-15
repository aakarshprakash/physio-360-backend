<?php

namespace App\Enums;

use Carbon\CarbonImmutable;

enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    /** Last day covered by a term that starts on $start. */
    public function periodEnd(CarbonImmutable $start): CarbonImmutable
    {
        $next = $this === self::Monthly ? $start->addMonthNoOverflow() : $start->addYearNoOverflow();

        return $next->subDay();
    }

    /** How many days before the end the clinic starts being warned. */
    public function warningDays(): int
    {
        return $this === self::Monthly ? 7 : 30;
    }
}
