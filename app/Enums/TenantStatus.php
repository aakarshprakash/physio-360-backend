<?php

namespace App\Enums;

enum TenantStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Closed = 'closed'; // the owner closed the account and its personal data was erased
}
