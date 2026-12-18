<?php

use App\Models\Owner;
use App\Services\Owners\OwnerSearch;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Owners and pets (SPEC 6.1): one search box for owner name, mobile, pet name or
 * microchip. One click on a result opens the owner profile page.
 */
new #[Title('Owners and pets')] class extends Component {
    #[Url(as: 'q', except: '')]
    public string $search = '';

    public function mount(): void
    {
        $this->authorize('viewAny', Owner::class);
    }

    /** @return Collection<int, Owner> */
    #[Computed]
    public function results(): Collection
    {
        if (mb_strlen(trim($this->search)) >= OwnerSearch::MIN_LENGTH) {
            return app(OwnerSearch::class)->search($this->search);
        }

        return Owner::query()
            ->whereNull('anonymised_at')
            ->with(['pets' => fn ($q) => $q->orderBy('name')])
            ->latest('updated_at')
            ->limit(15)
            ->get();
    }
}; ?>

<section class="w-full">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('owners.title') }}</flux:heading>
        </div>
        @can('create', App\Models\Owner::class)
            <flux:button variant="primary" icon="plus" :href="route('owners.create')" wire:navigate data-test="register-owner">
                {{ __('owners.register') }}
            </flux:button>
        @endcan
    </div>

    <flux:input
        wire:model.live.debounce.250ms="search"
        icon="magnifying-glass"
        :label="__('owners.search')"
        :placeholder="__('owners.search_placeholder')"
        autofocus
        clearable
        data-test="owner-search"
    />
    <flux:text class="mt-1 text-xs">{{ __('owners.search_hint') }}</flux:text>

    <div class="mt-6">
        @if (mb_strlen(trim($search)) < 2)
            <flux:heading size="sm" class="mb-2 text-zinc-500">{{ __('owners.recent') }}</flux:heading>
        @endif

        @if ($this->results->isEmpty() && mb_strlen(trim($search)) >= 2)
            <flux:callout icon="magnifying-glass" variant="secondary">
                <flux:callout.text>{{ __('owners.no_results', ['term' => $search]) }}</flux:callout.text>
            </flux:callout>
        @endif

        <ul class="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700" wire:loading.class="opacity-60">
            @foreach ($this->results as $owner)
                <li wire:key="owner-{{ $owner->id }}">
                    <a href="{{ route('owners.show', $owner) }}" wire:navigate
                       class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 hover:bg-zinc-50 focus:bg-zinc-50 focus:outline-none dark:hover:bg-zinc-800 dark:focus:bg-zinc-800">
                        <div class="min-w-0">
                            <div class="font-medium text-zinc-900 dark:text-white">{{ $owner->full_name }}</div>
                            <div class="text-sm text-zinc-500">
                                @if ($contact = $owner->mobileDisplay() ?: $owner->email)
                                    {{ $contact }}
                                    <span class="mx-1">·</span>
                                @endif
                                {{ trans_choice('owners.pets_count', $owner->pets->count(), ['count' => $owner->pets->count()]) }}
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-1">
                            @foreach ($owner->pets as $pet)
                                <flux:badge size="sm" :color="$pet->isActive() ? 'zinc' : 'zinc'" @class(['opacity-50 line-through' => ! $pet->isActive()])>
                                    {{ $pet->name }} · {{ $pet->speciesLabel() }}
                                    @if ($pet->microchip_number && str_contains(mb_strtoupper($pet->microchip_number), mb_strtoupper(trim($search))) && mb_strlen(trim($search)) >= 2)
                                        · {{ $pet->microchip_number }}
                                    @endif
                                </flux:badge>
                            @endforeach
                        </div>
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
</section>
