<?php

namespace App\Http\Controllers\Api;

use App\Enums\InvoiceStatus;
use App\Http\Controllers\Api\Staff\InvoiceController;
use App\Http\Controllers\Api\Staff\ReceiptController;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Tenant;
use App\Services\Pdf\PdfRenderer;
use App\Tenancy\TenantContext;
use Illuminate\Http\Response;

/**
 * Bill and receipt PDFs opened from a link the clinic sent the patient. The
 * route is signed and expires (see BillShareController), so no login.
 *
 * @tags Public
 */
class PublicBillController extends Controller
{
    public function __construct(private readonly TenantContext $context, private readonly PdfRenderer $pdf) {}

    /** @unauthenticated */
    public function invoice(string $slug, int $id): Response
    {
        return $this->context->run($this->tenant($slug), function () use ($id) {
            $invoice = Invoice::query()->whereNotIn('status', [InvoiceStatus::Draft, InvoiceStatus::Void])->with('patient')->findOrFail($id);

            return InvoiceController::renderPdf($invoice, $this->pdf, $invoice->patient->preferred_language);
        });
    }

    /** @unauthenticated */
    public function receipt(string $slug, int $id): Response
    {
        return $this->context->run($this->tenant($slug), function () use ($id) {
            $payment = Payment::query()->where('type', 'payment')->with(['invoice.patient', 'invoice.tenant', 'receiver:id,name'])->findOrFail($id);

            return ReceiptController::render($payment, $this->pdf, PdfRenderer::locale($payment->invoice->patient->preferred_language));
        });
    }

    private function tenant(string $slug): Tenant
    {
        $tenant = Tenant::query()->where('slug', $slug)->first();
        abort_unless($tenant?->isActive(), 404);

        return $tenant;
    }
}
