<?php

namespace App\Audit;

use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class AuditLogger
{
    private const VIEWED_WINDOW_MINUTES = 10;

    public function __construct(private readonly TenantContext $tenants) {}

    public function record(string $event, ?Model $subject = null, array $old = [], array $new = [], ?int $tenantId = null): AuditLog
    {
        [$actorType, $actor] = $this->actor();
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();

        return AuditLog::query()->create([
            'tenant_id' => $tenantId ?? $this->subjectTenantId($subject) ?? $this->tenants->id(),
            'actor_type' => $actorType,
            'actor_id' => $actor?->getKey(),
            'actor_name' => $actor instanceof Patient ? 'Patient' : $actor?->getAttribute('name'), // never a patient's name: the log cannot be scrubbed
            'event' => $event,
            'auditable_type' => $subject ? class_basename($subject) : null,
            'auditable_id' => $subject?->getKey(),
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request ? substr((string) $request->userAgent(), 0, 255) : null,
            'created_at' => now(),
        ]);
    }

    /** Someone opened a patient's record or a document with patient data. Subject only, no data; never breaks the read. */
    public function viewed(Model $subject): void
    {
        try {
            // One entry per person, record and screen per window: refetch-on-focus and app refreshes would flood the log.
            [$type, $actor] = $this->actor();
            $key = 'audit-viewed:'.hash('sha256', $type.':'.$actor?->getKey().':'.$subject::class.':'.$subject->getKey().':'.request()->path());
            if (Cache::add($key, true, now()->addMinutes(self::VIEWED_WINDOW_MINUTES))) {
                $this->record('viewed', $subject);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A wrong password. For a clinic account ($account: a staff member or patient) it goes into that clinic's
     * audit log; for an unknown address or a console operator, into the application log. Never the password.
     */
    public function loginFailed(?Model $account, string $email): void
    {
        $email = strtolower(trim($email));
        try {
            if ($account instanceof User) {
                $this->record('login_failed', $account, [], ['email' => $email]);
            } elseif ($account instanceof Patient) {
                $this->record('login_failed', $account); // the log cannot be scrubbed on erasure, so no patient email
            } else {
                Log::warning('Failed sign-in', ['email' => $email, 'ip' => request()->ip(), 'account' => $account ? class_basename($account) : 'unknown']);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function subjectTenantId(?Model $subject): ?int
    {
        if ($subject instanceof Tenant) {
            return $subject->id;
        }

        return $subject ? ($subject->getAttributes()['tenant_id'] ?? null) : null;
    }

    /** @return array{0: string, 1: Model|null} */
    private function actor(): array
    {
        // "sanctum" covers staff on the mobile app (bearer token).
        foreach (['web' => 'user', 'sanctum' => 'user', 'patient' => 'patient', 'platform' => 'platform'] as $guard => $type) {
            $user = Auth::guard($guard)->user();
            if ($user instanceof User || $user instanceof Patient || $user instanceof PlatformAdmin) {
                return [$type, $user];
            }
        }

        return ['system', null];
    }
}
