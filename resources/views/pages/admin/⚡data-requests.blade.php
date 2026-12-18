<?php

use App\Enums\DataRequestStatus;
use App\Enums\DataRequestType;
use App\Models\DataRequest;
use App\Models\Owner;
use App\Services\Owners\OwnerSearch;
use App\Services\Privacy\OwnerAnonymiser;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/* Owner data requests: copy, correction, anonymise (SPEC 7.2). Admin only. */
new #[Title('Data requests')] class extends Component {
    public string $search = '';

    public ?string $ownerId = null;

    public string $type = 'EXPORT';

    public string $notes = '';

    public ?string $anonymiseId = null;

    public function mount(): void
    {
        $this->authorize('data-requests.manage');
    }

    /** @return Collection<int, Owner> */
    #[Computed]
    public function matches(): Collection
    {
        return mb_strlen(trim($this->search)) < 2 ? collect() : app(OwnerSearch::class)->search($this->search, 6)->toBase();
    }

    #[Computed]
    public function selected(): ?Owner
    {
        return $this->ownerId ? Owner::query()->find($this->ownerId) : null;
    }

    /** @return Collection<int, DataRequest> */
    #[Computed]
    public function requests(): Collection
    {
        return DataRequest::query()->with('owner:id,full_name,anonymised_at')->latest('created_at')->limit(100)->get()->toBase();
    }

    public function pick(string $id): void
    {
        $this->ownerId = Owner::query()->findOrFail($id)->id;
        $this->search = '';
    }

    public function create(): void
    {
        $this->authorize('data-requests.manage');
        $this->validate(['ownerId' => ['required', 'exists:owners,id'], 'type' => ['required', Rule::enum(DataRequestType::class)], 'notes' => ['nullable', 'string', 'max:1000']]);
        DataRequest::query()->create(['owner_id' => $this->ownerId, 'type' => $this->type, 'status' => DataRequestStatus::OPEN, 'notes' => $this->notes ?: null]);
        $this->reset('ownerId', 'notes', 'search');
        unset($this->requests, $this->selected);
        Flux::toast(__('privacy.created'), variant: 'success');
    }

    public function setStatus(string $id, string $status): void
    {
        $this->authorize('data-requests.manage');
        $request = DataRequest::query()->findOrFail($id);
        $new = DataRequestStatus::from($status);
        abort_unless(in_array($new, [DataRequestStatus::DONE, DataRequestStatus::REJECTED, DataRequestStatus::IN_PROGRESS], true), 422);
        $request->forceFill(['status' => $new, 'handled_by_id' => auth()->id(), 'completed_at' => $new === DataRequestStatus::IN_PROGRESS ? null : now()])->save();
        unset($this->requests);
    }

    public function confirmAnonymise(string $id): void
    {
        $this->authorize('data-requests.manage');
        $this->anonymiseId = DataRequest::query()->findOrFail($id)->id;
        Flux::modal('anonymise')->show();
    }

    public function anonymise(): void
    {
        $this->authorize('data-requests.manage');
        $request = DataRequest::query()->with('owner')->findOrFail($this->anonymiseId);
        if ($request->owner->anonymised_at !== null) {
            Flux::toast(__('privacy.already'), variant: 'warning');

            return;
        }
        $this->authorize('anonymise', $request->owner);
        app(OwnerAnonymiser::class)($request->owner);
        $request->forceFill(['status' => DataRequestStatus::DONE, 'handled_by_id' => auth()->id(), 'completed_at' => now()])->save();
        $this->anonymiseId = null;
        unset($this->requests);
        Flux::modal('anonymise')->close();
        Flux::toast(__('privacy.anonymised'), variant: 'success');
    }
}; ?>

<section class="w-full max-w-4xl space-y-6">
    <div>
        <flux:heading size="xl">{{ __('privacy.title') }}</flux:heading>
        <flux:text>{{ __('privacy.intro') }}</flux:text>
    </div>

    <form wire:submit="create" class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
        <flux:heading>{{ __('privacy.new') }}</flux:heading>
        @if ($this->selected)
            <flux:text>{{ __('privacy.owner') }}: <strong>{{ $this->selected->full_name }}</strong>
                <flux:button size="xs" variant="ghost" wire:click="$set('ownerId', null)">×</flux:button></flux:text>
        @else
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :label="__('privacy.search')" />
            <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                @foreach ($this->matches as $o)
                    <li wire:key="m-{{ $o->id }}"><button type="button" class="w-full py-2 text-start hover:underline" wire:click="pick('{{ $o->id }}')">{{ $o->full_name }} <span class="text-zinc-500">{{ $o->mobileDisplay() }}</span></button></li>
                @endforeach
            </ul>
            @error('ownerId') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
        @endif
        <flux:select wire:model="type" :label="__('privacy.type')">
            @foreach (DataRequestType::cases() as $t)<flux:select.option :value="$t->value">{{ __('privacy.types.'.$t->value) }}</flux:select.option>@endforeach
        </flux:select>
        <flux:textarea wire:model="notes" rows="2" :label="__('privacy.notes')" />
        <flux:button type="submit" variant="primary">{{ __('privacy.new') }}</flux:button>
    </form>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm">
            <thead class="border-b border-zinc-200 text-xs text-zinc-500 dark:border-zinc-700"><tr>
                <th class="px-3 py-2 text-start">{{ __('privacy.date') }}</th><th class="px-3 py-2 text-start">{{ __('privacy.owner') }}</th>
                <th class="px-3 py-2 text-start">{{ __('privacy.type') }}</th><th class="px-3 py-2 text-start">{{ __('privacy.status') }}</th><th></th></tr></thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->requests as $r)
                    <tr wire:key="dr-{{ $r->id }}">
                        <td class="px-3 py-2 whitespace-nowrap">{{ $r->created_at->format('j M Y') }}</td>
                        <td class="px-3 py-2">{{ $r->owner->full_name }}</td>
                        <td class="px-3 py-2">{{ __('privacy.types.'.$r->type->value) }}</td>
                        <td class="px-3 py-2"><flux:badge size="sm" :color="match ($r->status) { DataRequestStatus::DONE => 'green', DataRequestStatus::REJECTED => 'zinc', default => 'amber' }">{{ __('privacy.statuses.'.$r->status->value) }}</flux:badge></td>
                        <td class="px-3 py-2 text-end whitespace-nowrap">
                            @if (in_array($r->status, [DataRequestStatus::OPEN, DataRequestStatus::IN_PROGRESS], true))
                                @if ($r->type === DataRequestType::EXPORT)
                                    <flux:button size="xs" icon="arrow-down-tray" :href="route('admin.data-requests.export', $r)" data-test="export">{{ __('privacy.export') }}</flux:button>
                                @elseif ($r->type === DataRequestType::CORRECTION)
                                    <flux:button size="xs" :href="route('owners.show', $r->owner_id)" wire:navigate>{{ __('privacy.correct') }}</flux:button>
                                    <flux:button size="xs" variant="ghost" wire:click="setStatus('{{ $r->id }}', 'DONE')">{{ __('privacy.mark_done') }}</flux:button>
                                @else
                                    <flux:button size="xs" variant="danger" wire:click="confirmAnonymise('{{ $r->id }}')">{{ __('privacy.anonymise') }}</flux:button>
                                @endif
                                <flux:button size="xs" variant="ghost" wire:click="setStatus('{{ $r->id }}', 'REJECTED')">{{ __('privacy.reject') }}</flux:button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-3 py-6 text-center text-zinc-400">{{ __('privacy.empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <flux:modal name="anonymise" class="w-full max-w-md">
        <div class="space-y-4">
            <flux:heading size="lg">{{ __('privacy.anonymise_title') }}</flux:heading>
            <flux:text>{{ __('privacy.anonymise_body') }}</flux:text>
            <flux:button variant="danger" wire:click="anonymise">{{ __('privacy.anonymise') }}</flux:button>
        </div>
    </flux:modal>
</section>
