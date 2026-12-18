<?php

namespace App\Services\Payments;

use App\Models\Invoice;

/**
 * Integration point for online payment (SPEC 6.10: interface only). A real gateway (GCash, Maya,
 * card) would create a checkout for an invoice and return the URL to send the owner to; payments
 * it confirms would be recorded through the Billing service like any other payment.
 */
interface OnlinePaymentGateway
{
    public function isEnabled(): bool;

    /** @return string URL of the hosted checkout for the invoice's balance. */
    public function checkoutUrl(Invoice $invoice): string;
}
