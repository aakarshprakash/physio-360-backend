<?php

namespace App\Http\Controllers\Api\Staff;

use App\Audit\AuditLogger;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Mail\PublicHost;
use App\Services\Mail\SmtpSettings;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The clinic's own outgoing mail server, on every plan. Without one, its email
 * goes out through SYSNAC's.
 *
 * @tags Staff · Settings
 */
class ClinicEmailController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit) {}

    public function show(): JsonResponse
    {
        Gate::authorize('settings.manage');

        return $this->payload($this->context->require());
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('settings.manage');
        $tenant = $this->context->require();
        $smtp = SmtpSettings::fromRequest($request, SmtpSettings::forClinic($tenant));
        try {
            PublicHost::resolve($smtp['host']);
        } catch (DomainRuleViolation $e) {
            throw ValidationException::withMessages(['host' => $e->getMessage()]);
        }

        return $this->save($tenant, SmtpSettings::seal($smtp));
    }

    public function destroy(): JsonResponse
    {
        Gate::authorize('settings.manage');

        return $this->save($this->context->require(), null);
    }

    /** Send a test email to whoever asks, through the saved mail server. */
    public function test(Request $request): JsonResponse
    {
        Gate::authorize('settings.manage');
        if (! SmtpSettings::forClinic($this->context->require())) {
            throw new DomainRuleViolation('Save your mail server first.', 'smtp_not_configured');
        }
        SmtpSettings::sendTest($request->user()->email);

        return response()->json(['data' => ['sent_to' => $request->user()->email]]);
    }

    private function save(Tenant $tenant, ?array $smtp): JsonResponse
    {
        $others = collect($tenant->gateway_credentials ?? [])->except(SmtpSettings::KEY)->all();
        $tenant->forceFill(['gateway_credentials' => ($smtp ? [SmtpSettings::KEY => $smtp] + $others : $others) ?: null])->save();
        $this->audit->record('email_settings_changed', $tenant, [], ['host' => $smtp['host'] ?? null, 'username' => $smtp['username'] ?? null]);

        return $this->payload($tenant);
    }

    private function payload(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => ['smtp' => SmtpSettings::describe(SmtpSettings::forClinic($tenant))]]);
    }
}
