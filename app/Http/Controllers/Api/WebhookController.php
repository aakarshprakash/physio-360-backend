<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Exceptions\DomainRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\PaymentLink;
use App\Models\Tenant;
use App\Services\Billing\InvoiceService;
use App\Services\Payments\RazorpayGateway;
use App\Services\Subscriptions\SubscriptionCheckout;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Payment-provider webhooks. Each clinic configures its own URL
 * (/api/webhooks/razorpay/{clinic-slug}) and secret in Razorpay.
 *
 * @tags Webhooks
 */
class WebhookController extends Controller
{
    /** @unauthenticated */
    /** SYSNAC's own Razorpay account: a clinic paid for its plan online. */
    public function subscription(Request $request, SubscriptionCheckout $checkout): JsonResponse
    {
        if (! $checkout->handleWebhook($request->getContent(), $request->header('X-Razorpay-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        return response()->json(['message' => 'OK']);
    }

    /**
     * SYSNAC's UPI Gateway: a clinic paid for its plan by UPI.
     *
     * @unauthenticated
     */
    public function upiGateway(Request $request, SubscriptionCheckout $checkout): JsonResponse
    {
        if (! $checkout->handleUpiWebhook($request->getContent(), $request->header('X-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        return response()->json(['message' => 'OK']);
    }

    public function razorpay(Request $request, string $slug, RazorpayGateway $gateway, InvoiceService $invoices, TenantContext $context): JsonResponse
    {
        $tenant = Tenant::query()->where('slug', $slug)->first();

        if (! $tenant || ! $gateway->verifyWebhookSignature($tenant, $request->getContent(), $request->header('X-Razorpay-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        if ($request->input('event') !== 'payment_link.paid') {
            return response()->json(['message' => 'Ignored.']);
        }

        return $context->run($tenant, function () use ($request, $invoices) {
            $linkId = $request->input('payload.payment_link.entity.id');
            $payment = $request->input('payload.payment.entity', []);
            $link = PaymentLink::query()->where('gateway', RazorpayGateway::NAME)->where('gateway_link_id', $linkId)->first();

            if (! $link || empty($payment['id'])) {
                return response()->json(['message' => 'Unknown payment link.'], 202);
            }

            try {
                $invoices->recordPayment(
                    Invoice::query()->findOrFail($link->invoice_id),
                    (int) $payment['amount'],
                    PaymentMethod::Online,
                    [
                        'gateway' => RazorpayGateway::NAME,
                        'gateway_payment_id' => $payment['id'],
                        'reference' => ($payment['method'] ?? 'online').' '.$payment['id'],
                        'received_at' => isset($payment['created_at']) ? CarbonImmutable::createFromTimestamp($payment['created_at']) : now(),
                        'notes' => 'Razorpay payment link '.$linkId,
                    ],
                    allowOverpayment: true, // money already received; any excess shows as a refund due
                );
            } catch (DomainRuleViolation $e) {
                // The money is real but the invoice was voided meanwhile: someone must refund it, and retrying will not help.
                report(new RuntimeException("Payment {$payment['id']} was received for invoice #{$link->invoice_id} (clinic #{$link->tenant_id}) but could not be recorded: {$e->getMessage()}", 0, $e));

                return response()->json(['message' => 'Received, but not recorded.'], 202);
            }

            $link->update(['status' => 'paid']);

            return response()->json(['message' => 'Recorded.']);
        });
    }
}
