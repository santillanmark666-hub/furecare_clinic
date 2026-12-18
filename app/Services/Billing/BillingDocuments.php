<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\Payment;
use App\Support\CurrentClinic;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Invoice and receipt PDFs (SPEC 6.7). Receipts are acknowledgement receipts, not
 * BIR official receipts (SPEC 3.7).
 */
final class BillingDocuments
{
    public function __construct(private readonly CurrentClinic $clinic) {}

    public function invoicePdf(Invoice $invoice): string
    {
        $invoice->loadMissing(['owner', 'pet', 'lines', 'payments.refunds', 'payments.receivedBy', 'voidedBy']);

        return Pdf::loadView('pdf.invoice', $this->common() + ['invoice' => $invoice])->setPaper('a4')->output();
    }

    public function receiptPdf(Payment $payment): string
    {
        $payment->loadMissing(['invoice.owner', 'invoice.pet', 'invoice.lines', 'receivedBy', 'refunds']);

        return Pdf::loadView('pdf.receipt', $this->common() + ['payment' => $payment, 'invoice' => $payment->invoice])->setPaper('a5')->output();
    }

    public static function invoiceFilename(Invoice $invoice): string
    {
        return ($invoice->number ?? 'draft-'.$invoice->id).'.pdf';
    }

    public static function receiptFilename(Payment $payment): string
    {
        return 'receipt-'.($payment->invoice->number ?? $payment->invoice_id).'-'.$payment->paid_at->format('Ymd-His').'.pdf';
    }

    /** @return array<string, mixed> */
    private function common(): array
    {
        $settings = $this->clinic->settingsOrNull();

        return [
            'settings' => $settings,
            'branch' => $this->clinic->branch(),
            'clinicName' => $settings->clinic_name ?? $this->clinic->branch()->name,
        ];
    }
}
