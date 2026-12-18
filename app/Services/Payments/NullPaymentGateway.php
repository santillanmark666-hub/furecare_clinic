<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use RuntimeException;

/** Default: online payment is not set up. */
final class NullPaymentGateway implements OnlinePaymentGateway
{
    public function isEnabled(): bool
    {
        return false;
    }

    public function checkoutUrl(Invoice $invoice): string
    {
        throw new RuntimeException('Online payment is not set up.');
    }
}
