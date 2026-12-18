<?php

namespace App\Services\Billing;

use App\Enums\AccessAction;
use App\Enums\ApprovalStatus;
use App\Enums\InvoiceLineSource;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Models\CareRecord;
use App\Models\DiscountApproval;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\LabPanel;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\ProcedureDone;
use App\Models\Refund;
use App\Models\ServiceType;
use App\Models\User;
use App\Models\Visit;
use App\Services\AccessLogger;
use App\Services\Inventory\Stock;
use App\Support\CurrentClinic;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Billing (SPEC 6.7). Money is in centavos. Prices include VAT; when the clinic is
 * VAT-registered the VAT inside the total is shown (total × rate / (100 + rate)).
 *
 * Life of an invoice: DRAFT (lines can change; filled from the visit automatically)
 * → finalise (number assigned, counter items taken from stock) → UNPAID / PARTLY_PAID
 * / PAID as payments and refunds come in. VOID needs an admin and a reason, and only
 * when nothing is left paid; voided invoices stay visible.
 */
final class Invoices
{
    public function __construct(
        private readonly CurrentClinic $clinic,
        private readonly AccessLogger $accessLog,
        private readonly InvoiceNumbers $numbers,
        private readonly Stock $stock,
    ) {}

    // ---------------------------------------------------------------- drafts

    /**
     * The visit's draft invoice, created if needed and filled from the visit. When the
     * visit's invoice is already final and something new became billable (medicine
     * dispensed later), a second draft is opened for it; otherwise the final invoice
     * is returned unchanged.
     */
    public function draftForVisit(Visit $visit): Invoice
    {
        $invoice = DB::transaction(function () use ($visit): Invoice {
            Visit::query()->whereKey($visit->id)->lockForUpdate()->first();

            $draft = Invoice::query()->where('visit_id', $visit->id)->where('status', InvoiceStatus::DRAFT)->latest('created_at')->first();
            if ($draft) {
                return $draft;
            }
            $final = Invoice::query()->where('visit_id', $visit->id)->where('status', '!=', InvoiceStatus::VOID)->latest('created_at')->first();
            if ($final && array_diff_key($this->billable($visit), $this->billedSources($visit)) === []) {
                return $final;
            }

            $invoice = Invoice::query()->create([
                'branch_id' => $visit->branch_id ?? $this->clinic->branch()->id,
                'owner_id' => $visit->pet->owner_id,
                'pet_id' => $visit->pet_id,
                'visit_id' => $visit->id,
                'status' => InvoiceStatus::DRAFT,
            ]);
            $this->accessLog->log(AccessAction::CREATE, $invoice, ownerId: $invoice->owner_id);

            return $invoice;
        });

        $this->syncFromVisit($invoice);

        return $invoice->refresh();
    }

    /** A draft with no visit, for counter sales (food, supplies). */
    public function draftForOwner(Owner $owner, ?string $petId = null): Invoice
    {
        $invoice = Invoice::query()->create([
            'branch_id' => $this->clinic->branch()->id,
            'owner_id' => $owner->id,
            'pet_id' => $petId,
            'status' => InvoiceStatus::DRAFT,
        ]);
        $this->accessLog->log(AccessAction::CREATE, $invoice, ownerId: $owner->id);

        return $invoice;
    }

    /**
     * Adds lines for everything billable on the visit that is not on the invoice yet:
     * the appointment's service, procedures, care items, lab panels and dispensed
     * prescriptions. Lines whose source was removed from the visit are removed too.
     * Only drafts change; a finalised invoice is never touched.
     */
    public function syncFromVisit(Invoice $invoice): void
    {
        if ($invoice->status !== InvoiceStatus::DRAFT || $invoice->visit_id === null) {
            return;
        }

        DB::transaction(function () use ($invoice): void {
            $visit = Visit::query()->findOrFail($invoice->visit_id);
            $wanted = $this->billable($visit);
            $billedElsewhere = $this->billedSources($visit, exceptInvoiceId: $invoice->id);

            $existing = InvoiceLine::query()->where('invoice_id', $invoice->id)->whereNotNull('source_id')
                ->where(fn ($q) => $q->where('source_type', '!=', InvoiceLineSource::ITEM)->orWhere('stock_deducted', true))
                ->get()->keyBy('source_id');

            foreach ($wanted as $sourceId => [$type, $description, $qty, $price, $itemId, $deducted]) {
                if ($existing->has($sourceId) || isset($billedElsewhere[$sourceId])) {
                    continue;
                }
                InvoiceLine::query()->create([
                    'invoice_id' => $invoice->id, 'source_type' => $type, 'source_id' => $sourceId, 'item_id' => $itemId,
                    'pet_id' => $visit->pet_id, 'description' => $description, 'quantity' => $qty,
                    'unit_price' => $price, 'discount' => 0, 'line_total' => Money::times($qty, $price), 'stock_deducted' => $deducted,
                ]);
            }

            // Visit items removed while the invoice is still a draft.
            foreach ($existing as $sourceId => $line) {
                if (! isset($wanted[$sourceId]) && $this->isVisitSource($visit, (string) $sourceId)) {
                    $line->delete();
                }
            }

            $this->recalculate($invoice);
        });
    }

    /**
     * Everything billable on the visit, keyed by the source record's id: the
     * appointment's service, procedures, care items, lab panels, dispensed prescriptions.
     *
     * @return array<string, array{0: InvoiceLineSource, 1: string, 2: string, 3: int, 4: string|null, 5: bool}>
     */
    private function billable(Visit $visit): array
    {
        $visit->loadMissing(['appointment.serviceType', 'procedures.serviceType', 'careRecords.vaccineProduct', 'labPanels.template', 'prescriptions.item']);

        $wanted = [];
        if ($visit->appointment?->serviceType) {
            $s = $visit->appointment->serviceType;
            $wanted[$visit->appointment->id] = [InvoiceLineSource::SERVICE, $s->name, '1', (int) $s->price, null, false];
        }
        foreach ($visit->procedures as $p) {
            /** @var ProcedureDone $p */
            $wanted[$p->id] = [InvoiceLineSource::SERVICE, $p->serviceType->name, (string) $p->quantity, (int) $p->serviceType->price, null, false];
        }
        foreach ($visit->careRecords as $c) {
            /** @var CareRecord $c */
            $item = $c->vaccineProduct?->inventory_item_id ? InventoryItem::query()->find($c->vaccineProduct->inventory_item_id) : null;
            $wanted[$c->id] = [InvoiceLineSource::ITEM, $c->vaccineProduct->name ?? __('records.care_kind.'.$c->kind->value), '1', (int) ($item->selling_price ?? 0), $item?->id, true];
        }
        foreach ($visit->labPanels as $l) {
            /** @var LabPanel $l */
            $wanted[$l->id] = [InvoiceLineSource::SERVICE, $l->template->name ?? __('records.labs.title'), '1', (int) ($l->template->price ?? 0), null, false];
        }
        foreach ($visit->prescriptions as $rx) {
            /** @var Prescription $rx */
            if ($rx->dispensed_at !== null) {
                $wanted[$rx->id] = [InvoiceLineSource::ITEM, $rx->item->name, (string) $rx->quantity, (int) $rx->item->selling_price, $rx->item_id, true];
            }
        }

        return $wanted;
    }

    /** @return array<string, bool> source ids already on the visit's other live invoices (all true) */
    private function billedSources(Visit $visit, ?string $exceptInvoiceId = null): array
    {
        return InvoiceLine::query()
            ->whereIn('invoice_id', Invoice::query()->where('visit_id', $visit->id)->where('status', '!=', InvoiceStatus::VOID)
                ->when($exceptInvoiceId, fn ($q) => $q->whereKeyNot($exceptInvoiceId))->select('id'))
            ->whereNotNull('source_id')
            ->pluck('source_id')
            ->mapWithKeys(fn ($id) => [(string) $id => true])
            ->all();
    }

    public function addService(Invoice $invoice, ServiceType $service, string $quantity = '1'): InvoiceLine
    {
        return $this->addLine($invoice, InvoiceLineSource::SERVICE, $service->name, $quantity, $service->price, $service->id);
    }

    /** Counter item (food, supplies). Its stock is taken when the invoice is finalised. */
    public function addItem(Invoice $invoice, InventoryItem $item, string $quantity): InvoiceLine
    {
        return $this->addLine($invoice, InvoiceLineSource::ITEM, $item->name, $quantity, $item->selling_price, $item->id, $item->id);
    }

    public function addManual(Invoice $invoice, string $description, string $quantity, int $unitPrice): InvoiceLine
    {
        return $this->addLine($invoice, InvoiceLineSource::MANUAL, $description, $quantity, $unitPrice);
    }

    public function updateLine(InvoiceLine $line, string $quantity, int $unitPrice, int $discount): void
    {
        $invoice = $this->assertDraft($line->invoice);
        $this->assertQuantity($quantity);
        if ($line->stock_deducted && bccomp($quantity, (string) $line->quantity, 3) !== 0) {
            // Stock was already taken for this amount (dispensed prescription or vaccine).
            throw new InvalidArgumentException(__('billing.qty_locked'));
        }
        $gross = Money::times($quantity, $unitPrice);
        if ($unitPrice < 0 || $discount < 0 || $discount > $gross) {
            throw new InvalidArgumentException(__('billing.bad_discount'));
        }

        $line->forceFill(['quantity' => $quantity, 'unit_price' => $unitPrice, 'discount' => $discount, 'line_total' => $gross - $discount])->save();
        $this->recalculate($invoice);
    }

    /**
     * Why a draft cannot be deleted, or null when it can. Only drafts with no payment
     * and no medicine already taken from stock may go (that stock must stay billed).
     */
    public function deleteBlocker(Invoice $invoice): ?string
    {
        if ($invoice->status !== InvoiceStatus::DRAFT) {
            return __('billing.delete_draft.only_drafts');
        }
        if ($invoice->payments()->exists()) {
            return __('billing.delete_draft.has_payments');
        }
        if ($invoice->lines()->where('stock_deducted', true)->exists()) {
            return __('billing.delete_draft.has_stock');
        }

        return null;
    }

    /**
     * Deletes a draft that is not needed (opened by mistake, duplicate, nothing to charge).
     * A visit's charges are not lost: opening billing for the visit again rebuilds them.
     */
    public function deleteDraft(Invoice $invoice, User $by): void
    {
        DB::transaction(function () use ($invoice, $by): void {
            $invoice = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($reason = $this->deleteBlocker($invoice)) {
                throw new InvalidArgumentException($reason);
            }

            $details = ['status' => 'DRAFT', 'total' => $invoice->total, 'lines' => $invoice->lines()->count()];
            DiscountApproval::query()->where('invoice_id', $invoice->id)->delete();
            $invoice->lines()->delete();
            $invoice->delete();
            $this->accessLog->log(AccessAction::DELETE, $invoice, ownerId: $invoice->owner_id, details: $details, user: $by);
        });
    }

    public function removeLine(InvoiceLine $line): void
    {
        $invoice = $this->assertDraft($line->invoice);
        if ($line->stock_deducted) {
            throw new InvalidArgumentException(__('billing.line_locked'));
        }
        $line->delete();
        $this->recalculate($invoice);
    }

    // ------------------------------------------------------------- discounts

    /** True when the discounts on the invoice still need an admin's approval. */
    public function needsDiscountApproval(Invoice $invoice): bool
    {
        $threshold = (int) $this->clinic->settings()->discount_approval_threshold;
        if ($invoice->discount_total <= $threshold) {
            return false;
        }

        return ! DiscountApproval::query()->where('invoice_id', $invoice->id)
            ->where('status', ApprovalStatus::APPROVED)
            ->where('amount', '>=', $invoice->discount_total)
            ->exists();
    }

    public function requestDiscountApproval(Invoice $invoice, User $by, ?string $reason): DiscountApproval
    {
        $this->assertDraft($invoice);
        DiscountApproval::query()->where('invoice_id', $invoice->id)->where('status', ApprovalStatus::PENDING)
            ->update(['status' => ApprovalStatus::REJECTED, 'decided_at' => now()]);

        $approval = DiscountApproval::query()->create([
            'invoice_id' => $invoice->id,
            'requested_by_id' => $by->id,
            'amount' => $invoice->discount_total,
            'reason' => $reason,
            'status' => $by->role === Role::ADMIN ? ApprovalStatus::APPROVED : ApprovalStatus::PENDING,
            'approved_by_id' => $by->role === Role::ADMIN ? $by->id : null,
            'decided_at' => $by->role === Role::ADMIN ? now() : null,
        ]);
        $this->accessLog->log(AccessAction::CREATE, $approval, ownerId: $invoice->owner_id, details: ['amount' => $invoice->discount_total]);

        return $approval;
    }

    public function decideDiscount(DiscountApproval $approval, User $admin, bool $approve): void
    {
        if ($approval->status !== ApprovalStatus::PENDING) {
            throw new InvalidArgumentException(__('billing.already_decided'));
        }
        $approval->forceFill([
            'status' => $approve ? ApprovalStatus::APPROVED : ApprovalStatus::REJECTED,
            'approved_by_id' => $admin->id,
            'decided_at' => now(),
        ])->save();
        $this->accessLog->log(AccessAction::UPDATE, $approval, ownerId: $approval->invoice->owner_id, details: ['decision' => $approval->status->value]);
    }

    // -------------------------------------------------------------- finalise

    public function finalise(Invoice $invoice, User $by): void
    {
        DB::transaction(function () use ($invoice, $by): void {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            $this->assertDraft($locked);
            if (! $locked->lines()->exists()) {
                throw new InvalidArgumentException(__('billing.no_lines'));
            }
            $this->recalculate($locked);
            if ($this->needsDiscountApproval($locked)) {
                throw new InvalidArgumentException(__('billing.needs_approval'));
            }

            // Counter items leave stock now (soonest expiry first).
            foreach ($locked->lines()->where('source_type', InvoiceLineSource::ITEM)->where('stock_deducted', false)->whereNotNull('item_id')->get() as $line) {
                $this->stock->dispense($line->item, (string) $line->quantity, $locked->pet, $locked->visit, actor: $by, reason: __('billing.sold_on', ['id' => $locked->id]));
                $line->forceFill(['stock_deducted' => true])->save();
            }

            $locked->forceFill([
                'number' => $locked->number ?? $this->numbers->next($locked->branch_id, (int) now()->format('Y')),
                'issued_at' => now(),
            ])->save();
            $this->applyStatus($locked);
            $this->accessLog->log(AccessAction::UPDATE, $locked, ownerId: $locked->owner_id, details: ['change' => 'finalised', 'number' => $locked->number]);
        });

        $invoice->refresh();
    }

    // -------------------------------------------------------------- payments

    public function takePayment(Invoice $invoice, int $amount, PaymentMethod $method, ?string $reference, User $by): Payment
    {
        return DB::transaction(function () use ($invoice, $amount, $method, $reference, $by): Payment {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if (! in_array($locked->status, [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID], true)) {
                throw new InvalidArgumentException(__('billing.not_payable'));
            }
            if ($amount <= 0 || $amount > $locked->balance) {
                throw new InvalidArgumentException(__('billing.bad_amount', ['balance' => Money::format($locked->balance)]));
            }

            $payment = Payment::query()->create([
                'invoice_id' => $locked->id, 'paid_at' => now(), 'amount' => $amount, 'method' => $method,
                'reference' => $reference ?: null, 'received_by_id' => $by->id,
            ]);
            $this->applyStatus($locked);
            $this->accessLog->log(AccessAction::CREATE, $payment, ownerId: $locked->owner_id, details: ['amount' => $amount, 'method' => $method->value]);
            $invoice->refresh();

            return $payment;
        });
    }

    /** Refund part or all of a payment (admin; SPEC 6.7). */
    public function refund(Payment $payment, int $amount, string $reason, User $admin): Refund
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(__('billing.reason_needed'));
        }

        return DB::transaction(function () use ($payment, $amount, $reason, $admin): Refund {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($payment->invoice_id);
            $refunded = (int) Refund::query()->where('payment_id', $payment->id)->sum('amount');
            if ($amount <= 0 || $amount > $payment->amount - $refunded) {
                throw new InvalidArgumentException(__('billing.bad_refund', ['max' => Money::format($payment->amount - $refunded)]));
            }

            $refund = Refund::query()->create([
                'payment_id' => $payment->id, 'amount' => $amount, 'reason' => $reason,
                'approved_by_id' => $admin->id, 'refunded_at' => now(),
            ]);
            if ($invoice->status !== InvoiceStatus::VOID) {
                $this->applyStatus($invoice);
            }
            $this->accessLog->log(AccessAction::CREATE, $refund, ownerId: $invoice->owner_id, details: ['amount' => $amount]);

            return $refund;
        });
    }

    /** Void (admin, with a reason). Payments must be refunded first. */
    public function void(Invoice $invoice, string $reason, User $admin): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(__('billing.reason_needed'));
        }

        DB::transaction(function () use ($invoice, $reason, $admin): void {
            $locked = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($locked->status === InvoiceStatus::VOID) {
                throw new InvalidArgumentException(__('billing.already_void'));
            }
            if ($this->netPaid($locked) > 0) {
                throw new InvalidArgumentException(__('billing.refund_first'));
            }
            $locked->forceFill([
                'status' => InvoiceStatus::VOID, 'void_reason' => $reason, 'voided_by_id' => $admin->id, 'balance' => 0,
            ])->save();
            $this->accessLog->log(AccessAction::UPDATE, $locked, ownerId: $locked->owner_id, details: ['change' => 'void']);
        });

        $invoice->refresh();
    }

    // ---------------------------------------------------------------- totals

    public function recalculate(Invoice $invoice): void
    {
        $lines = InvoiceLine::query()->where('invoice_id', $invoice->id)->get(['quantity', 'unit_price', 'discount']);
        $subtotal = $lines->sum(fn (InvoiceLine $l) => Money::times((string) $l->quantity, $l->unit_price));
        $discount = (int) $lines->sum('discount');
        $total = $subtotal - $discount;

        $settings = $this->clinic->settings();
        $vat = $settings->vat_registered ? (int) round($total * (float) $settings->vat_rate / (100 + (float) $settings->vat_rate)) : 0;
        $paid = $this->netPaid($invoice);

        $invoice->forceFill([
            'subtotal' => $subtotal, 'discount_total' => $discount, 'vat_amount' => $vat, 'total' => $total,
            'amount_paid' => $paid, 'balance' => $invoice->status === InvoiceStatus::VOID ? 0 : $total - $paid,
        ])->save();
    }

    public function netPaid(Invoice $invoice): int
    {
        $paid = (int) Payment::query()->where('invoice_id', $invoice->id)->sum('amount');
        $refunded = (int) Refund::query()->whereIn('payment_id', Payment::query()->where('invoice_id', $invoice->id)->select('id'))->sum('amount');

        return $paid - $refunded;
    }

    /** Outstanding balance across the owner's finalised invoices. */
    public static function ownerBalance(Owner $owner): int
    {
        return (int) Invoice::query()->where('owner_id', $owner->id)
            ->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID])
            ->sum('balance');
    }

    private function applyStatus(Invoice $invoice): void
    {
        $paid = $this->netPaid($invoice);
        $invoice->forceFill([
            'amount_paid' => $paid,
            'balance' => $invoice->total - $paid,
            'status' => match (true) {
                $paid >= $invoice->total => InvoiceStatus::PAID,
                $paid > 0 => InvoiceStatus::PARTLY_PAID,
                default => InvoiceStatus::UNPAID,
            },
        ])->save();
    }

    private function addLine(Invoice $invoice, InvoiceLineSource $type, string $description, string $quantity, int $unitPrice, ?string $sourceId = null, ?string $itemId = null): InvoiceLine
    {
        $this->assertDraft($invoice);
        $this->assertQuantity($quantity);
        if ($unitPrice < 0) {
            throw new InvalidArgumentException(__('billing.bad_price'));
        }

        $line = InvoiceLine::query()->create([
            'invoice_id' => $invoice->id, 'source_type' => $type, 'source_id' => $sourceId, 'item_id' => $itemId,
            'pet_id' => $invoice->pet_id, 'description' => $description, 'quantity' => $quantity,
            'unit_price' => $unitPrice, 'discount' => 0, 'line_total' => Money::times($quantity, $unitPrice), 'stock_deducted' => false,
        ]);
        $this->recalculate($invoice);

        return $line;
    }

    private function assertDraft(Invoice $invoice): Invoice
    {
        if ($invoice->status !== InvoiceStatus::DRAFT) {
            throw new InvalidArgumentException(__('billing.not_draft'));
        }

        return $invoice;
    }

    private function assertQuantity(string $quantity): void
    {
        if (! is_numeric($quantity) || (float) $quantity <= 0) {
            throw new InvalidArgumentException(__('inventory.quantity_positive'));
        }
    }

    private function isVisitSource(Visit $visit, string $id): bool
    {
        return $visit->appointment_id === $id
            || ProcedureDone::withTrashed()->whereKey($id)->where('visit_id', $visit->id)->exists()
            || CareRecord::withTrashed()->whereKey($id)->where('visit_id', $visit->id)->exists()
            || LabPanel::withTrashed()->whereKey($id)->where('visit_id', $visit->id)->exists();
    }
}
