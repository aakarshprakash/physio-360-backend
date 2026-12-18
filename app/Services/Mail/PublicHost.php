<?php

namespace App\Services\Mail;

use App\Exceptions\DomainRuleViolation;

/**
 * Clinics choose which server we connect to, so it must be out on the internet:
 * never our own machine, our network or the cloud provider's metadata address.
 */
class PublicHost
{
    /** The public IPv4 address of $host. Connect to this address, so that the name cannot move in between. */
    public static function resolve(string $host): string
    {
        $addresses = gethostbynamel($host) ?: [];
        foreach ($addresses as $address) {
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                $addresses = [];
                break;
            }
        }

        return $addresses[0] ?? throw new DomainRuleViolation('This mail server was not found on the internet. Check its name.', 'smtp_host_not_allowed');
    }
}
