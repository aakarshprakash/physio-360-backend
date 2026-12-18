<?php

namespace App\Http\Resources;

use App\Models\Patient;
use Illuminate\Http\Request;

/**
 * Full patient record. Medical fields are only included for staff with
 * clinical access (receptionists see demographics only).
 *
 * @mixin Patient
 */
class PatientResource extends Resource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $clinical = $user && method_exists($user, 'can') && $user->can('clinical.view');

        return [
            'id' => $this->id,
            'mrn' => $this->mrn,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'full_name' => $this->full_name,
            'date_of_birth' => $this->date($this->date_of_birth),
            'age' => $this->age,
            'gender' => $this->gender?->value,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'city' => $this->city,
            'occupation' => $this->occupation,
            'referred_by' => $this->referred_by,
            'emergency_contact_name' => $this->emergency_contact_name,
            'emergency_contact_phone' => $this->emergency_contact_phone,
            'preferred_language' => $this->preferred_language,
            'privacy_consent_at' => $this->privacy_consent_at?->utc()->toIso8601ZuluString(),
            'privacy_notice_version' => $this->privacy_notice_version,
            'messaging_opted_out_at' => $this->messaging_opted_out_at?->utc()->toIso8601ZuluString(),
            'erased_at' => $this->erased_at?->utc()->toIso8601ZuluString(),
            'medical_history' => $this->when($clinical, $this->medical_history),
            'allergies' => $this->when($clinical, $this->allergies),
            'notes' => $this->notes,
            'primary_branch_id' => $this->primary_branch_id,
            'primary_practitioner' => $this->whenLoaded('primaryPractitioner', fn () => $this->primaryPractitioner ? [
                'id' => $this->primaryPractitioner->id,
                'name' => $this->primaryPractitioner->name,
            ] : null),
            'status' => $this->status,
            'portal_enabled' => $this->portal_enabled,
            'photo_url' => $this->photo_path ? '/api/patients/'.$this->id.'/photo?v='.substr(hash('xxh3', $this->photo_path), 0, 8) : null,
            'created_at' => $this->iso($this->created_at),
        ];
    }
}
