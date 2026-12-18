<?php

use App\Enums\AccessAction;
use App\Models\ControlledDrugLog;
use App\Models\InventoryItem;
use App\Services\AccessLogger;
use App\Services\Inventory\Stock;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/* Controlled drug log (SPEC 6.6): admins view and export every use. */
new #[Title('Controlled drug log')] class extends Component {
    use WithPagination;

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $item = '';

    public function mount(AccessLogger $accessLog): void
    {
        $this->authorize('controlled-log.view');
        $accessLog->log(AccessAction::VIEW, 'ControlledDrugLog');
    }

    public function updating(): void
    {
        $this->resetPage();
    }

    /** @return Collection<int, InventoryItem> */
    #[Computed]
    public function items(): Collection
    {
        return InventoryItem::query()->where('is_controlled', true)->orderBy('name')->get(['id', 'name'])->toBase();
    }

    /** @return LengthAwarePaginator<int, ControlledDrugLog> */
    #[Computed]
    public function rows(): LengthAwarePaginator
    {
        return ControlledDrugLog::query()
            ->with(['item', 'batch', 'pet', 'usedBy'])
            ->when($this->from !== '', fn ($q) => $q->whereDate('created_at', '>=', $this->from))
            ->when($this->to !== '', fn ($q) => $q->whereDate('created_at', '<=', $this->to))
            ->when($this->item !== '', fn ($q) => $q->where('item_id', $this->item))
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate(50);
    }
}; ?>

<section class="w-full space-y-6">
    <x-back-link :href="route('inventory.index')" :to="__('vet.nav.inventory')" class="-mb-3" />
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl">{{ __('inventory.controlled_log') }}</flux:heading>
            <flux:text size="sm">{{ __('inventory.controlled_hint') }}</flux:text>
        </div>
        @can('controlled-log.export')
            <flux:button size="sm" icon="arrow-down-tray" :href="route('inventory.controlled.export', array_filter(['from' => $from, 'to' => $to, 'item' => $item]))">{{ __('inventory.export') }}</flux:button>
        @endcan
    </div>

    <div class="flex flex-wrap gap-3">
        <flux:input wire:model.live="from" type="date" size="sm" :label="__('vet.common.from')" />
        <flux:input wire:model.live="to" type="date" size="sm" :label="__('vet.common.to')" />
        <flux:select wire:model.live="item" size="sm" :label="__('inventory.item')">
            <flux:select.option value="">{{ __('inventory.all') }}</flux:select.option>
            @foreach ($this->items as $i)
                <flux:select.option :value="$i->id">{{ $i->name }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm">
            <thead class="border-b border-zinc-200 text-xs text-zinc-500 dark:border-zinc-700">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('inventory.when') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('inventory.item') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('inventory.lot') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('inventory.quantity') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('inventory.balance_after') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('inventory.pet') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('inventory.used_by') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('inventory.reason') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->rows as $r)
                    <tr wire:key="cdl-{{ $r->id }}">
                        <td class="px-3 py-2 whitespace-nowrap">{{ $r->getAttribute('created_at')?->format('j M Y H:i') }}</td>
                        <td class="px-3 py-2">{{ $r->item->name ?? '' }}</td>
                        <td class="px-3 py-2">{{ $r->batch->lot_number ?? '—' }}</td>
                        <td class="px-3 py-2 text-end tabular-nums">{{ Stock::fmt((string) $r->quantity) }}</td>
                        <td class="px-3 py-2 text-end tabular-nums">{{ Stock::fmt((string) $r->balance_after) }}</td>
                        <td class="px-3 py-2">{{ $r->pet->name ?? '—' }}</td>
                        <td class="px-3 py-2">{{ $r->usedBy->name ?? '' }}</td>
                        <td class="px-3 py-2 text-zinc-500">{{ $r->reason }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-3 py-6 text-center text-zinc-400">{{ __('inventory.empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $this->rows->links() }}
</section>
