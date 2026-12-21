<?php

namespace App\Http\Controllers\Api\Staff;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Tenancy\ClinicClosure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Closing the whole clinic account. Only an owner may, and only with their password and the clinic's name. */
class ClinicClosureController extends Controller
{
    public function __construct(private readonly ClinicClosure $closure) {}

    public function show(Request $request): JsonResponse
    {
        return $this->state($this->clinicOfOwner($request));
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $this->clinicOfOwner($request);
        $data = $request->validate([
            'password' => ['required', 'current_password:sanctum'],
            'confirm_name' => ['required', 'string'],
        ]);
        if (trim($data['confirm_name']) !== trim($tenant->name)) {
            throw ValidationException::withMessages(['confirm_name' => 'Type the clinic name exactly as shown.']);
        }

        $this->closure->request($tenant);

        return $this->state($tenant);
    }

    public function destroy(Request $request): JsonResponse
    {
        $tenant = $this->clinicOfOwner($request);
        $this->closure->cancel($tenant);

        return $this->state($tenant);
    }

    private function clinicOfOwner(Request $request): Tenant
    {
        abort_unless($request->user()->hasRole(Role::Owner->value), 403, 'Only the clinic owner can close the account.');

        return Tenant::query()->findOrFail($request->user()->tenant_id);
    }

    private function state(Tenant $tenant): JsonResponse
    {
        return response()->json(['data' => [
            'closed' => $tenant->closed_at !== null,
            'closes_at' => $this->closure->closesAt($tenant)?->utc()->toIso8601ZuluString(),
            'immediate' => ! $this->closure->hasEverPaid($tenant),
            'grace_days' => ClinicClosure::GRACE_DAYS,
        ]]);
    }
}
