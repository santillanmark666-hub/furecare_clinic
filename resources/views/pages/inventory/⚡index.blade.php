<?php

use App\Enums\AccessAction;
use App\Enums\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Services\AccessLogger;
use App\Services\Inventory\InsufficientStock;
use App\Services\Inventory\Stock;
use App\Services\Inventory\StockAlerts;
use App\Support\CurrentClinic;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Inventory (SPEC 6.6): items with stock on hand and next expiry, batches and
 * movements, stock alerts. Admins add items, receive stock, adjust with a reason
 * and write off expired batches. Every change goes through the Stock service.
 */
new #[Title('Inventory')] class extends Component {
    #[Url]
    public string $search = '';

    /** Column the list is sorted by; click a column heading to change it. */
    #[Url]
    public string $sort = 'name';

    #[Url]
    public string $dir = 'asc';

    public bool $showFilters = false;

    /** Advanced filters: '' means "any". */
    #[Url]
    public string $stock = '';

    #[Url]
    public string $expiry = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $supplier = '';

    #[Url]
    public bool $controlledOnly = false;

    public string $priceMin = '';

    public string $priceMax = '';

    private const SORTS = [
        'name' => 'inventory_items.name',
        'category' => 'inventory_items.category',
        'usable' => 'usable',
        'reorder' => 'inventory_items.reorder_level',
        'expiry' => 'next_expiry',
        'price' => 'inventory_items.selling_price',
    ];

    public function sortBy(string $column): void
    {
        if (! array_key_exists($column, self::SORTS)) {
            return;
        }
        $this->dir = $this->sort === $column && $this->dir === 'asc' ? 'desc' : 'asc';
        $this->sort = $column;
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'category', 'stock', 'expiry', 'status', 'supplier', 'controlledOnly', 'priceMin', 'priceMax']);
    }

    /** One click on a "needs attention" card shows exactly the items it counted; a second click shows everything again. */
    public function showAttention(string $which): void
    {
        $wasActive = $this->attentionActive($which);
        $this->clearFilters();
        if ($wasActive) {
            return;
        }
        match ($which) {
            'reorder' => $this->stock = 'reorder',
            'soon' => $this->expiry = (string) StockAlerts::EXPIRY_DAYS,
            'expired' => $this->expiry = 'expired',
            default => null,
        };
    }

    public function attentionActive(string $which): bool
    {
        return match ($which) {
            'reorder' => $this->stock === 'reorder',
            'soon' => $this->expiry === (string) StockAlerts::EXPIRY_DAYS,
            'expired' => $this->expiry === 'expired',
            default => false,
        };
    }

    /**
     * Counts for the cards above the list, using the same rules as the filters so the numbers always match.
     *
     * @return array{reorder: int, soon: int, expired: int}
     */
    #[Computed]
    public function attention(): array
    {
        $today = today()->toDateString();
        $row = InventoryItem::query()
            ->leftJoinSub($this->totalsQuery(), 't', 't.item_id', '=', 'inventory_items.id')
            ->where('active', true)
            ->selectRaw('SUM(CASE WHEN reorder_level > 0 AND COALESCE(t.usable, 0) <= reorder_level THEN 1 ELSE 0 END) as reorder_count')
            ->selectRaw('SUM(CASE WHEN t.next_expiry >= ? AND t.next_expiry <= ? THEN 1 ELSE 0 END) as soon_count', [$today, today()->addDays(StockAlerts::EXPIRY_DAYS)->toDateString()])
            ->selectRaw('SUM(CASE WHEN t.next_expiry < ? THEN 1 ELSE 0 END) as expired_count', [$today])
            ->toBase()
            ->first();

        return [
            'reorder' => (int) ($row->reorder_count ?? 0),
            'soon' => (int) ($row->soon_count ?? 0),
            'expired' => (int) ($row->expired_count ?? 0),
        ];
    }

    /** Per item: stock on hand, usable stock (not expired) and the earliest expiry among batches that still have stock. */
    private function totalsQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return StockBatch::query()
            ->select('item_id')
            ->selectRaw('SUM(quantity_on_hand) as on_hand')
            ->selectRaw('SUM(CASE WHEN expiry_date IS NULL OR expiry_date >= CURDATE() THEN quantity_on_hand ELSE 0 END) as usable')
            ->selectRaw('MIN(CASE WHEN quantity_on_hand > 0 THEN expiry_date END) as next_expiry')
            ->whereNull('archived_at')
            ->groupBy('item_id');
    }

    public function activeFilterCount(): int
    {
        return count(array_filter([$this->stock, $this->expiry, $this->status, $this->supplier, $this->controlledOnly, $this->priceMin, $this->priceMax]));
    }

    /** @return Collection<int, string> */
    #[Computed]
    public function suppliers(): Collection
    {
        return InventoryItem::query()->whereNotNull('supplier')->where('supplier', '!=', '')->distinct()->orderBy('supplier')->pluck('supplier');
    }

    #[Url]
    public string $category = '';

    public ?string $openItemId = null;

    /** Item form */
    public ?string $itemId = null;

    /** @var array<string, mixed> */
    public array $item = [];

    /** Receive form */
    public ?string $receiveItemId = null;

    public string $receiveQty = '';

    public string $receiveLot = '';

    public string $receiveExpiry = '';

    public string $receiveCost = '';

    public string $receiveItemName = '';

    public string $receiveUnit = '';

    /** Adjust form */
    public ?string $adjustBatchId = null;

    public string $adjustQty = '';

    public string $adjustReason = '';

    public function mount(): void
    {
        $this->authorize('inventory.view');
    }

    /** The branch whose stock is on screen: each branch keeps its own stock. */
    #[Computed]
    public function branch(): \App\Models\Branch
    {
        return app(CurrentClinic::class)->branch();
    }

    /** Branches this user may switch between, for the "Stock at" picker. */
    #[Computed]
    public function myBranches(): Collection
    {
        return app(CurrentClinic::class)->allowedBranches();
    }

    /** Show another branch's stock. This is the same as changing "Working in" in the menu. */
    public function switchBranch(string $branchId): void
    {
        abort_unless(app(CurrentClinic::class)->switchTo($branchId), 403);
        session()->flash('status', __('branches.switched', ['branch' => app(CurrentClinic::class)->branch()->name]));
        $this->redirectRoute('inventory.index');
    }

    /** @return Collection<int, InventoryItem> */
    #[Computed]
    public function items(): Collection
    {
        $totals = $this->totalsQuery();


        $usable = 'COALESCE(t.usable, 0)';
        $today = today()->toDateString();
        $peso = fn (string $v): ?int => is_numeric($v) && (float) $v >= 0 ? (int) round((float) $v * 100) : null;
        $sortColumn = self::SORTS[$this->sort] ?? 'inventory_items.name';
        $dir = $this->dir === 'desc' ? 'desc' : 'asc';

        return InventoryItem::query()
            ->leftJoinSub($totals, 't', 't.item_id', '=', 'inventory_items.id')
            ->when($this->search !== '', function ($q) {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $this->search).'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('supplier', 'like', $like));
            })
            ->when($this->category !== '', fn ($q) => $q->where('category', $this->category))
            ->when($this->stock === 'reorder', fn ($q) => $q->where('reorder_level', '>', 0)->whereRaw("$usable <= reorder_level"))
            ->when($this->stock === 'out', fn ($q) => $q->whereRaw("$usable <= 0"))
            ->when($this->stock === 'ok', fn ($q) => $q->whereRaw("$usable > reorder_level"))
            ->when($this->expiry === 'expired', fn ($q) => $q->where('t.next_expiry', '<', $today))
            ->when(in_array($this->expiry, ['30', '60', '90'], true), fn ($q) => $q->whereBetween('t.next_expiry', [$today, today()->addDays((int) $this->expiry)->toDateString()]))
            ->when($this->expiry === 'none', fn ($q) => $q->whereNull('t.next_expiry'))
            ->when($this->status === 'active', fn ($q) => $q->where('active', true))
            ->when($this->status === 'inactive', fn ($q) => $q->where('active', false))
            ->when($this->supplier !== '', fn ($q) => $q->where('supplier', $this->supplier))
            ->when($this->controlledOnly, fn ($q) => $q->where('is_controlled', true))
            ->when($peso($this->priceMin) !== null, fn ($q) => $q->where('selling_price', '>=', $peso($this->priceMin)))
            ->when($peso($this->priceMax) !== null, fn ($q) => $q->where('selling_price', '<=', $peso($this->priceMax)))
            ->orderByDesc('active')
            ->when($this->sort === 'expiry', fn ($q) => $q->orderByRaw('t.next_expiry IS NULL')) // items with no expiry go last
            ->orderBy($sortColumn, $dir)
            ->orderBy('inventory_items.name')
            ->limit(300)
            ->get(['inventory_items.*', DB::raw('COALESCE(t.on_hand, 0) as on_hand'), DB::raw('COALESCE(t.usable, 0) as usable'), 't.next_expiry'])
            ->toBase();
    }

    #[Computed]
    public function openItem(): ?InventoryItem
    {
        return $this->openItemId ? InventoryItem::query()->with(['batches' => fn ($q) => $q->orderByRaw('expiry_date IS NULL')->orderBy('expiry_date')])->find($this->openItemId) : null;
    }

    /** @return Collection<int, StockMovement> */
    #[Computed]
    public function movements(): Collection
    {
        return $this->openItemId
            ? StockMovement::query()->with(['user', 'batch'])->where('item_id', $this->openItemId)->latest('created_at')->limit(30)->get()->toBase()
            : collect();
    }


    public function toggle(string $id): void
    {
        $this->openItemId = $this->openItemId === $id ? null : $id;
        unset($this->openItem, $this->movements);
    }

    public function editItem(?string $id = null): void
    {
        $this->authorize('inventory.manage');
        $i = $id ? InventoryItem::query()->findOrFail($id) : null;
        $this->itemId = $i?->id;
        $this->item = [
            'name' => $i->name ?? '',
            'category' => $i?->category->value ?? InventoryCategory::DRUG->value,
            'unit' => $i->unit ?? 'tablet',
            'strength_value' => $i?->strength_value !== null ? Stock::fmt((string) $i->strength_value) : '',
            'strength_unit' => $i->strength_unit ?? '',
            'dose_mg_per_kg_min' => $i?->dose_mg_per_kg_min !== null ? Stock::fmt((string) $i->dose_mg_per_kg_min) : '',
            'dose_mg_per_kg_max' => $i?->dose_mg_per_kg_max !== null ? Stock::fmt((string) $i->dose_mg_per_kg_max) : '',
            'cost_price' => $i ? number_format($i->cost_price / 100, 2, '.', '') : '',
            'selling_price' => $i ? number_format($i->selling_price / 100, 2, '.', '') : '',
            'reorder_level' => $i ? Stock::fmt((string) $i->reorder_level) : '0',
            'supplier' => $i->supplier ?? '',
            'is_controlled' => (bool) ($i->is_controlled ?? false),
            'active' => (bool) ($i->active ?? true),
        ];
        $this->resetValidation();
        Flux::modal('item')->show();
    }

    public function saveItem(AccessLogger $accessLog, CurrentClinic $clinic): void
    {
        $this->authorize('inventory.manage');
        $data = $this->validate([
            'item.name' => ['required', 'string', 'max:150'],
            'item.category' => ['required', Rule::in(InventoryCategory::values())],
            'item.unit' => ['required', 'string', 'max:30'],
            'item.strength_value' => ['nullable', 'numeric', 'min:0'],
            'item.strength_unit' => ['nullable', 'string', 'max:30'],
            'item.dose_mg_per_kg_min' => ['nullable', 'numeric', 'min:0'],
            'item.dose_mg_per_kg_max' => ['nullable', 'numeric', 'min:0', 'gte:item.dose_mg_per_kg_min'],
            'item.cost_price' => ['nullable', 'numeric', 'min:0'],
            'item.selling_price' => ['nullable', 'numeric', 'min:0'],
            'item.reorder_level' => ['required', 'numeric', 'min:0'],
            'item.supplier' => ['nullable', 'string', 'max:150'],
            'item.is_controlled' => ['boolean'],
            'item.active' => ['boolean'],
        ], attributes: ['item.dose_mg_per_kg_max' => __('inventory.dose_max'), 'item.dose_mg_per_kg_min' => __('inventory.dose_min')])['item'];

        $blank = fn ($v) => $v === '' || $v === null ? null : $v;
        $model = $this->itemId ? InventoryItem::query()->findOrFail($this->itemId) : new InventoryItem(['branch_id' => $clinic->branch()->id]);
        $model->fill([
            'name' => $data['name'],
            'category' => $data['category'],
            'unit' => $data['unit'],
            'strength_value' => $blank($data['strength_value']),
            'strength_unit' => $blank($data['strength_unit']),
            'dose_mg_per_kg_min' => $blank($data['dose_mg_per_kg_min']),
            'dose_mg_per_kg_max' => $blank($data['dose_mg_per_kg_max']),
            'cost_price' => (int) round((float) ($data['cost_price'] ?: 0) * 100),
            'selling_price' => (int) round((float) ($data['selling_price'] ?: 0) * 100),
            'reorder_level' => $data['reorder_level'],
            'supplier' => $blank($data['supplier']),
            'is_controlled' => (bool) $data['is_controlled'],
            'active' => (bool) $data['active'],
        ])->save();

        $accessLog->log($this->itemId ? AccessAction::UPDATE : AccessAction::CREATE, $model);
        unset($this->items, $this->alerts, $this->openItem);
        Flux::modal('item')->close();
        Flux::toast(__('inventory.saved'), variant: 'success');
    }

    public function openReceive(string $itemId): void
    {
        $this->authorize('inventory.manage');
        $item = InventoryItem::query()->findOrFail($itemId);
        $this->receiveItemId = $item->id;
        $this->receiveItemName = $item->name;
        $this->receiveUnit = (string) $item->unit;
        $this->receiveQty = '';
        $this->receiveLot = '';
        $this->receiveExpiry = '';
        $this->receiveCost = number_format($item->cost_price / 100, 2, '.', '');
        $this->resetValidation();
        Flux::modal('receive')->show();
    }

    public function saveReceive(Stock $stock): void
    {
        $this->authorize('inventory.manage');
        $this->validate([
            'receiveQty' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'receiveLot' => ['nullable', 'string', 'max:50'],
            'receiveExpiry' => ['nullable', 'date'],
            'receiveCost' => ['nullable', 'numeric', 'min:0'],
        ], attributes: ['receiveQty' => __('inventory.quantity'), 'receiveExpiry' => __('inventory.expiry')]);

        $item = InventoryItem::query()->findOrFail($this->receiveItemId);
        $stock->receive($item, (string) $this->receiveQty, $this->receiveLot, $this->receiveExpiry ?: null, (int) round((float) ($this->receiveCost ?: 0) * 100), auth()->user());

        $this->openItemId = $item->id;
        unset($this->items, $this->alerts, $this->openItem, $this->movements);
        Flux::modal('receive')->close();
        Flux::toast(__('inventory.received'), variant: 'success');
    }

    public function openAdjust(string $batchId): void
    {
        $this->authorize('inventory.manage');
        $this->adjustBatchId = StockBatch::query()->findOrFail($batchId)->id;
        $this->adjustQty = '';
        $this->adjustReason = '';
        $this->resetValidation();
        Flux::modal('adjust')->show();
    }

    public function saveAdjust(Stock $stock): void
    {
        $this->authorize('inventory.manage');
        $this->validate([
            'adjustQty' => ['required', 'numeric', 'not_in:0', 'between:-1000000,1000000'],
            'adjustReason' => ['required', 'string', 'max:255'],
        ], ['adjustReason.required' => __('inventory.reason_needed')], ['adjustQty' => __('inventory.quantity')]);

        try {
            $stock->adjust(StockBatch::query()->findOrFail($this->adjustBatchId), (string) $this->adjustQty, $this->adjustReason, auth()->user());
        } catch (InsufficientStock|InvalidArgumentException $e) {
            $this->addError('adjustQty', $e->getMessage());

            return;
        }

        unset($this->items, $this->alerts, $this->openItem, $this->movements);
        Flux::modal('adjust')->close();
        Flux::toast(__('inventory.adjusted'), variant: 'success');
    }

    public ?string $transferBatchId = null;

    public string $transferQty = '';

    public string $transferTo = '';

    /** Other branches this user may send stock to. */
    #[Computed]
    public function otherBranches(): Collection
    {
        return app(CurrentClinic::class)->allowedBranches()->where('id', '!=', app(CurrentClinic::class)->branch()->id)->values();
    }

    public function openTransfer(string $batchId): void
    {
        $this->authorize('inventory.manage');
        $this->transferBatchId = StockBatch::query()->findOrFail($batchId)->id;
        $this->transferQty = '';
        $this->transferTo = (string) ($this->otherBranches->first()?->id ?? '');
        $this->resetValidation();
        Flux::modal('transfer')->show();
    }

    public function saveTransfer(Stock $stock): void
    {
        $this->authorize('inventory.manage');
        $this->validate([
            'transferQty' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'transferTo' => ['required', Rule::in($this->otherBranches->pluck('id')->all())],
        ], attributes: ['transferQty' => __('inventory.quantity'), 'transferTo' => __('inventory.transfer_to')]);

        try {
            $stock->transfer(StockBatch::query()->findOrFail($this->transferBatchId), $this->otherBranches->firstWhere('id', $this->transferTo), (string) $this->transferQty, auth()->user());
        } catch (InsufficientStock|InvalidArgumentException $e) {
            $this->addError('transferQty', $e->getMessage());

            return;
        }

        unset($this->items, $this->alerts, $this->openItem, $this->movements);
        Flux::modal('transfer')->close();
        Flux::toast(__('inventory.transfer_done'), variant: 'success');
    }

    public function expireBatch(string $batchId, Stock $stock): void
    {
        $this->authorize('inventory.manage');
        $batch = StockBatch::query()->findOrFail($batchId);
        abort_unless($batch->expiry_date !== null && $batch->expiry_date->lt(today()), 422);
        $stock->expire($batch, auth()->user());
        unset($this->items, $this->alerts, $this->openItem, $this->movements);
        Flux::toast(__('inventory.adjusted'), variant: 'success');
    }
}; ?>

@php
    $canManage = auth()->user()->can('inventory.manage');
    $peso = fn (int $c) => '₱'.number_format($c / 100, 2);
@endphp

<section class="w-full space-y-6">
    @if (session('status'))
        <flux:callout variant="success" icon="check-circle" :heading="session('status')" />
    @endif
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl">{{ __('inventory.title') }}</flux:heading>
            <flux:text size="sm" class="mt-0.5">{{ __('inventory.branch_hint') }}</flux:text>
        </div>
        <div class="flex gap-2">
            @can('controlled-log.view')
                <flux:button size="sm" icon="lock-closed" :href="route('inventory.controlled')" wire:navigate>{{ __('inventory.controlled_log') }}</flux:button>
            @endcan
            @if ($canManage)
                <flux:button size="sm" variant="primary" icon="plus" wire:click="editItem">{{ __('inventory.add_item') }}</flux:button>
            @endif
        </div>
    </div>

    <div class="flex flex-wrap items-center gap-3 rounded-xl border border-zinc-200 bg-white px-4 py-3 dark:border-zinc-700 dark:bg-zinc-900" data-test="stock-branch">
        <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-red-50 text-red-600 dark:bg-red-500/10">
            <flux:icon.building-storefront variant="mini" />
        </div>
        <div class="min-w-0 flex-1">
            <div class="text-xs font-medium uppercase tracking-wide text-zinc-500">{{ __('inventory.stock_at') }}</div>
            <div class="truncate text-base font-semibold text-zinc-900 dark:text-white">{{ $this->branch->name }}</div>
            @if ($this->branch->address)
                <div class="truncate text-sm text-zinc-500">{{ $this->branch->address }}</div>
            @endif
        </div>
        @if ($this->myBranches->count() > 1)
            <div class="w-full sm:w-96">
                <flux:select size="sm" :label="__('inventory.see_other_branch')" x-on:change="$wire.switchBranch($event.target.value)" data-test="stock-branch-picker">
                    @foreach ($this->myBranches as $b)
                        <flux:select.option value="{{ $b->id }}" :selected="$b->id === $this->branch->id">{{ $b->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
        @endif
    </div>

    @php
        $att = $this->attention;
        $cardDefs = [
            'reorder' => ['icon' => 'shopping-cart', 'tone' => 'red'],
            'soon' => ['icon' => 'clock', 'tone' => 'amber'],
            'expired' => ['icon' => 'exclamation-triangle', 'tone' => 'red'],
        ];
        $tones = [
            'red' => ['ring' => 'ring-red-500', 'icon' => 'bg-red-50 text-red-600 dark:bg-red-500/10', 'num' => 'text-red-600'],
            'amber' => ['ring' => 'ring-amber-500', 'icon' => 'bg-amber-50 text-amber-600 dark:bg-amber-500/10', 'num' => 'text-amber-600'],
        ];
    @endphp
    <div class="grid gap-3 sm:grid-cols-3" data-test="stock-alerts">
        @foreach ($cardDefs as $key => $def)
            @php $count = $att[$key]; $on = $this->attentionActive($key); $t = $tones[$def['tone']]; @endphp
            <button type="button" wire:click="showAttention('{{ $key }}')"
                class="flex items-center gap-3 rounded-xl border bg-white p-4 text-start transition hover:border-zinc-300 hover:shadow-sm dark:bg-zinc-900 {{ $on ? 'border-transparent ring-2 '.$t['ring'] : 'border-zinc-200 dark:border-zinc-700' }}"
                aria-pressed="{{ $on ? 'true' : 'false' }}">
                <span class="flex size-10 shrink-0 items-center justify-center rounded-lg {{ $count ? $t['icon'] : 'bg-green-50 text-green-600 dark:bg-green-500/10' }}">
                    <flux:icon :name="$count ? $def['icon'] : 'check'" class="size-5" />
                </span>
                <span class="min-w-0 flex-1">
                    <span class="block text-sm font-medium text-zinc-900 dark:text-white">{{ __('inventory.attention.'.$key) }}</span>
                    <span class="block text-xs text-zinc-500">{{ __('inventory.attention.'.$key.'_hint', ['days' => \App\Services\Inventory\StockAlerts::EXPIRY_DAYS]) }}</span>
                </span>
                <span class="text-2xl font-semibold tabular-nums {{ $count ? $t['num'] : 'text-green-600' }}">{{ $count }}</span>
            </button>
        @endforeach
    </div>
    <div class="flex flex-wrap items-center gap-3">
        <div class="w-64"><flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('inventory.search')" size="sm" /></div>
        <flux:radio.group wire:model.live="category" variant="segmented" size="sm">
            <flux:radio value="" :label="__('inventory.all')" />
            @foreach (InventoryCategory::cases() as $c)
                <flux:radio :value="$c->value" :label="__('inventory.categories.'.$c->value)" />
            @endforeach
        </flux:radio.group>
        @php $filterCount = $this->activeFilterCount(); @endphp
        <flux:button size="sm" icon="adjustments-horizontal" wire:click="$toggle('showFilters')" :variant="$showFilters || $filterCount ? 'primary' : 'outline'">
            {{ __('inventory.filters.button') }}@if ($filterCount) ({{ $filterCount }})@endif
        </flux:button>
        @if ($filterCount || $search !== '' || $category !== '')
            <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="clearFilters">{{ __('inventory.filters.clear') }}</flux:button>
        @endif
        <flux:text size="sm" class="ms-auto">{{ trans_choice('inventory.filters.count', $this->items->count(), ['count' => $this->items->count()]) }}</flux:text>
    </div>

    @if ($showFilters)
        <div class="grid gap-4 rounded-xl border border-zinc-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-4 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:select wire:model.live="stock" :label="__('inventory.filters.stock')" size="sm">
                <flux:select.option value="">{{ __('inventory.filters.any') }}</flux:select.option>
                <flux:select.option value="reorder">{{ __('inventory.filters.stock_reorder') }}</flux:select.option>
                <flux:select.option value="out">{{ __('inventory.filters.stock_out') }}</flux:select.option>
                <flux:select.option value="ok">{{ __('inventory.filters.stock_ok') }}</flux:select.option>
            </flux:select>
            <flux:select wire:model.live="expiry" :label="__('inventory.filters.expiry')" size="sm">
                <flux:select.option value="">{{ __('inventory.filters.any') }}</flux:select.option>
                <flux:select.option value="expired">{{ __('inventory.filters.expired') }}</flux:select.option>
                <flux:select.option value="30">{{ __('inventory.filters.within', ['days' => 30]) }}</flux:select.option>
                <flux:select.option value="60">{{ __('inventory.filters.within', ['days' => 60]) }}</flux:select.option>
                <flux:select.option value="90">{{ __('inventory.filters.within', ['days' => 90]) }}</flux:select.option>
                <flux:select.option value="none">{{ __('inventory.filters.no_expiry') }}</flux:select.option>
            </flux:select>
            <flux:select wire:model.live="supplier" :label="__('inventory.filters.supplier')" size="sm">
                <flux:select.option value="">{{ __('inventory.filters.any') }}</flux:select.option>
                @foreach ($this->suppliers as $s)
                    <flux:select.option :value="$s">{{ $s }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="status" :label="__('inventory.filters.status')" size="sm">
                <flux:select.option value="">{{ __('inventory.filters.any') }}</flux:select.option>
                <flux:select.option value="active">{{ __('inventory.filters.active') }}</flux:select.option>
                <flux:select.option value="inactive">{{ __('inventory.filters.inactive') }}</flux:select.option>
            </flux:select>
            <flux:input wire:model.live.debounce.500ms="priceMin" type="number" min="0" step="0.01" :label="__('inventory.filters.price_min')" size="sm" />
            <flux:input wire:model.live.debounce.500ms="priceMax" type="number" min="0" step="0.01" :label="__('inventory.filters.price_max')" size="sm" />
            <div class="flex items-end pb-1">
                <flux:checkbox wire:model.live="controlledOnly" :label="__('inventory.filters.controlled')" />
            </div>
        </div>
    @endif

    <flux:text size="sm" class="-mt-3 text-zinc-500">{{ __('inventory.legend') }}</flux:text>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm">
            <thead class="border-b border-zinc-200 text-xs text-zinc-500 dark:border-zinc-700">
                <tr>
                    <th class="min-w-56 px-3 py-2 text-start" aria-sort="{{ $sort === 'name' ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}"><button type="button" wire:click="sortBy('name')" class="inline-flex items-center gap-1 whitespace-nowrap hover:text-zinc-900 dark:hover:text-white {{ $sort === 'name' ? 'font-semibold text-zinc-900 dark:text-white' : '' }}">{{ __('inventory.item') }}<span aria-hidden="true">{{ $sort === 'name' ? ($dir === 'asc' ? '▲' : '▼') : '↕' }}</span></button></th>
                    <th class="px-3 py-2 text-start" aria-sort="{{ $sort === 'category' ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}"><button type="button" wire:click="sortBy('category')" class="inline-flex items-center gap-1 whitespace-nowrap hover:text-zinc-900 dark:hover:text-white {{ $sort === 'category' ? 'font-semibold text-zinc-900 dark:text-white' : '' }}">{{ __('inventory.category') }}<span aria-hidden="true">{{ $sort === 'category' ? ($dir === 'asc' ? '▲' : '▼') : '↕' }}</span></button></th>
                    <th class="px-3 py-2 text-end" aria-sort="{{ $sort === 'usable' ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}"><button type="button" wire:click="sortBy('usable')" class="inline-flex items-center gap-1 whitespace-nowrap hover:text-zinc-900 dark:hover:text-white {{ $sort === 'usable' ? 'font-semibold text-zinc-900 dark:text-white' : '' }}">{{ __('inventory.usable') }}<span aria-hidden="true">{{ $sort === 'usable' ? ($dir === 'asc' ? '▲' : '▼') : '↕' }}</span></button></th>
                    <th class="px-3 py-2 text-end" aria-sort="{{ $sort === 'reorder' ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}"><button type="button" wire:click="sortBy('reorder')" class="inline-flex items-center gap-1 whitespace-nowrap hover:text-zinc-900 dark:hover:text-white {{ $sort === 'reorder' ? 'font-semibold text-zinc-900 dark:text-white' : '' }}">{{ __('inventory.reorder') }}<span aria-hidden="true">{{ $sort === 'reorder' ? ($dir === 'asc' ? '▲' : '▼') : '↕' }}</span></button></th>
                    <th class="px-3 py-2 text-start" aria-sort="{{ $sort === 'expiry' ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}"><button type="button" wire:click="sortBy('expiry')" class="inline-flex items-center gap-1 whitespace-nowrap hover:text-zinc-900 dark:hover:text-white {{ $sort === 'expiry' ? 'font-semibold text-zinc-900 dark:text-white' : '' }}">{{ __('inventory.next_expiry') }}<span aria-hidden="true">{{ $sort === 'expiry' ? ($dir === 'asc' ? '▲' : '▼') : '↕' }}</span></button></th>
                    <th class="px-3 py-2 text-end" aria-sort="{{ $sort === 'price' ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}"><button type="button" wire:click="sortBy('price')" class="inline-flex items-center gap-1 whitespace-nowrap hover:text-zinc-900 dark:hover:text-white {{ $sort === 'price' ? 'font-semibold text-zinc-900 dark:text-white' : '' }}">{{ __('inventory.price') }}<span aria-hidden="true">{{ $sort === 'price' ? ($dir === 'asc' ? '▲' : '▼') : '↕' }}</span></button></th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->items as $i)
                    @php
                        $usable = (string) $i->getAttribute('usable');
                        $low = (float) $i->reorder_level > 0 && (float) $usable <= (float) $i->reorder_level;
                        $nextExpiry = $i->getAttribute('next_expiry') ? \Carbon\CarbonImmutable::parse($i->getAttribute('next_expiry')) : null;
                    @endphp
                    <tr wire:key="inv-{{ $i->id }}" class="{{ $i->active ? '' : 'opacity-50' }}">
                        <td class="px-3 py-2">
                            <button type="button" class="inline-flex items-start gap-1 text-start font-medium hover:underline" wire:click="toggle('{{ $i->id }}')" aria-expanded="{{ $openItemId === $i->id ? 'true' : 'false' }}" title="{{ __('inventory.show_details') }}">
                                <flux:icon :name="$openItemId === $i->id ? 'chevron-down' : 'chevron-right'" variant="micro" class="mt-0.5 shrink-0 text-zinc-400" />{{ $i->name }}
                            </button>
                            @if ($i->is_controlled) <flux:badge size="sm" color="red" class="ms-1">{{ __('inventory.rx.controlled') }}</flux:badge> @endif
                            <div class="text-xs text-zinc-500">{{ $i->strength_value !== null ? Stock::fmt((string) $i->strength_value).' '.$i->strength_unit.' · ' : '' }}{{ $i->unit }}</div>
                        </td>
                        <td class="px-3 py-2"><button type="button" class="hover:underline" wire:click="$set('category', '{{ $i->category->value }}')" title="{{ __('inventory.filters.only_this') }}">{{ __('inventory.categories.'.$i->category->value) }}</button></td>
                        <td class="px-3 py-2 text-end tabular-nums {{ $low ? 'font-semibold text-red-600' : '' }}">{{ Stock::fmt($usable) }}</td>
                        <td class="px-3 py-2 text-end tabular-nums text-zinc-500">{{ Stock::fmt((string) $i->reorder_level) }}</td>
                        <td class="px-3 py-2 whitespace-nowrap {{ $nextExpiry?->lt(today()) ? 'font-medium text-red-600' : ($nextExpiry && $nextExpiry->lte(today()->addDays(\App\Services\Inventory\StockAlerts::EXPIRY_DAYS)) ? 'text-amber-600' : '') }}">{{ $nextExpiry?->format('j M Y') ?? '—' }}</td>
                        <td class="px-3 py-2 text-end whitespace-nowrap tabular-nums">{{ $peso($i->selling_price) }}</td>
                        <td class="px-3 py-2 text-end whitespace-nowrap">
                            @if ($canManage)
                                <flux:button size="xs" icon="arrow-down-tray" wire:click="openReceive('{{ $i->id }}')">{{ __('inventory.receive') }}</flux:button>
                                <flux:button size="xs" variant="ghost" icon="pencil" wire:click="editItem('{{ $i->id }}')" :aria-label="__('inventory.edit_item')" :title="__('inventory.edit_item')" />
                            @endif
                        </td>
                    </tr>
                    @if ($openItemId === $i->id && $this->openItem)
                        <tr wire:key="inv-open-{{ $i->id }}">
                            <td colspan="7" class="bg-zinc-50 px-4 py-4 dark:bg-zinc-800/40">
                                @php $thBatch = 'px-3 py-2 text-start text-[11px] font-semibold uppercase tracking-wide text-zinc-500'; @endphp
                                <div class="grid gap-4 xl:grid-cols-2">
                                    <div class="overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                                        <div class="border-b border-zinc-200 px-3 py-2.5 dark:border-zinc-700">
                                            <div class="text-sm font-semibold">{{ __('inventory.batches') }}</div>
                                            <div class="text-xs text-zinc-500">{{ __('inventory.batches_hint') }}</div>
                                        </div>
                                        <table class="w-full text-sm">
                                            <thead class="bg-zinc-50 dark:bg-zinc-800/60">
                                                <tr>
                                                    <th class="{{ $thBatch }}">{{ __('inventory.lot') }}</th>
                                                    <th class="{{ $thBatch }}">{{ __('inventory.expiry') }}</th>
                                                    <th class="{{ $thBatch }} text-end!">{{ __('inventory.on_hand') }}</th>
                                                    <th class="{{ $thBatch }}"><span class="sr-only">{{ __('vet.common.actions') }}</span></th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                                @forelse ($this->openItem->batches as $b)
                                                    <tr wire:key="b-{{ $b->id }}">
                                                        <td class="px-3 py-2">{!! $b->lot_number ? e($b->lot_number) : '<span class="text-zinc-400">'.e(__('inventory.no_lot')).'</span>' !!}</td>
                                                        <td class="px-3 py-2 whitespace-nowrap {{ $b->expiry_date?->lt(today()) ? 'font-medium text-red-600' : '' }}">{!! $b->expiry_date ? e($b->expiry_date->format('j M Y')) : '<span class="text-zinc-400">'.e(__('inventory.no_expiry')).'</span>' !!}</td>
                                                        <td class="px-3 py-2 text-end font-medium tabular-nums">{{ Stock::fmt((string) $b->quantity_on_hand) }} <span class="font-normal text-zinc-500">{{ $i->unit }}</span></td>
                                                        <td class="px-2 py-1.5 text-end whitespace-nowrap">
                                                            @if ($canManage)
                                                                <flux:button size="xs" variant="ghost" icon="adjustments-horizontal" wire:click="openAdjust('{{ $b->id }}')">{{ __('inventory.adjust') }}</flux:button>
                                                                @if ($this->otherBranches->isNotEmpty() && (float) $b->quantity_on_hand > 0)
                                                                    <flux:button size="xs" variant="ghost" icon="arrows-right-left" wire:click="openTransfer('{{ $b->id }}')">{{ __('inventory.transfer') }}</flux:button>
                                                                @endif
                                                                @if ($b->expiry_date?->lt(today()) && (float) $b->quantity_on_hand > 0)
                                                                    <flux:button size="xs" variant="ghost" wire:click="expireBatch('{{ $b->id }}')" wire:confirm="{{ __('inventory.expire_confirm') }}">{{ __('inventory.expire') }}</flux:button>
                                                                @endif
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @empty
                                                    <tr><td colspan="4" class="px-3 py-4 text-center text-zinc-400">{{ __('inventory.no_batches') }}</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                    <div class="overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                                        <div class="border-b border-zinc-200 px-3 py-2.5 dark:border-zinc-700">
                                            <div class="text-sm font-semibold">{{ __('inventory.movements') }}</div>
                                            <div class="text-xs text-zinc-500">{{ __('inventory.movements_hint') }}</div>
                                        </div>
                                        <table class="w-full text-sm">
                                            <thead class="bg-zinc-50 dark:bg-zinc-800/60">
                                                <tr>
                                                    <th class="{{ $thBatch }}">{{ __('inventory.when') }}</th>
                                                    <th class="{{ $thBatch }}">{{ __('inventory.what') }}</th>
                                                    <th class="{{ $thBatch }} text-end!">{{ __('inventory.change') }}</th>
                                                    <th class="{{ $thBatch }}">{{ __('inventory.by') }}</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                                @forelse ($this->movements as $m)
                                                    @php $up = (float) $m->quantity > 0; @endphp
                                                    <tr wire:key="m-{{ $m->id }}">
                                                        <td class="px-3 py-2 whitespace-nowrap text-zinc-600 dark:text-zinc-300">{{ $m->getAttribute('created_at')?->format('j M, H:i') }}</td>
                                                        <td class="px-3 py-2">
                                                            {{ __('inventory.types.'.$m->type->value) }}
                                                            @if ($m->reason)<div class="text-xs text-zinc-500">{{ $m->reason }}</div>@endif
                                                        </td>
                                                        <td class="px-3 py-2 text-end font-medium whitespace-nowrap tabular-nums {{ $up ? 'text-green-700 dark:text-green-400' : 'text-red-600' }}">{{ $up ? '+' : '' }}{{ Stock::fmt((string) $m->quantity) }}</td>
                                                        <td class="px-3 py-2 text-zinc-500">{{ $m->user?->name ?? '—' }}</td>
                                                    </tr>
                                                @empty
                                                    <tr><td colspan="4" class="px-3 py-4 text-center text-zinc-400">{{ __('inventory.no_movements') }}</td></tr>
                                                @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @endif
                @empty
                    <tr><td colspan="7" class="px-3 py-6 text-center text-zinc-400">{{ __('inventory.empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if ($canManage)
        <flux:modal name="item" class="w-full max-w-2xl">
            <form wire:submit="saveItem" class="space-y-4">
                <flux:heading size="lg">{{ $itemId ? __('inventory.edit_item') : __('inventory.add_item') }}</flux:heading>
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="item.name" :label="__('inventory.item')" required />
                    <flux:select wire:model="item.category" :label="__('inventory.category')">
                        @foreach (InventoryCategory::cases() as $c)
                            <flux:select.option :value="$c->value">{{ __('inventory.categories.'.$c->value) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="item.unit" :label="__('inventory.unit')" required />
                    <flux:input wire:model="item.supplier" :label="__('inventory.supplier')" />
                    <flux:input wire:model="item.strength_value" type="number" step="any" :label="__('inventory.strength_value')" />
                    <flux:input wire:model="item.strength_unit" :label="__('inventory.strength_unit')" />
                    <flux:input wire:model="item.dose_mg_per_kg_min" type="number" step="any" :label="__('inventory.dose_min')" />
                    <flux:input wire:model="item.dose_mg_per_kg_max" type="number" step="any" :label="__('inventory.dose_max')" />
                    <flux:input wire:model="item.cost_price" type="number" step="0.01" :label="__('inventory.cost')" />
                    <flux:input wire:model="item.selling_price" type="number" step="0.01" :label="__('inventory.price')" />
                    <flux:input wire:model="item.reorder_level" type="number" step="any" :label="__('inventory.reorder')" />
                </div>
                <flux:text size="sm">{{ __('inventory.dose_note') }}</flux:text>
                <div class="flex gap-6">
                    <flux:switch wire:model="item.is_controlled" :label="__('inventory.controlled')" />
                    <flux:switch wire:model="item.active" :label="__('inventory.active')" />
                </div>
                <flux:button type="submit" variant="primary">{{ __('vet.common.save') }}</flux:button>
            </form>
        </flux:modal>

        <flux:modal name="receive" class="w-full max-w-md">
            <form wire:submit="saveReceive" class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('inventory.receive_title') }}</flux:heading>
                    <flux:text class="mt-1">{{ __('inventory.receive_intro', ['item' => $receiveItemName]) }}</flux:text>
                </div>
                <flux:input wire:model="receiveQty" type="number" step="any" min="0" :label="__('inventory.receive_qty', ['unit' => $receiveUnit])" required />
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="receiveLot" :label="__('inventory.lot')" :description="__('inventory.lot_hint')" />
                    <flux:input wire:model="receiveExpiry" type="date" :label="__('inventory.expiry')" :description="__('inventory.expiry_hint')" />
                </div>
                <flux:input wire:model="receiveCost" type="number" step="0.01" :label="__('inventory.cost')" :description="__('inventory.cost_hint')" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('vet.common.cancel') }}</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">{{ __('inventory.receive_save') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="transfer" class="w-full max-w-md">
            <form wire:submit="saveTransfer" class="space-y-4">
                <flux:heading size="lg">{{ __('inventory.transfer_title') }}</flux:heading>
                <flux:select wire:model="transferTo" :label="__('inventory.transfer_to')">
                    @foreach ($this->otherBranches as $ob)
                        <flux:select.option value="{{ $ob->id }}">{{ $ob->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="transferQty" type="number" step="any" min="0" :label="__('inventory.transfer_qty')" required />
                <flux:button type="submit" variant="primary">{{ __('inventory.transfer') }}</flux:button>
            </form>
        </flux:modal>

        <flux:modal name="adjust" class="w-full max-w-md">
            <form wire:submit="saveAdjust" class="space-y-4">
                <flux:heading size="lg">{{ __('inventory.adjust') }}</flux:heading>
                <flux:input wire:model="adjustQty" type="number" step="any" :label="__('inventory.adjust_quantity')" required />
                <flux:input wire:model="adjustReason" :label="__('inventory.reason')" required />
                <flux:button type="submit" variant="primary">{{ __('vet.common.save') }}</flux:button>
            </form>
        </flux:modal>
    @endif
</section>
