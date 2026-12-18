<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Models\Invoice;
use App\Models\Payment;
use App\Services\AccessLogger;
use App\Services\Billing\BillingDocuments;
use Symfony\Component\HttpFoundation\Response;

/** Invoice and receipt PDFs in the browser for printing; logged as PRINT (SPEC 6.7). */
class BillingDocumentController extends Controller
{
    public function invoice(Invoice $invoice, BillingDocuments $docs, AccessLogger $accessLog): Response
    {
        $accessLog->log(AccessAction::PRINT, $invoice, ownerId: $invoice->owner_id, details: ['document' => 'invoice']);

        return $this->pdf($docs->invoicePdf($invoice), BillingDocuments::invoiceFilename($invoice));
    }

    public function receipt(Payment $payment, BillingDocuments $docs, AccessLogger $accessLog): Response
    {
        $accessLog->log(AccessAction::PRINT, $payment, ownerId: $payment->invoice->owner_id, details: ['document' => 'receipt']);

        return $this->pdf($docs->receiptPdf($payment), BillingDocuments::receiptFilename($payment));
    }

    private function pdf(string $content, string $name): Response
    {
        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
