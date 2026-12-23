<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Scheduling\OnlineBookingService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The "Set up your clinic" walkthrough for a new customer. A step is done when
 * the clinic's own data shows it (a patient exists, a second staff member was
 * added...), or when the owner marks it done by hand. Dismissal is per clinic.
 */
class SetupGuideController extends Controller
{
    public function __construct(private readonly TenantContext $context) {}

    /** In the order that gets a clinic to its first paid visit fastest. */
    private const STEPS = ['profile', 'services', 'team', 'booking', 'patient', 'appointment', 'invoice'];

    public function show(): JsonResponse
    {
        Gate::authorize('settings.manage');

        return response()->json(['data' => $this->payload()]);
    }

    public function update(Request $request): JsonResponse
    {
        Gate::authorize('settings.manage');
        $data = $request->validate([
            'done' => ['sometimes', 'string', 'in:'.implode(',', self::STEPS)],
            'dismissed' => ['sometimes', 'boolean'],
        ]);

        $tenant = $this->tenant();
        $guide = $tenant->setting('setup_guide', []);
        if (isset($data['done'])) {
            $guide['done'] = array_values(array_unique([...($guide['done'] ?? []), $data['done']]));
        }
        if (isset($data['dismissed'])) {
            $guide['dismissed'] = $data['dismissed'];
        }
        $tenant->settings = array_merge($tenant->settings ?? [], ['setup_guide' => $guide]);
        $tenant->save();

        return response()->json(['data' => $this->payload()]);
    }

    private function tenant(): Tenant
    {
        return $this->context->tenant() ?? abort(404);
    }

    private function payload(): array
    {
        $tenant = $this->tenant();
        $manual = $tenant->setting('setup_guide.done', []);
        $auto = [
            'profile' => filled($tenant->phone) && filled($tenant->address),
            // The starter price list is created with the clinic; an edit afterwards means the owner has reviewed it.
            'services' => Service::query()->whereColumn('updated_at', '>', 'created_at')->exists(),
            'team' => User::query()->where('is_active', true)->count() > 1,
            // Same default as the booking page itself: on until the clinic turns it off.
            'booking' => app(OnlineBookingService::class)->settings($tenant)['enabled'],
            'patient' => Patient::query()->exists(),
            'appointment' => Appointment::query()->exists(),
            'invoice' => Invoice::query()->exists(),
        ];
        $steps = array_map(fn (string $key) => ['key' => $key, 'done' => $auto[$key] || in_array($key, $manual, true)], self::STEPS);

        return [
            'steps' => $steps,
            'completed' => count(array_filter($steps, fn ($s) => $s['done'])),
            'total' => count($steps),
            'dismissed' => (bool) $tenant->setting('setup_guide.dismissed', false),
        ];
    }
}
