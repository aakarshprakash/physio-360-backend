<?php

namespace App\Enums;

enum SubscriptionState: string
{
    /** No subscription and not on trial: nothing is limited or expires. */
    case None = 'none';
    case Active = 'active';
    case Expiring = 'expiring';
    /** Past the end date but still fully usable. */
    case Grace = 'grace';
    /** Past the grace period: the clinic is read-only. */
    case Expired = 'expired';
}
