<?php

namespace App\Http\Controllers\Api\Staff;

use App\Audit\AuditLogger;
use App\Enums\AppointmentStatus;
use App\Enums\InvoiceStatus;
use App\Enums\TreatmentPlanStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Assessment;
use App\Models\ClinicalNote;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Patient;
use App\Models\ProgressEntry;
use App\Models\TreatmentPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Where a patient is in the course of care: register, book, assess, plan,
 * treat, track progress, bill and follow up. Drives the checklist on the
 * patient page so the next step is always one click away.
 *
 * @tags Staff · Patients
 */
class PatientJourneyController extends Controller
{
    public function __invoke(Request $request, Patient $patient): JsonResponse
    {
        Gate::authorize('view', $patient);
        app(AuditLogger::class)->viewed($patient);
        $user = $request->user();
        $clinical = $user->can('viewClinical', $patient);

        $appointments = Appointment::query()->where('patient_id', $patient->id);
        $next = (clone $appointments)->whereIn('status', [AppointmentStatus::Scheduled, AppointmentStatus::Confirmed])
            ->where('starts_at', '>=', now())->orderBy('starts_at')->first(['id', 'starts_at']);
        $current = (clone $appointments)->whereIn('status', [AppointmentStatus::CheckedIn, AppointmentStatus::InProgress])
            ->orderByDesc('starts_at')->first(['id', 'starts_at']);
        $completedIds = (clone $appointments)->where('status', AppointmentStatus::Completed)->pluck('id');

        $data = [
            'registered_on' => $patient->created_at?->toDateString(),
            'appointments' => [
                'total' => (clone $appointments)->whereNotIn('status', [AppointmentStatus::Cancelled])->count(),
                'completed' => $completedIds->count(),
                'next' => $next ? ['id' => $next->id, 'starts_at' => $next->starts_at->utc()->toIso8601ZuluString()] : null,
                'in_clinic' => $current ? ['id' => $current->id, 'starts_at' => $current->starts_at->utc()->toIso8601ZuluString()] : null,
            ],
            'billing' => null,
            'clinical' => null,
        ];

        if ($user->can('billing.view')) {
            $open = Invoice::query()->where('patient_id', $patient->id)->where('status', InvoiceStatus::Posted)->get(['total_minor', 'amount_paid_minor', 'amount_credited_minor']);
            $billed = InvoiceItem::query()->whereIn('appointment_id', $completedIds)
                ->whereHas('invoice', fn ($q) => $q->where('status', '!=', InvoiceStatus::Void))->distinct()->count('appointment_id');

            $data['billing'] = [
                'balance_minor' => (int) $open->sum(fn (Invoice $i) => $i->balance_minor),
                'unbilled_visits' => max(0, $completedIds->count() - $billed),
            ];
        }

        if ($clinical) {
            $assessments = Assessment::query()->where('patient_id', $patient->id)->orderBy('assessed_at')->get(['id', 'assessed_at', 'pain_score']);
            $plan = TreatmentPlan::query()->where('patient_id', $patient->id)
                ->orderByRaw("FIELD(status, 'active', 'draft', 'completed', 'cancelled')")->latest('start_date')
                ->withCount('sessions')->first();
            $pain = ProgressEntry::query()->where('patient_id', $patient->id)->whereNotNull('pain_score')->orderBy('recorded_on')->orderBy('id')->pluck('pain_score');

            $data['clinical'] = [
                'assessments' => $assessments->count(),
                'first_assessment_id' => $assessments->first()?->id,
                'latest_assessment_id' => $assessments->count() > 1 ? $assessments->last()->id : null,
                'plan' => $plan ? [
                    'id' => $plan->id,
                    'title' => $plan->title,
                    'status' => $plan->status->value,
                    'planned_sessions' => $plan->targetSessions(),
                    'sessions_done' => (int) $plan->sessions_count,
                    'completed_on' => $plan->completed_on?->toDateString(),
                ] : null,
                'sessions' => ClinicalNote::query()->where('patient_id', $patient->id)->count(),
                'pain' => ['first' => $pain->first(), 'latest' => $pain->count() > 1 ? $pain->last() : null, 'readings' => $pain->count()],
                'discharged' => $plan?->status === TreatmentPlanStatus::Completed,
            ];
        }

        return response()->json(['data' => $data]);
    }
}
