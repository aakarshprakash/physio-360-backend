<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** An appointment as the patient app sees it: without the clinic's internal notes and workflow fields. */
class PortalAppointmentResource extends AppointmentResource
{
    private const STAFF_ONLY = ['notes', 'cancellation_reason', 'home_visit_address', 'booked_via', 'travel_buffer_minutes', 'allowed_transitions', 'series_id', 'covered_by_package', 'patient.phone'];

    public function toArray(Request $request): array
    {
        return Arr::except(parent::toArray($request), self::STAFF_ONLY);
    }

    protected function coveredByPackage(): ?bool
    {
        return null; // staff only; skips the query
    }
}
