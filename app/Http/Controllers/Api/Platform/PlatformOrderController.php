<?php

namespace App\Http\Controllers\Api\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\PlatformSetting;
use App\Models\SubscriptionOrder;
use App\Models\Tenant;
use App\Services\Subscriptions\SubscriptionCheckout;
use App\Tenancy\TenantScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * SYSNAC console: clinics' plan purchases waiting for the money to be
 * confirmed, and the bank / UPI details clinics are told to pay to.
 *
 * @tags SYSNAC console
 */
class PlatformOrderController extends Controller
{
    public function __construct(private readonly SubscriptionCheckout $checkout) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['pending', 'paid', 'rejected', 'cancelled'])]]);

        $orders = SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->latest('id')
            ->limit(200)->get();
        $tenants = Tenant::query()->whereIn('id', $orders->pluck('tenant_id')->unique())->get(['id', 'name', 'slug'])->keyBy('id');

        return response()->json([
            'data' => $orders->map(fn (SubscriptionOrder $o) => SubscriptionCheckout::orderPayload($o) + [
                'tenant' => ['id' => $o->tenant_id, 'name' => $tenants[$o->tenant_id]->name ?? '', 'slug' => $tenants[$o->tenant_id]->slug ?? ''],
            ]),
            'meta' => ['pending' => SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->where('status', 'pending')->count()],
        ]);
    }

    /** The money has arrived: start or extend the clinic's plan and record the payment. */
    public function approve(int $order): JsonResponse
    {
        $order = $this->checkout->approve($this->find($order), $this->admin());

        return response()->json(['data' => SubscriptionCheckout::orderPayload($order)]);
    }

    public function reject(Request $request, int $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $order = $this->checkout->reject($this->find($order), $this->admin(), $data['reason']);

        return response()->json(['data' => SubscriptionCheckout::orderPayload($order)]);
    }

    public function paymentDetails(): JsonResponse
    {
        return response()->json(['data' => $this->checkout->paymentDetails() + ['online' => $this->checkout->onlineAvailable()]]);
    }

    public function updatePaymentDetails(Request $request): JsonResponse
    {
        $data = $request->validate([
            'account_name' => ['nullable', 'string', 'max:120'],
            'bank_name' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:34'],
            'ifsc' => ['nullable', 'string', 'regex:/^[A-Za-z]{4}0[A-Za-z0-9]{6}$/'],
            'upi_id' => ['nullable', 'string', 'max:100', 'regex:/^[\w.\-]+@[\w.\-]+$/'],
            'instructions' => ['nullable', 'string', 'max:1000'],
        ]);
        if (isset($data['ifsc'])) {
            $data['ifsc'] = strtoupper($data['ifsc']);
        }

        PlatformSetting::put(SubscriptionCheckout::PAYMENT_DETAILS, $data);

        return $this->paymentDetails();
    }

    private function find(int $id): SubscriptionOrder
    {
        return SubscriptionOrder::query()->withoutGlobalScope(TenantScope::class)->findOrFail($id);
    }

    private function admin(): PlatformAdmin
    {
        /** @var PlatformAdmin $admin */
        $admin = Auth::guard('platform')->user();

        return $admin;
    }
}
