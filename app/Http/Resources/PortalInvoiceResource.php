<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** An invoice as the patient app sees it: without insurance-claim tracking and the clinic's internal notes. */
class PortalInvoiceResource extends InvoiceResource
{
    private const STAFF_ONLY = ['claim_status', 'claim_reference', 'notes', 'void_reason', 'insurance_policy_id'];

    public function toArray(Request $request): array
    {
        return Arr::except(parent::toArray($request), self::STAFF_ONLY);
    }
}
