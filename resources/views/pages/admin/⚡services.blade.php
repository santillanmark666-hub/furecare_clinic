<?php

use App\Enums\AccessAction;
use App\Enums\ServiceCategory;
use App\Models\ServiceType;
use App\Services\AccessLogger;
use App\Services\Billing\Money;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Services and prices: what can be booked on the calendar and added to an invoice.
 * Services are shared by all branches. Switching one off hides it from new bookings and invoices,
 * but keeps it on past appointments and invoices.
 */
new #[Title('Services and prices')] class extends Component {
    public ?string $editingId = null;

    public string $name = '';

    public string $category = 'CONSULT';

    public string $duration = '30';

    public string $price = '';

    public bool $active = true;

    public bool $showOnWebsite = false;

    public string $publicDescription = '';

    public string $search = '';

    public function mount(): void
    {
        $this->authorize('settings.manage');
    }

    /** @return Collection<int, ServiceType> */
    #[Computed]
    public function services(): Collection
    {
        return ServiceType::query()
            ->when(trim($this->search) !== '', fn ($q) => $q->where('name', 'like', '%'.trim($this->search).'%'))
            ->orderByDesc('active')->orderBy('category')->orderBy('name')
            ->get();
    }

    public function edit(?string $id = null): void
    {
        $s = $id ? ServiceType::query()->findOrFail($id) : null;
        $this->editingId = $s?->id;
        $this->name = $s->name ?? '';
        $this->category = $s?->category->value ?? ServiceCategory::CONSULT->value;
        $this->duration = (string) ($s->default_duration_minutes ?? 30);
        $this->price = $s ? number_format($s->price / 100, 2, '.', '') : '';
        $this->active = $s->active ?? true;
        $this->showOnWebsite = (bool) ($s->show_on_website ?? false);
        $this->publicDescription = (string) ($s->public_description ?? '');
        $this->resetValidation();
        Flux::modal('service')->show();
    }

    public function save(AccessLogger $accessLog): void
    {
        $this->authorize('settings.manage');
        $data = $this->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('service_types', 'name')->ignore($this->editingId)->whereNull('archived_at')],
            'category' => ['required', Rule::in(ServiceCategory::values())],
            'duration' => ['required', 'integer', 'min:0', 'max:600'],
            'price' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'active' => ['boolean'],
            'showOnWebsite' => ['boolean'],
            'publicDescription' => ['nullable', 'string', 'max:500'],
        ], [], [
            'name' => __('services.name'), 'duration' => __('services.duration'), 'price' => __('services.price'),
        ]);

        $service = $this->editingId ? ServiceType::query()->findOrFail($this->editingId) : new ServiceType;
        $service->fill([
            'name' => trim($data['name']),
            'category' => $data['category'],
            'default_duration_minutes' => (int) $data['duration'],
            'price' => Money::parse($data['price']),
            'active' => $data['active'],
            'show_on_website' => $data['showOnWebsite'],
            'public_description' => trim((string) $data['publicDescription']) ?: null,
        ])->save();

        $accessLog->log($this->editingId ? AccessAction::UPDATE : AccessAction::CREATE, $service);
        unset($this->services);
        Flux::modal('service')->close();
        Flux::toast(__('services.saved', ['name' => $service->name]), variant: 'success');
    }

    /** Switch a service on or off without opening it. */
    public function toggle(string $id, AccessLogger $accessLog): void
    {
        $this->authorize('settings.manage');
        $service = ServiceType::query()->findOrFail($id);
        $service->update(['active' => ! $service->active]);
        $accessLog->log(AccessAction::UPDATE, $service, details: ['active' => $service->active]);
        unset($this->services);
    }
}; ?>

<section class="w-full max-w-5xl space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="xl">{{ __('services.title') }}</flux:heading>
            <flux:text class="mt-1">{{ __('services.intro') }}</flux:text>
        </div>
        <flux:button icon="plus" variant="primary" wire:click="edit" data-test="add-service">{{ __('services.add') }}</flux:button>
    </div>

    <div class="max-w-sm">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('services.search')" clearable />
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/60">
                <tr>
                    <th class="px-4 py-2 text-start">{{ __('services.name') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('services.category') }}</th>
                    <th class="px-4 py-2 text-end whitespace-nowrap">{{ __('services.duration_short') }}</th>
                    <th class="px-4 py-2 text-end">{{ __('services.price') }}</th>
                    <th class="px-4 py-2 text-start">{{ __('services.status') }}</th>
                    <th></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->services as $s)
                    <tr wire:key="svc-{{ $s->id }}" class="{{ $s->active ? '' : 'text-zinc-400' }}">
                        <td class="px-4 py-2.5">
                            <div class="font-medium {{ $s->active ? 'text-zinc-900 dark:text-white' : '' }}">{{ $s->name }}</div>
                            @if ($s->show_on_website)
                                <div class="text-xs text-zinc-500">{{ __('services.on_website') }}</div>
                            @endif
                        </td>
                        <td class="px-4 py-2.5">{{ __('billing.service_categories')[$s->category->value] ?? $s->category->value }}</td>
                        <td class="px-4 py-2.5 text-end tabular-nums whitespace-nowrap">{{ $s->default_duration_minutes > 0 ? __('services.minutes', ['n' => $s->default_duration_minutes]) : '—' }}</td>
                        <td class="px-4 py-2.5 text-end tabular-nums whitespace-nowrap">{{ $s->price > 0 ? Money::format($s->price) : __('services.price_on_invoice') }}</td>
                        <td class="px-4 py-2.5">
                            @if ($s->active)
                                <flux:badge size="sm" color="green">{{ __('services.active') }}</flux:badge>
                            @else
                                <flux:badge size="sm" color="zinc">{{ __('services.inactive') }}</flux:badge>
                            @endif
                        </td>
                        <td class="px-4 py-2.5 text-end whitespace-nowrap">
                            <flux:button size="xs" icon="pencil-square" wire:click="edit('{{ $s->id }}')">{{ __('services.edit') }}</flux:button>
                            <flux:button size="xs" variant="ghost" :icon="$s->active ? 'eye-slash' : 'eye'" wire:click="toggle('{{ $s->id }}')">{{ $s->active ? __('services.switch_off') : __('services.switch_on') }}</flux:button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-zinc-400">{{ __('services.none') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <flux:text size="sm" class="text-zinc-500">{{ __('services.off_note') }}</flux:text>

    <flux:modal name="service" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-4">
            <div>
                <flux:heading size="lg">{{ $editingId ? __('services.edit_title') : __('services.add_title') }}</flux:heading>
                <flux:text size="sm" class="mt-1">{{ __('services.form_intro') }}</flux:text>
            </div>
            <flux:input wire:model="name" :label="__('services.name')" :placeholder="__('services.name_example')" required />
            <flux:select wire:model="category" :label="__('services.category')" :description="__('services.category_hint')">
                @foreach (ServiceCategory::cases() as $c)
                    <flux:select.option :value="$c->value">{{ __('billing.service_categories')[$c->value] ?? $c->value }}</flux:select.option>
                @endforeach
            </flux:select>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="price" type="number" step="0.01" min="0" :label="__('services.price_peso')" :description="__('services.price_hint')" required />
                <flux:input wire:model="duration" type="number" min="0" step="5" :label="__('services.duration')" :description="__('services.duration_hint')" required />
            </div>
            <flux:switch wire:model="active" :label="__('services.active_label')" :description="__('services.active_hint')" />
            <flux:switch wire:model.live="showOnWebsite" :label="__('services.website_label')" :description="__('services.website_hint')" />
            @if ($showOnWebsite)
                <flux:textarea wire:model="publicDescription" rows="2" :label="__('services.public_description')" />
            @endif
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('vet.common.cancel') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ __('services.save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
