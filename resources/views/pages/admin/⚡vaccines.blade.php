<?php

use App\Enums\AccessAction;
use App\Enums\CareKind;
use App\Enums\Species;
use App\Models\VaccineProduct;
use App\Services\AccessLogger;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/* Vaccines and preventive care products with their default intervals (SPEC 6.4). */
new #[Title('Vaccines and care products')] class extends Component {
    public ?string $editingId = null;

    public string $name = '';

    public string $manufacturer = '';

    public string $species = '';

    public string $kind = 'VACCINE';

    public string $interval = '';

    public string $inventoryItemId = '';

    public function mount(): void
    {
        $this->authorize('settings.manage');
    }

    /** @return Collection<int, VaccineProduct> */
    #[Computed]
    public function products(): Collection
    {
        return VaccineProduct::query()->orderBy('kind')->orderBy('name')->get();
    }

    public function edit(?string $id = null): void
    {
        $p = $id ? VaccineProduct::query()->findOrFail($id) : null;
        $this->editingId = $p?->id;
        $this->name = $p->name ?? '';
        $this->manufacturer = $p->manufacturer ?? '';
        $this->species = $p?->species->value ?? '';
        $this->kind = $p?->kind->value ?? CareKind::VACCINE->value;
        $this->interval = (string) ($p->default_interval_days ?? '');
        $this->inventoryItemId = (string) ($p->inventory_item_id ?? '');
        $this->resetValidation();
        Flux::modal('product')->show();
    }

    public function save(AccessLogger $accessLog): void
    {
        $this->authorize('settings.manage');
        $data = $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'manufacturer' => ['nullable', 'string', 'max:120'],
            'species' => ['nullable', Rule::in(Species::values())],
            'kind' => ['required', Rule::in(CareKind::values())],
            'interval' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'inventoryItemId' => ['nullable', 'exists:inventory_items,id'],
        ]);

        $product = $this->editingId ? VaccineProduct::query()->findOrFail($this->editingId) : new VaccineProduct;
        $product->fill([
            'name' => $data['name'],
            'manufacturer' => $data['manufacturer'] ?: null,
            'species' => $data['species'] ?: null,
            'kind' => $data['kind'],
            'default_interval_days' => $data['interval'] !== '' && $data['interval'] !== null ? (int) $data['interval'] : null,
            'inventory_item_id' => $data['inventoryItemId'] ?: null,
        ])->save();

        $accessLog->log($this->editingId ? AccessAction::UPDATE : AccessAction::CREATE, $product);
        unset($this->products);
        Flux::modal('product')->close();
        Flux::toast(__('care.saved'), variant: 'success');
    }

    public function archive(string $id): void
    {
        $this->authorize('settings.manage');
        VaccineProduct::query()->findOrFail($id)->delete();
        unset($this->products);
    }
}; ?>

<section class="w-full max-w-4xl space-y-6">
    <div class="flex items-center justify-between">
        <flux:heading size="xl">{{ __('care.products') }}</flux:heading>
        <flux:button size="sm" icon="plus" variant="primary" wire:click="edit">{{ __('vet.common.add') }}</flux:button>
    </div>
    <flux:text size="sm">{{ __('care.stock_note') }}</flux:text>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm">
            <thead class="border-b border-zinc-200 text-xs text-zinc-500 dark:border-zinc-700">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('care.product') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('care.kind') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('owners.pet.species') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('care.interval') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($this->products as $p)
                    <tr wire:key="vp-{{ $p->id }}">
                        <td class="px-3 py-2"><span class="font-medium">{{ $p->name }}</span> <span class="text-zinc-500">{{ $p->manufacturer }}</span></td>
                        <td class="px-3 py-2">{{ __('records.care_kind.'.$p->kind->value) }}</td>
                        <td class="px-3 py-2">{{ $p->species ? __('owners.species.'.$p->species->value) : __('care.species_any') }}</td>
                        <td class="px-3 py-2">{{ $p->default_interval_days ?? '—' }}</td>
                        <td class="px-3 py-2 text-end whitespace-nowrap">
                            <flux:button size="xs" variant="ghost" icon="pencil" wire:click="edit('{{ $p->id }}')" />
                            <flux:button size="xs" variant="ghost" icon="archive-box" wire:click="archive('{{ $p->id }}')" wire:confirm="{{ __('vet.common.archive') }}?" />
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    <flux:modal name="product" class="md:w-[28rem]">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ __('care.product') }}</flux:heading>
            <flux:input wire:model="name" :label="__('vet.common.name')" required />
            <flux:input wire:model="manufacturer" :label="__('care.manufacturer')" />
            <flux:select wire:model="kind" :label="__('care.kind')">
                @foreach (CareKind::cases() as $k)
                    <flux:select.option :value="$k->value">{{ __('records.care_kind.'.$k->value) }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model="species" :label="__('owners.pet.species')">
                <flux:select.option value="">{{ __('care.species_any') }}</flux:select.option>
                @foreach (Species::cases() as $s)
                    <flux:select.option :value="$s->value">{{ __('owners.species.'.$s->value) }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:input wire:model="interval" type="number" min="1" :label="__('care.interval')" />
            <flux:select wire:model="inventoryItemId" :label="__('care.stock_item')" :description="__('care.stock_item_hint')">
                <flux:select.option value="">{{ __('vet.common.none') }}</flux:select.option>
                @foreach (\App\Models\InventoryItem::query()->where('active', true)->whereIn('category', ['VACCINE', 'DRUG'])->orderBy('name')->get(['id', 'name']) as $inv)
                    <flux:select.option :value="$inv->id">{{ $inv->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:button type="submit" variant="primary">{{ __('vet.common.save') }}</flux:button>
        </form>
    </flux:modal>
</section>
