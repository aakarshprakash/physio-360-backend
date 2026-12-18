<?php

namespace App\Services\Tenancy;

use App\Audit\AuditLogger;
use App\Auth\SessionRevoker;
use App\Enums\TenantStatus;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Enquiry;
use App\Models\LeaveRequest;
use App\Models\Message;
use App\Models\OnlineBooking;
use App\Models\Patient;
use App\Models\SalaryStructure;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Clinical\PatientErasure;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Closing a clinic account. A clinic that never paid is closed at once; a paying clinic gets a
 * grace period to change its mind and export its data. Then patients, leads, staff identities,
 * messages and every stored file go.
 *
 * Like PatientErasure this anonymises rather than deletes rows: database triggers refuse to
 * delete invoices, payments, signed notes and audit entries. Not rewritten, for the same reason
 * or because it is SYSNAC's own record: the clinic's name and subscription payments, signer names on
 * consent forms, free text inside clinical records, support tickets, and past audit entries.
 */
class ClinicClosure
{
    public const GRACE_DAYS = 30;

    public function __construct(
        private readonly PatientErasure $patients,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    public function hasEverPaid(Tenant $tenant): bool
    {
        return $this->context->run($tenant, fn () => SubscriptionPayment::query()->exists()
            || SubscriptionOrder::query()->where('status', 'paid')->exists()
            // A bank transfer waiting to be checked: their money may be on its way.
            || SubscriptionOrder::query()->where('status', 'pending')->where('method', 'manual')->exists());
    }

    /** Returns true when the clinic was closed right away, false when the grace period started. */
    public function request(Tenant $tenant): bool
    {
        if (! $tenant->closure_requested_at) {
            $tenant->forceFill(['closure_requested_at' => now()])->save(); // audited by the model
        }
        if ($this->hasEverPaid($tenant)) {
            return false;
        }
        $this->close($tenant);

        return true;
    }

    public function cancel(Tenant $tenant): void
    {
        $tenant->forceFill(['closure_requested_at' => null])->save();
    }

    public function closesAt(Tenant $tenant): ?Carbon
    {
        return $tenant->closure_requested_at?->copy()->addDays(self::GRACE_DAYS);
    }

    /** Clinics whose grace period has passed, plus any whose erasure was interrupted. */
    public function due(): Collection
    {
        return Tenant::query()->whereNull('closed_at')
            ->where(fn ($q) => $q->where('status', TenantStatus::Closed)->orWhere('closure_requested_at', '<=', now()->subDays(self::GRACE_DAYS)))
            ->get();
    }

    /** Every step can be repeated, so a failed run is simply finished by the next one. */
    public function close(Tenant $tenant): void
    {
        // Block sign-in first, so nothing new is added while data is being erased.
        $tenant->forceFill(['status' => TenantStatus::Closed])->save();

        $this->context->run($tenant, function () use ($tenant) {
            Patient::query()->withTrashed()->whereNull('erased_at')->lazyById(200)
                ->each(fn (Patient $patient) => $this->patients->erase($patient, 'Clinic account closed', force: true));

            DB::transaction(function () use ($tenant) {
                Enquiry::query()->delete(); // activities cascade
                OnlineBooking::query()->delete();
                Message::query()->delete();
                Branch::query()->update(['phone' => null, 'email' => null, 'address' => null, 'city' => null, 'latitude' => null, 'longitude' => null]);
                $this->anonymiseStaff();

                // Files before closed_at: if storage fails, the clinic stays due and is retried.
                $this->deleteFiles($tenant);

                $tenant->forceFill([
                    'closed_at' => now(), 'email' => null, 'phone' => null, 'address' => null, 'tax_number' => null,
                    'gateway_credentials' => null, 'logo_path' => null, 'settings' => null,
                ])->saveQuietly();
                $this->audit->record('clinic_closed', $tenant);
            });
        });
    }

    /** Quietly throughout: a model event would copy the old values into the append-only audit log. */
    private function anonymiseStaff(): void
    {
        AttendanceRecord::query()->update(['notes' => null, 'check_in_lat' => null, 'check_in_lng' => null, 'check_out_lat' => null, 'check_out_lng' => null]);
        LeaveRequest::query()->update(['reason' => null, 'decision_note' => null]);
        SalaryStructure::query()->update(['bank_account' => null, 'tax_id' => null]);

        $staff = User::query()->get();
        $staff->each(function (User $user) {
            SessionRevoker::everywhere($user);
            Password::broker('users')->deleteToken($user); // keyed by email, so before the email goes
            $user->forceFill([
                'name' => 'Former staff', 'email' => "closed-{$user->id}@closed.invalid", 'phone' => null, 'gender' => null, 'title' => null,
                'specialization' => null, 'qualification' => null, 'registration_number' => null, 'employee_code' => null,
                'date_of_birth' => null, 'joined_on' => null, 'address' => null, 'emergency_contact_name' => null,
                'emergency_contact_phone' => null, 'hr_notes' => null, 'avatar_path' => null,
                'is_active' => false, 'password' => Str::random(40), 'remember_token' => null,
            ])->saveQuietly();
        });
    }

    private function deleteFiles(Tenant $tenant): void
    {
        $disk = Storage::disk(config('filesystems.private_disk'));
        $folder = "tenants/{$tenant->id}";

        if ($disk->directoryExists($folder) && ! $disk->deleteDirectory($folder)) {
            throw new RuntimeException("Files of clinic #{$tenant->id} could not be deleted.");
        }
    }
}
