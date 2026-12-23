<?php

namespace App\Services;

use App\Models\Patient;
use App\Services\Sequences\SequenceAllocator;
use App\Services\Subscriptions\SubscriptionService;
use App\Support\BlindIndex;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PatientService
{
    public function __construct(private readonly SequenceAllocator $sequences) {}

    /**
     * Patients anywhere in the clinic with this phone number or email (blind indexes, then an exact check).
     *
     * @return Collection<int, Patient>
     */
    public function possibleDuplicates(?string $phone, ?string $email): Collection
    {
        $phoneIndex = BlindIndex::phone($phone);
        $emailIndex = BlindIndex::email($email);
        if (! $phoneIndex && ! $emailIndex) {
            return new Collection;
        }

        return Patient::query()
            ->where(fn ($q) => $q->when($phoneIndex, fn ($q) => $q->orWhere('phone_index', $phoneIndex))
                ->when($emailIndex, fn ($q) => $q->orWhere('email_index', $emailIndex)))
            ->limit(20)->get()
            ->filter(fn (Patient $p) => BlindIndex::phonesMatch($p->phone, $phone)
                || ($emailIndex && BlindIndex::normalizeEmail($p->email) === BlindIndex::normalizeEmail($email)))
            ->take(5)->values();
    }

    public function create(array $data): Patient
    {
        return DB::transaction(function () use ($data) {
            app(SubscriptionService::class)->assertRoomFor(app(TenantContext::class)->require(), 'patients');

            $patient = new Patient(self::withConsent($data));
            $patient->mrn = $this->sequences->next('patient_mrn', 'tenant', 'P-', 4);
            $patient->save();

            return $patient->refresh();
        });
    }

    /** Reactivating an inactive or discharged patient takes a place on the plan, like registering one. */
    public function update(Patient $patient, array $data): Patient
    {
        return DB::transaction(function () use ($patient, $data) {
            if (($data['status'] ?? null) === 'active' && $patient->status !== 'active') {
                app(SubscriptionService::class)->assertRoomFor(app(TenantContext::class)->require(), 'patients');
            }
            $patient->update(self::withConsent($data, $patient));

            return $patient;
        });
    }

    /**
     * Turns the staff's "consent_given" / "messaging_opted_out" switches into stored facts: when the
     * patient agreed to the privacy notice (and which version), and when they opted out of messages.
     * An earlier consent date is never overwritten; unticking "opted out" clears the opt-out.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withConsent(array $data, ?Patient $existing = null): array
    {
        $given = Arr::pull($data, 'consent_given');
        $optedOut = Arr::pull($data, 'messaging_opted_out');

        if ($given && ! $existing?->privacy_consent_at && ! isset($data['privacy_consent_at'])) {
            $data['privacy_consent_at'] = now();
            $data['privacy_notice_version'] = config('privacy.notice_version');
        }
        if ($optedOut !== null) {
            $data['messaging_opted_out_at'] = $optedOut ? ($existing?->messaging_opted_out_at ?? now()) : null;
        }

        return $data;
    }

    /**
     * Enables the patient portal and returns a one-time activation token
     * (only its hash is stored). The caller delivers the link to the patient.
     */
    public function issuePortalInvite(Patient $patient, int $validHours = 72): string
    {
        $token = Str::random(48);

        $patient->forceFill([
            'portal_enabled' => true,
            'portal_invite_token_hash' => hash('sha256', $token),
            'portal_invite_expires_at' => now()->addHours($validHours),
        ])->save();

        return $token;
    }
}
