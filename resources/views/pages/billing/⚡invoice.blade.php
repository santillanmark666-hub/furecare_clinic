<?php

use App\Enums\AccessAction;
use App\Enums\ApprovalStatus;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Mail\BillingDocumentMail;
use App\Models\DiscountApproval;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Payment;
use App\Models\ServiceType;
use App\Services\AccessLogger;
use App\Services\Billing\BillingDocuments;
use App\Services\Billing\Invoices;
use App\Services\Billing\Money;
use App\Services\Inventory\InsufficientStock;
use App\Services\Inventory\Stock;
use App\Support\CurrentClinic;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * One invoice (SPEC 6.7). Drafts: change lines, add services, items or other lines,
 * discounts (above the threshold an admin approves), finalise. Final: payments,
 * receipts, refunds and void (admin). Voided invoices stay visible.
 */
new #[Title('Invoice')] class extends Component {
    #[Locked]
    public string $invoiceId;

    /** @var array<string, array{qty: string, price: string, discount: string}> */
    public array $edit = [];

    public ?string $serviceId = null;

    public ?string $itemId = null;

    public string $itemQty = '1';

    public string $manualDescription = '';

    public string $manualQty = '1';

    public string $manualPrice = '';

    public string $discountReason = '';

    public string $payAmount = '';

    public string $payMethod = 'CASH';

    public string $payReference = '';

    public ?string $refundPaymentId = null;

    public string $refundAmount = '';

    public string $refundReason = '';

    public string $voidReason = '';

    public function mount(Invoice $invoice, AccessLogger $accessLog): void
    {
        $this->authorize('billing.view');
        $this->invoiceId = $invoice->id;
        $accessLog->log(AccessAction::VIEW, $invoice, ownerId: $invoice->owner_id);

        if ($invoice->status === InvoiceStatus::DRAFT && $invoice->visit_id) {
            app(Invoices::class)->syncFromVisit($invoice);
        }
        $this->fillEdit();
    }

    #[Computed]
    public function invoice(): Invoice
    {
        return Invoice::query()->with(['owner', 'pet', 'visit', 'lines', 'payments.receivedBy', 'payments.refunds.approvedBy', 'voidedBy',
            'discountApprovals' => fn ($q) => $q->latest('created_at'), 'discountApprovals.requestedBy', 'discountApprovals.approvedBy'])
            ->findOrFail($this->invoiceId);
    }

    #[Computed]
    public function isDraft(): bool
    {
        return $this->invoice->status === InvoiceStatus::DRAFT;
    }

    /** @return Collection<int, ServiceType> */
    #[Computed]
    public function services(): Collection
    {
        return ServiceType::query()->where('active', true)->orderBy('name')->get()->toBase();
    }

    /** @return Collection<int, InventoryItem> */
    #[Computed]
    public function items(): Collection
    {
        // Drugs are prescribed by a vet; the counter sells food, supplies and the like.
        return InventoryItem::query()->where('active', true)->where('category', '!=', 'DRUG')->orderBy('name')->get()->toBase();
    }

    private function fillEdit(): void
    {
        $this->edit = [];
        foreach ($this->invoice->lines as $l) {
            $this->edit[$l->id] = [
                'qty' => Stock::fmt((string) $l->quantity),
                'price' => number_format($l->unit_price / 100, 2, '.', ''),
                'discount' => $l->discount ? number_format($l->discount / 100, 2, '.', '') : '',
            ];
        }
    }

    private function refreshInvoice(): void
    {
        unset($this->invoice, $this->isDraft);
        $this->fillEdit();
    }

    /** Runs a billing action and shows its error message instead of failing. */
    private function attempt(callable $action, ?string $success = null): bool
    {
        try {
            $action();
        } catch (\InvalidArgumentException|InsufficientStock $e) {
            Flux::toast($e->getMessage(), variant: 'danger');
            $this->refreshInvoice();

            return false;
        }
        $this->refreshInvoice();
        if ($success) {
            Flux::toast($success, variant: 'success');
        }

        return true;
    }

    public function saveLine(string $lineId): void
    {
        $this->authorize('billing.create-invoice');
        $this->validate([
            "edit.$lineId.qty" => ['required', 'numeric', 'gt:0'],
            "edit.$lineId.price" => ['required', 'numeric', 'min:0'],
            "edit.$lineId.discount" => ['nullable', 'numeric', 'min:0'],
        ]);
        $line = InvoiceLine::query()->where('invoice_id', $this->invoiceId)->findOrFail($lineId);
        $values = $this->edit[$lineId];
        $this->attempt(fn () => app(Invoices::class)->updateLine($line, (string) $values['qty'], Money::parse($values['price']), Money::parse($values['discount'] ?? '')));
    }

    public function removeLine(string $lineId): void
    {
        $this->authorize('billing.create-invoice');
        $line = InvoiceLine::query()->where('invoice_id', $this->invoiceId)->findOrFail($lineId);
        $this->attempt(fn () => app(Invoices::class)->removeLine($line));
    }

    public function addService(): void
    {
        $this->authorize('billing.create-invoice');
        $this->validate(['serviceId' => ['required', 'exists:service_types,id']]);
        $this->attempt(fn () => app(Invoices::class)->addService($this->invoice, ServiceType::query()->findOrFail($this->serviceId)));
        $this->serviceId = null;
    }

    public function addItem(): void
    {
        $this->authorize('billing.create-invoice');
        $this->validate(['itemId' => ['required', Rule::exists('inventory_items', 'id')->where('active', true)], 'itemQty' => ['required', 'numeric', 'gt:0']]);
        $item = InventoryItem::query()->findOrFail($this->itemId);
        abort_if($item->category->value === 'DRUG', 422);
        $this->attempt(fn () => app(Invoices::class)->addItem($this->invoice, $item, (string) $this->itemQty));
        $this->itemId = null;
        $this->itemQty = '1';
    }

    public function addManual(): void
    {
        $this->authorize('billing.create-invoice');
        $this->validate([
            'manualDescription' => ['required', 'string', 'max:255'],
            'manualQty' => ['required', 'numeric', 'gt:0'],
            'manualPrice' => ['required', 'numeric', 'min:0'],
        ]);
        $this->attempt(fn () => app(Invoices::class)->addManual($this->invoice, $this->manualDescription, (string) $this->manualQty, Money::parse($this->manualPrice)));
        $this->reset('manualDescription', 'manualPrice');
        $this->manualQty = '1';
    }

    public function refreshFromVisit(): void
    {
        $this->authorize('billing.create-invoice');
        app(Invoices::class)->syncFromVisit($this->invoice);
        $this->refreshInvoice();
        Flux::toast(__('billing.refreshed'));
    }

    public function requestDiscount(): void
    {
        abort_unless(auth()->user()->can('billing.request-discount') || auth()->user()->can('billing.approve-discount'), 403);
        $this->validate(['discountReason' => ['required', 'string', 'max:255']], attributes: ['discountReason' => __('billing.discount_reason')]);
        $this->attempt(fn () => app(Invoices::class)->requestDiscountApproval($this->invoice, auth()->user(), $this->discountReason));
        $this->discountReason = '';
    }

    public function decideDiscount(string $approvalId, bool $approve): void
    {
        $this->authorize('billing.approve-discount');
        $approval = DiscountApproval::query()->where('invoice_id', $this->invoiceId)->findOrFail($approvalId);
        $this->attempt(fn () => app(Invoices::class)->decideDiscount($approval, auth()->user(), $approve), __('billing.decided'));
    }

    public function deleteDraft(): void
    {
        $this->authorize('billing.create-invoice');
        try {
            app(Invoices::class)->deleteDraft($this->invoice, auth()->user());
        } catch (\InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }
        Flux::toast(__('billing.delete_draft.done'), variant: 'success');
        $this->redirectRoute('billing.index', navigate: true);
    }

    public function finalise(): void
    {
        $this->authorize('billing.create-invoice');
        $this->attempt(function () {
            app(Invoices::class)->finalise($this->invoice, auth()->user());
        });
        if (! $this->isDraft) {
            $this->payAmount = number_format($this->invoice->balance / 100, 2, '.', '');
            Flux::toast(__('billing.finalised', ['number' => $this->invoice->number]), variant: 'success');
        }
    }

    public function openPayment(): void
    {
        $this->authorize('billing.take-payment');
        $this->payAmount = number_format($this->invoice->balance / 100, 2, '.', '');
        $this->payMethod = PaymentMethod::CASH->value;
        $this->payReference = '';
        $this->resetValidation();
        Flux::modal('payment')->show();
    }

    public function takePayment(): void
    {
        $this->authorize('billing.take-payment');
        $this->validate([
            'payAmount' => ['required', 'numeric', 'gt:0'],
            'payMethod' => ['required', Rule::in(array_column(PaymentMethod::cases(), 'value'))],
            'payReference' => [Rule::requiredIf(! in_array($this->payMethod, ['CASH', 'OTHER'], true)), 'nullable', 'string', 'max:100'],
        ], attributes: ['payAmount' => __('billing.amount'), 'payReference' => __('billing.reference')]);

        if ($this->attempt(fn () => app(Invoices::class)->takePayment($this->invoice, Money::parse($this->payAmount), PaymentMethod::from($this->payMethod), $this->payReference, auth()->user()), __('billing.payment_saved'))) {
            Flux::modal('payment')->close();
        }
    }

    public function openRefund(string $paymentId): void
    {
        $this->authorize('billing.refund');
        $payment = Payment::query()->where('invoice_id', $this->invoiceId)->findOrFail($paymentId);
        $this->refundPaymentId = $payment->id;
        $this->refundAmount = number_format(($payment->amount - (int) $payment->refunds()->sum('amount')) / 100, 2, '.', '');
        $this->refundReason = '';
        $this->resetValidation();
        Flux::modal('refund')->show();
    }

    public function refund(): void
    {
        $this->authorize('billing.refund');
        $this->validate(['refundAmount' => ['required', 'numeric', 'gt:0'], 'refundReason' => ['required', 'string', 'max:255']],
            attributes: ['refundAmount' => __('billing.refund_amount'), 'refundReason' => __('billing.reason')]);
        $payment = Payment::query()->where('invoice_id', $this->invoiceId)->findOrFail($this->refundPaymentId);

        if ($this->attempt(fn () => app(Invoices::class)->refund($payment, Money::parse($this->refundAmount), $this->refundReason, auth()->user()), __('billing.refund_saved'))) {
            Flux::modal('refund')->close();
        }
    }

    public function void(): void
    {
        $this->authorize('billing.void');
        $this->validate(['voidReason' => ['required', 'string', 'max:255']], attributes: ['voidReason' => __('billing.void_reason')]);

        if ($this->attempt(fn () => app(Invoices::class)->void($this->invoice, $this->voidReason, auth()->user()), __('billing.void_saved'))) {
            Flux::modal('void')->close();
        }
    }

    public function email(string $what, ?string $paymentId = null): void
    {
        $this->authorize('billing.view');
        $invoice = $this->invoice;
        $email = $invoice->owner->email;
        if (blank($email)) {
            Flux::toast(__('billing.no_email'), variant: 'warning');

            return;
        }

        $docs = app(BillingDocuments::class);
        $clinic = (string) app(CurrentClinic::class)->settings()->clinic_name;
        if ($what === 'receipt') {
            $payment = Payment::query()->where('invoice_id', $invoice->id)->findOrFail($paymentId);
            $mail = new BillingDocumentMail(__('billing.mail_subject_receipt', ['clinic' => $clinic]), 'receipt', $clinic, $docs->receiptPdf($payment), BillingDocuments::receiptFilename($payment));
            $entity = $payment;
        } else {
            $mail = new BillingDocumentMail(__('billing.mail_subject_invoice', ['number' => $invoice->number, 'clinic' => $clinic]), 'invoice', $clinic, $docs->invoicePdf($invoice), BillingDocuments::invoiceFilename($invoice));
            $entity = $invoice;
        }

        Mail::to($email)->send($mail);
        app(AccessLogger::class)->log(AccessAction::EXPORT, $entity, ownerId: $invoice->owner_id, details: ['document' => $what, 'channel' => 'email']);
        Flux::toast(__('billing.emailed', ['email' => $email]), variant: 'success');
    }
}; ?>

@php
    $invoice = $this->invoice;
    $settings = app(CurrentClinic::class)->settings();
    $draft = $this->isDraft;
    $user = auth()->user();
    $canEdit = $draft && $user->can('billing.create-invoice');
    $latestApproval = $invoice->discountApprovals->first();
    $needsApproval = $draft && app(Invoices::class)->needsDiscountApproval($invoice);
    $statusColor = match ($invoice->status) { InvoiceStatus::PAID => 'green', InvoiceStatus::VOID => 'red', InvoiceStatus::DRAFT => 'zinc', InvoiceStatus::PARTLY_PAID => 'amber', default => 'orange' };
@endphp

<section class="w-full max-w-5xl space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <x-back-link :href="route('billing.index')" :to="__('vet.nav.billing')" />
            <flux:heading size="xl">{{ __('billing.invoice') }} {{ $invoice->number ?? '('.__('billing.draft').')' }}</flux:heading>
            <flux:text>
                <a href="{{ route('owners.show', $invoice->owner_id) }}" wire:navigate class="font-medium hover:underline">{{ $invoice->owner->full_name }}</a>
                {{ $invoice->pet ? '· '.$invoice->pet->name : '' }}
                {{ $invoice->issued_at ? '· '.$invoice->issued_at->format('j M Y H:i') : '' }}
                @if ($invoice->visit_id) · <a href="{{ route('visits.show', $invoice->visit_id) }}" wire:navigate class="hover:underline">{{ __('billing.from_visit') }}</a> @endif
            </flux:text>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <flux:badge :color="$statusColor">{{ __('billing.statuses.'.$invoice->status->value) }}</flux:badge>
            @if ($invoice->imported) <flux:badge color="zinc">{{ __('billing.imported') }}</flux:badge> @endif
            @unless ($draft)
                <flux:button size="sm" icon="printer" :href="route('invoices.pdf', $invoice)" target="_blank">{{ __('billing.print_invoice') }}</flux:button>
                <flux:button size="sm" icon="envelope" wire:click="email('invoice')">{{ __('billing.email_receipt') }}</flux:button>
            @endunless
        </div>
    </div>

    @if ($invoice->status === InvoiceStatus::VOID)
        <flux:callout variant="danger" icon="no-symbol">{{ __('billing.voided', ['name' => $invoice->voidedBy->name ?? '', 'reason' => $invoice->void_reason]) }}</flux:callout>
    @endif

    {{-- Discount approval --}}
    @if ($draft && $invoice->discount_total > (int) $settings->discount_approval_threshold)
        @if ($latestApproval?->status === ApprovalStatus::PENDING)
            <flux:callout variant="warning" icon="clock">
                {{ __('billing.discount_pending', ['amount' => Money::format($latestApproval->amount)]) }}
                {{ __('billing.requested_by', ['name' => $latestApproval->requestedBy->name ?? '']) }}{{ $latestApproval->reason ? ': '.$latestApproval->reason : '' }}
                @can('billing.approve-discount')
                    <div class="mt-2 flex gap-2">
                        <flux:button size="sm" variant="primary" wire:click="decideDiscount('{{ $latestApproval->id }}', true)">{{ __('billing.approve') }}</flux:button>
                        <flux:button size="sm" wire:click="decideDiscount('{{ $latestApproval->id }}', false)">{{ __('billing.reject') }}</flux:button>
                    </div>
                @endcan
            </flux:callout>
        @elseif ($needsApproval)
            <flux:callout variant="warning" icon="exclamation-triangle">
                @if ($latestApproval?->status === ApprovalStatus::REJECTED) {{ __('billing.discount_rejected') }} @endif
                {{ __('billing.discount_over', ['amount' => Money::format($invoice->discount_total), 'threshold' => Money::format((int) $settings->discount_approval_threshold)]) }}
                @if ($user->can('billing.request-discount') || $user->can('billing.approve-discount'))
                    <form wire:submit="requestDiscount" class="mt-2 flex flex-wrap items-end gap-2">
                        <div class="w-72"><flux:input wire:model="discountReason" size="sm" :label="__('billing.discount_reason')" /></div>
                        <flux:button size="sm" type="submit">{{ $user->can('billing.approve-discount') ? __('billing.approve') : __('billing.request_discount') }}</flux:button>
                    </form>
                @endif
            </flux:callout>
        @elseif ($latestApproval?->status === ApprovalStatus::APPROVED)
            <flux:callout variant="success" icon="check-circle">{{ __('billing.discount_approved', ['name' => $latestApproval->approvedBy->name ?? '']) }}</flux:callout>
        @endif
    @endif

    {{-- Lines --}}
    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm">
            <thead class="border-b border-zinc-200 text-xs text-zinc-500 dark:border-zinc-700">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('billing.description') }}</th>
                    <th class="w-24 px-3 py-2 text-end">{{ __('billing.qty') }}</th>
                    <th class="w-32 px-3 py-2 text-end">{{ __('billing.unit_price') }}</th>
                    <th class="w-32 px-3 py-2 text-end">{{ __('billing.discount') }}</th>
                    <th class="w-32 px-3 py-2 text-end">{{ __('billing.line_total') }}</th>
                    @if ($canEdit) <th class="w-24"></th> @endif
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($invoice->lines as $l)
                    <tr wire:key="line-{{ $l->id }}">
                        <td class="px-3 py-2">{{ $l->description }}
                            @if ($l->source_id && $invoice->visit_id) <span class="text-xs text-zinc-400">· {{ __('billing.from_visit') }}</span> @endif
                        </td>
                        @if ($canEdit)
                            <td class="px-2 py-1"><flux:input size="sm" wire:model="edit.{{ $l->id }}.qty" class="text-end" :disabled="$l->stock_deducted" /></td>
                            <td class="px-2 py-1"><flux:input size="sm" wire:model="edit.{{ $l->id }}.price" class="text-end" /></td>
                            <td class="px-2 py-1"><flux:input size="sm" wire:model="edit.{{ $l->id }}.discount" class="text-end" placeholder="0.00" /></td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ Money::format($l->line_total) }}</td>
                            <td class="px-2 py-1 whitespace-nowrap text-end">
                                <flux:button size="xs" icon="check" wire:click="saveLine('{{ $l->id }}')" :aria-label="__('vet.common.save')" />
                                @unless ($l->stock_deducted)
                                    <flux:button size="xs" variant="ghost" icon="trash" wire:click="removeLine('{{ $l->id }}')" :aria-label="__('billing.remove')" />
                                @endunless
                            </td>
                        @else
                            <td class="px-3 py-2 text-end tabular-nums">{{ Stock::fmt((string) $l->quantity) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ Money::format($l->unit_price) }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ $l->discount ? '-'.Money::format($l->discount) : '' }}</td>
                            <td class="px-3 py-2 text-end tabular-nums">{{ Money::format($l->line_total) }}</td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-3 py-6 text-center text-zinc-400">—</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="grid gap-4 md:grid-cols-2">
        <div class="space-y-3">
            @if ($canEdit)
                <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <form wire:submit="addService" class="flex items-end gap-2">
                        <div class="flex-1">
                            <x-search-select model="serviceId" size="sm" :label="__('billing.add_service')" :placeholder="__('billing.choose_service')"
                                :options="$this->services->mapWithKeys(fn ($s) => [$s->id => $s->name.' — '.Money::format($s->price)])->all()" />
                        </div>
                        <flux:button size="sm" type="submit" icon="plus" />
                    </form>
                    <form wire:submit="addItem" class="flex items-end gap-2">
                        <div class="flex-1">
                            <x-search-select model="itemId" size="sm" :label="__('billing.add_item')" :placeholder="__('billing.choose_item')"
                                :options="$this->items->mapWithKeys(fn ($i) => [$i->id => $i->name.' — '.Money::format($i->selling_price)])->all()" />
                        </div>
                        <div class="w-20"><flux:input wire:model="itemQty" size="sm" :label="__('billing.qty')" /></div>
                        <flux:button size="sm" type="submit" icon="plus" />
                    </form>
                    <form wire:submit="addManual" class="flex items-end gap-2">
                        <div class="flex-1"><flux:input wire:model="manualDescription" size="sm" :label="__('billing.add_manual')" /></div>
                        <div class="w-16"><flux:input wire:model="manualQty" size="sm" :label="__('billing.qty')" /></div>
                        <div class="w-24"><flux:input wire:model="manualPrice" size="sm" :label="__('billing.unit_price')" /></div>
                        <flux:button size="sm" type="submit" icon="plus" />
                    </form>
                    @error('manualDescription') <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text> @enderror
                    @if ($invoice->visit_id)
                        <flux:button size="xs" variant="ghost" icon="arrow-path" wire:click="refreshFromVisit">{{ __('billing.refresh') }}</flux:button>
                    @endif
                </div>
            @endif

            {{-- Payments --}}
            @unless ($draft)
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="mb-2 flex items-center justify-between">
                        <flux:heading>{{ __('billing.payments') }}</flux:heading>
                        @if (in_array($invoice->status, [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID], true))
                            @can('billing.take-payment')
                                <flux:button size="sm" variant="primary" icon="banknotes" wire:click="openPayment">{{ __('billing.take_payment') }}</flux:button>
                            @endcan
                        @endif
                    </div>
                    <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                        @forelse ($invoice->payments as $p)
                            <li class="py-2" wire:key="pay-{{ $p->id }}">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <div>
                                        <span class="font-medium tabular-nums">{{ Money::format($p->amount) }}</span>
                                        · {{ __('billing.methods.'.$p->method->value) }}{{ $p->reference ? ' · '.$p->reference : '' }}
                                        <div class="text-xs text-zinc-500">{{ $p->paid_at->format('j M Y H:i') }} · {{ __('billing.received_by', ['name' => $p->receivedBy->name ?? '']) }}</div>
                                    </div>
                                    <div class="flex gap-1">
                                        <flux:button size="xs" variant="ghost" icon="printer" :href="route('payments.receipt', $p)" target="_blank">{{ __('billing.print_receipt') }}</flux:button>
                                        <flux:button size="xs" variant="ghost" icon="envelope" wire:click="email('receipt', '{{ $p->id }}')">{{ __('billing.email_receipt') }}</flux:button>
                                        @can('billing.refund')
                                            @if ($p->amount > $p->refunds->sum('amount'))
                                                <flux:button size="xs" variant="ghost" icon="arrow-uturn-left" wire:click="openRefund('{{ $p->id }}')">{{ __('billing.refund') }}</flux:button>
                                            @endif
                                        @endcan
                                    </div>
                                </div>
                                @foreach ($p->refunds as $r)
                                    <div class="mt-1 text-xs text-red-600">{{ __('billing.refunded', ['amount' => Money::format($r->amount), 'date' => $r->refunded_at?->format('j M Y'), 'reason' => $r->reason]) }}</div>
                                @endforeach
                            </li>
                        @empty
                            <li class="py-2 text-zinc-400">{{ __('billing.no_payments') }}</li>
                        @endforelse
                    </ul>
                </div>
            @endunless
        </div>

        {{-- Totals --}}
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="totals">
            <dl class="space-y-1 text-sm">
                <div class="flex justify-between"><dt>{{ __('billing.subtotal') }}</dt><dd class="tabular-nums">{{ Money::format($invoice->subtotal) }}</dd></div>
                @if ($invoice->discount_total)
                    <div class="flex justify-between"><dt>{{ __('billing.discount_total') }}</dt><dd class="tabular-nums">-{{ Money::format($invoice->discount_total) }}</dd></div>
                @endif
                <div class="flex justify-between border-t border-zinc-200 pt-1 text-base font-semibold dark:border-zinc-700"><dt>{{ __('billing.total') }}</dt><dd class="tabular-nums">{{ Money::format($invoice->total) }}</dd></div>
                @if ($settings->vat_registered)
                    <div class="flex justify-between text-zinc-500"><dt>{{ __('billing.vat', ['rate' => rtrim(rtrim((string) $settings->vat_rate, '0'), '.')]) }}</dt><dd class="tabular-nums">{{ Money::format($invoice->vat_amount) }}</dd></div>
                @endif
                <div class="flex justify-between"><dt>{{ __('billing.paid') }}</dt><dd class="tabular-nums">{{ Money::format($invoice->amount_paid) }}</dd></div>
                <div class="flex justify-between font-semibold {{ $invoice->balance > 0 ? 'text-red-600' : '' }}"><dt>{{ __('billing.balance') }}</dt><dd class="tabular-nums">{{ Money::format($invoice->balance) }}</dd></div>
            </dl>

            <div class="mt-4 flex flex-wrap gap-2">
                @if ($canEdit)
                    <flux:button variant="primary" icon="check-badge" wire:click="finalise" wire:confirm="{{ __('billing.finalise_confirm') }}" :disabled="$needsApproval">{{ __('billing.finalise') }}</flux:button>
                    @can('billing.create-invoice')
                        @if (! app(App\Services\Billing\Invoices::class)->deleteBlocker($invoice))
                            <flux:button variant="ghost" icon="trash" class="!text-red-600" wire:click="deleteDraft" wire:confirm="{{ __('billing.delete_draft.confirm') }}" data-test="delete-draft">{{ __('billing.delete_draft.button') }}</flux:button>
                        @endif
                    @endcan
                @endif
                @can('billing.void')
                    @if ($invoice->status !== InvoiceStatus::VOID)
                        <flux:modal.trigger name="void"><flux:button variant="danger" size="sm" icon="no-symbol">{{ __('billing.void') }}</flux:button></flux:modal.trigger>
                    @endif
                @endcan
            </div>
        </div>
    </div>

    <flux:modal name="payment" class="w-full max-w-md">
        <form wire:submit="takePayment" class="space-y-4">
            <flux:heading size="lg">{{ __('billing.take_payment') }}</flux:heading>
            <flux:input wire:model="payAmount" type="number" step="0.01" min="0" :label="__('billing.amount')" :description="__('billing.balance').': '.Money::format($invoice->balance)" />
            <flux:radio.group wire:model.live="payMethod" variant="segmented" size="sm" :label="__('billing.method')">
                @foreach (PaymentMethod::cases() as $m)
                    <flux:radio :value="$m->value" :label="__('billing.methods.'.$m->value)" />
                @endforeach
            </flux:radio.group>
            <flux:input wire:model="payReference" :label="__('billing.reference')" />
            <flux:button type="submit" variant="primary">{{ __('billing.take_payment') }}</flux:button>
        </form>
    </flux:modal>

    <flux:modal name="refund" class="w-full max-w-md">
        <form wire:submit="refund" class="space-y-4">
            <flux:heading size="lg">{{ __('billing.refund') }}</flux:heading>
            <flux:input wire:model="refundAmount" type="number" step="0.01" min="0" :label="__('billing.refund_amount')" />
            <flux:input wire:model="refundReason" :label="__('billing.reason')" />
            <flux:button type="submit" variant="danger">{{ __('billing.refund') }}</flux:button>
        </form>
    </flux:modal>

    <flux:modal name="void" class="w-full max-w-md">
        <form wire:submit="void" class="space-y-4">
            <flux:heading size="lg">{{ __('billing.void') }}</flux:heading>
            <flux:input wire:model="voidReason" :label="__('billing.void_reason')" />
            <flux:button type="submit" variant="danger">{{ __('billing.void') }}</flux:button>
        </form>
    </flux:modal>
</section>
