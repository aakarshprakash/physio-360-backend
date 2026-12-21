<?php

namespace App\Services\Clinical;

use App\Audit\AuditLogger;
use App\Exceptions\DomainRuleViolation;
use App\Models\Appointment;
use App\Models\Document;
use App\Models\Enquiry;
use App\Models\ExerciseLog;
use App\Models\Feedback;
use App\Models\Invoice;
use App\Models\Message;
use App\Models\OnlineBooking;
use App\Models\Patient;
use App\Models\PatientInsurancePolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A patient's right to erasure (DPDP Act s.12), within what the law lets a clinic keep.
 *
 * Everything that identifies or contacts the person is removed or blanked. Records the
 * clinic must retain stay but point at an anonymous (pseudonymous: the MRN remains) patient:
 * invoices and payments (tax/accounting law), signed clinical notes and signed consent forms
 * (medical-record rules; the database refuses to change them). Not rewritten: free text a
 * clinician wrote into signed notes, treatment plans and progress entries, notes on payments, and
 * entries already in the append-only audit log.
 */
class PatientErasure
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** $force skips the pending-work checks; only a clinic closing its account may, since nothing will be left to settle. */
    public function erase(Patient $patient, string $reason, bool $force = false): Patient
    {
        $removed = [];
        $files = [];

        $erased = DB::transaction(function () use ($patient, $reason, $force, &$removed, &$files) {
            // Lock first, then check: two requests, or a booking racing the erase, must not slip past the checks.
            $locked = Patient::query()->withTrashed()->lockForUpdate()->findOrFail($patient->id);
            if ($locked->erased_at) {
                throw new DomainRuleViolation('This patient has already been erased.', 'already_erased');
            }
            if (! $force) {
                $this->assertNothingPending($locked);
            }

            $files = Document::query()->where('patient_id', $locked->id)->pluck('path')->push($locked->photo_path)->filter()->all();
            $phoneIndex = $locked->phone_index;
            $emailIndex = $locked->email_index;

            $removed['documents'] = Document::query()->where('patient_id', $locked->id)->delete();
            $removed['messages'] = Message::query()->where('patient_id', $locked->id)->delete();
            // Leads from the same phone number or email are the same person's data, converted or not.
            $removed['booking_requests'] = OnlineBooking::query()
                ->where(fn ($q) => $q->where('patient_id', $locked->id)->when($phoneIndex, fn ($q) => $q->orWhere('phone_index', $phoneIndex)))
                ->delete();
            $removed['enquiries'] = Enquiry::query() // activities cascade
                ->where(fn ($q) => $q->where('converted_patient_id', $locked->id)
                    ->when($phoneIndex, fn ($q) => $q->orWhere('phone_index', $phoneIndex))
                    ->when($emailIndex, fn ($q) => $q->orWhere('email_index', $emailIndex)))
                ->delete();

            $removed['appointments_blanked'] = Appointment::query()->where('patient_id', $locked->id)
                ->update(['notes' => null, 'home_visit_address' => null, 'cancellation_reason' => null]);
            $removed['feedback_blanked'] = Feedback::query()->where('patient_id', $locked->id)->whereNotNull('comment')->update(['comment' => null]);
            $removed['exercise_logs_blanked'] = ExerciseLog::query()->where('patient_id', $locked->id)->whereNotNull('notes')->update(['notes' => null]);
            $removed['invoice_notes_blanked'] = Invoice::query()->where('patient_id', $locked->id)->whereNotNull('notes')->update(['notes' => null]);
            // Quietly: a model event would copy the old member id into the append-only audit log.
            $removed['insurance_policies_blanked'] = PatientInsurancePolicy::query()->where('patient_id', $locked->id)->get()
                ->each(fn (PatientInsurancePolicy $p) => $p->forceFill(['policy_number' => 'erased', 'member_id' => null])->saveQuietly())->count();

            $locked->forceFill([
                'first_name' => 'Erased', 'last_name' => null, 'date_of_birth' => null, 'gender' => null,
                'phone' => null, 'phone_index' => null, 'email' => null, 'email_index' => null, 'address' => null,
                'city' => null, 'occupation' => null, 'referred_by' => null,
                'emergency_contact_name' => null, 'emergency_contact_phone' => null,
                'medical_history' => null, 'allergies' => null, 'notes' => null, 'photo_path' => null,
                'portal_enabled' => false, 'portal_password' => null, 'portal_invite_token_hash' => null,
                'portal_invite_expires_at' => null, 'remember_token' => null,
                'status' => 'inactive', 'erased_at' => now(),
            ])->saveQuietly();
            $locked->deleteQuietly();

            $this->audit->record('patient_erased', $locked, [], ['reason' => $reason, 'removed' => $removed]);

            return $locked;
        });

        $this->deleteFiles($erased, $files);

        return $erased;
    }

    /** After commit, so a rolled-back erasure never loses files. Includes the patient's whole folder to catch orphans. */
    private function deleteFiles(Patient $patient, array $paths): void
    {
        $disk = Storage::disk(config('filesystems.private_disk'));

        try {
            foreach ($paths as $path) {
                $disk->delete($path);
            }
            $disk->deleteDirectory("tenants/{$patient->tenant_id}/patients/{$patient->id}");
        } catch (Throwable $e) {
            // The records are already gone; make sure someone sees that files may remain. No personal data in the message.
            report(new \RuntimeException("Patient #{$patient->id} (tenant {$patient->tenant_id}) was erased but some files could not be deleted: {$e->getMessage()}", 0, $e));
        }
    }

    /** Erasure cannot be undone, so it waits for treatment to be finished and dues to be settled. */
    private function assertNothingPending(Patient $patient): void
    {
        $upcoming = Appointment::query()->where('patient_id', $patient->id)
            ->whereIn('status', ['scheduled', 'confirmed'])->where('starts_at', '>', now())->exists();
        if ($upcoming) {
            throw new DomainRuleViolation('This patient has upcoming appointments. Cancel them before erasing.', 'erasure_upcoming_appointments');
        }

        if ($patient->invoices()->where('status', 'draft')->exists()) {
            throw new DomainRuleViolation('This patient has draft invoices. Delete or post them before erasing.', 'erasure_draft_invoices');
        }

        $owes = $patient->invoices()->where('status', 'posted')->get()->contains(fn ($invoice) => $invoice->balance_minor > 0);
        if ($owes) {
            throw new DomainRuleViolation('This patient has unpaid invoices. Settle or void them before erasing.', 'erasure_unpaid_invoices');
        }
    }
}
