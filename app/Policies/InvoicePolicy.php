<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\User;

class InvoicePolicy
{
    public function view(User $user, Invoice $invoice): bool
    {
        return Permissions::allows($user->role, 'billing.view');
    }

    public function create(User $user): bool
    {
        return Permissions::allows($user->role, 'billing.create-invoice');
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return Permissions::allows($user->role, 'billing.create-invoice')
            && $invoice->status === InvoiceStatus::DRAFT;
    }

    public function takePayment(User $user, Invoice $invoice): bool
    {
        return Permissions::allows($user->role, 'billing.take-payment')
            && in_array($invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID], true);
    }

    public function void(User $user, Invoice $invoice): bool
    {
        return Permissions::allows($user->role, 'billing.void') && $invoice->status !== InvoiceStatus::VOID;
    }

    public function refund(User $user, Invoice $invoice): bool
    {
        return Permissions::allows($user->role, 'billing.refund');
    }
}
