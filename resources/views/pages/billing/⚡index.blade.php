<?php

use App\Enums\ApprovalStatus;
use App\Enums\InvoiceStatus;
use App\Models\DiscountApproval;
use App\Models\Invoice;
use App\Models\Owner;
use App\Services\Billing\Invoices;
use App\Services\Billing\Money;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/* Billing list (SPEC 6.7): drafts to finish, unpaid invoices, discount approvals for admins. */
new #[Title('Billing')] class extends Component {
    use WithPagination;

    #[Url]
    public string $status = 'open';

    #[Url]
    public string $search = '';

    public string $counterOwner = '';

    public function mount(): void
    {
        $this->authorize('billing.view');
    }

    public function updating(): void
    {
        $this->resetPage();
    }

    /** @return LengthAwarePaginator<int, Invoice> */
    #[Computed]
    public function invoices(): LengthAwarePaginator
    {
        $term = trim($this->search);

        return Invoice::query()
            ->with(['owner:id,full_name', 'pet:id,name'])
            ->when($this->status === 'open', fn ($q) => $q->whereIn('status', [InvoiceStatus::DRAFT, InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID]))
            ->when(! in_array($this->status, ['open', 'all'], true), fn ($q) => $q->where('status', $this->status))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('number', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%')
                ->orWhereHas('owner', fn ($o) => $o->where('full_name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%'))))
            ->orderByRaw("status = 'DRAFT' desc")
            ->orderByDesc('issued_at')
            ->orderByDesc('created_at')
            ->paginate(30);
    }

    /** @return Collection<int, DiscountApproval> */
    #[Computed]
    public function approvals(): Collection
    {
        if (! auth()->user()->can('billing.approve-discount')) {
            return collect();
        }

        return DiscountApproval::query()->with(['invoice.owner', 'requestedBy'])->whereHas('invoice')->where('status', ApprovalStatus::PENDING)->latest('created_at')->get()->toBase();
    }

    /** @return Collection<int, Owner> */
    #[Computed]
    public function ownerMatches(): Collection
    {
        $term = trim($this->counterOwner);

        return mb_strlen($term) < 2 ? collect() : app(\App\Services\Owners\OwnerSearch::class)->search($term, 6)->toBase();
    }

    public function deleteDraft(string $invoiceId): void
    {
        $this->authorize('billing.create-invoice');
        $invoice = Invoice::query()->findOrFail($invoiceId);
        try {
            app(Invoices::class)->deleteDraft($invoice, auth()->user());
        } catch (\InvalidArgumentException $e) {
            \Flux\Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }
        unset($this->invoices);
        \Flux\Flux::toast(__('billing.delete_draft.done'), variant: 'success');
    }

    public function newCounterSale(string $ownerId): void
    {
        $this->authorize('billing.create-invoice');
        $invoice = app(Invoices::class)->draftForOwner(Owner::query()->findOrFail($ownerId));
        $this->redirectRoute('invoices.show', $invoice, navigate: true);
    }
}; ?>

<section class="w-full space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">{{ __('billing.title') }}</flux:heading>
        <div class="flex gap-2">
            @can('billing.take-payment')
                <flux:button size="sm" icon="calculator" :href="route('billing.eod')" wire:navigate>{{ __('billing.end_of_day') }}</flux:button>
            @endcan
            @can('billing.create-invoice')
                <flux:modal.trigger name="counter"><flux:button size="sm" variant="primary" icon="plus">{{ __('billing.new_counter') }}</flux:button></flux:modal.trigger>
            @endcan
        </div>
    </div>

    @if ($this->approvals->isNotEmpty())
        <div class="rounded-xl border border-amber-200 bg-amber-50/60 p-4 dark:border-amber-800 dark:bg-amber-950/20">
            <flux:heading class="mb-2">{{ __('billing.approvals') }}</flux:heading>
            <ul class="space-y-1 text-sm">
                @foreach ($this->approvals as $a)
                    <li><a href="{{ route('invoices.show', $a->invoice_id) }}" wire:navigate class="font-medium hover:underline">{{ $a->invoice->owner->full_name }}</a>
                        · {{ Money::format($a->amount) }} · {{ __('billing.requested_by', ['name' => $a->requestedBy->name ?? '']) }}{{ $a->reason ? ': '.$a->reason : '' }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="flex flex-wrap items-center gap-3">
        <div class="w-64"><flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" size="sm" :placeholder="__('billing.search')" /></div>
        <flux:radio.group wire:model.live="status" variant="segmented" size="sm">
            <flux:radio value="open" :label="__('billing.open')" />
            @foreach (InvoiceStatus::cases() as $s)
                <flux:radio :value="$s->value" :label="__('billing.statuses.'.$s->value)" />
            @endforeach
            <flux:radio value="all" :label="__('billing.all')" />
        </flux:radio.group>
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm">
            <thead class="border-b border-zinc-200 text-xs text-zinc-500 dark:border-zinc-700">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('billing.date') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('billing.number') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('billing.owner') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('billing.total') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('billing.paid') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('billing.balance') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('billing.status') }}</th>
                    <th class="w-10 px-3 py-2"><span class="sr-only">{{ __('billing.delete_draft.button') }}</span></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->invoices as $i)
                    <tr wire:key="inv-{{ $i->id }}" class="cursor-pointer hover:bg-zinc-50 dark:hover:bg-zinc-800/50" onclick="Livewire.navigate('{{ route('invoices.show', $i) }}')">
                        <td class="px-3 py-2 whitespace-nowrap">{{ ($i->issued_at ?? $i->getAttribute('created_at'))?->format('j M Y') }}</td>
                        <td class="px-3 py-2 whitespace-nowrap"><a href="{{ route('invoices.show', $i) }}" wire:navigate class="font-medium hover:underline">{{ $i->number ?? __('billing.draft') }}</a></td>
                        <td class="px-3 py-2"><a href="{{ route('owners.show', $i->owner_id) }}" wire:navigate class="hover:underline" onclick="event.stopPropagation()">{{ $i->owner->full_name }}</a> <span class="text-zinc-500">{{ $i->pet ? '· '.$i->pet->name : '' }}</span></td>
                        <td class="px-3 py-2 text-end whitespace-nowrap tabular-nums">{{ Money::format($i->total) }}</td>
                        <td class="px-3 py-2 text-end whitespace-nowrap tabular-nums">{{ Money::format($i->amount_paid) }}</td>
                        <td class="px-3 py-2 text-end whitespace-nowrap tabular-nums {{ $i->balance > 0 ? 'text-red-600' : '' }}">{{ Money::format($i->balance) }}</td>
                        <td class="px-3 py-2"><flux:badge size="sm" :color="match ($i->status) { InvoiceStatus::PAID => 'green', InvoiceStatus::VOID => 'red', InvoiceStatus::DRAFT => 'zinc', InvoiceStatus::PARTLY_PAID => 'amber', default => 'orange' }">{{ __('billing.statuses.'.$i->status->value) }}</flux:badge></td>
                        <td class="px-2 py-1 text-end" onclick="event.stopPropagation()">
                            @if ($i->status === InvoiceStatus::DRAFT && $i->amount_paid === 0)
                                @can('billing.create-invoice')
                                    <flux:button size="xs" variant="ghost" icon="trash" class="!text-red-600" wire:click="deleteDraft('{{ $i->id }}')" wire:confirm="{{ __('billing.delete_draft.confirm') }}" :tooltip="__('billing.delete_draft.button')" :aria-label="__('billing.delete_draft.button')" data-test="delete-draft-row" />
                                @endcan
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-3 py-6 text-center text-zinc-400">{{ __('billing.empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $this->invoices->links() }}

    @can('billing.create-invoice')
        <flux:modal name="counter" class="w-full max-w-md">
            <div class="space-y-3">
                <flux:heading size="lg">{{ __('billing.new_counter') }}</flux:heading>
                <flux:input wire:model.live.debounce.300ms="counterOwner" icon="magnifying-glass" :label="__('billing.owner')" />
                <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                    @foreach ($this->ownerMatches as $o)
                        <li wire:key="co-{{ $o->id }}"><button type="button" class="w-full py-2 text-start hover:underline" wire:click="newCounterSale('{{ $o->id }}')">{{ $o->full_name }} <span class="text-zinc-500">{{ $o->mobileDisplay() }}</span></button></li>
                    @endforeach
                </ul>
            </div>
        </flux:modal>
    @endcan
</section>
