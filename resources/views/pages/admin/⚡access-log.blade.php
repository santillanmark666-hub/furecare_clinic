<?php

use App\Enums\AccessAction;
use App\Models\AccessLog;
use App\Models\User;
use App\Support\AccessLogFilters;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/* Access log viewer for ADMIN: filter by user, date, owner, record and action (SPEC 6.8). */
new #[Title('Access log')] class extends Component {
    use WithPagination;

    #[Url]
    public string $user = '';

    #[Url]
    public string $action = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $owner = '';

    #[Url]
    public string $type = '';

    #[Url]
    public string $record = '';

    public function mount(): void
    {
        $this->authorize('viewAny', AccessLog::class);
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('user', 'action', 'from', 'to', 'owner', 'type', 'record');
        $this->resetPage();
    }

    private function filters(): AccessLogFilters
    {
        return AccessLogFilters::fromArray([
            'user' => $this->user, 'action' => $this->action, 'from' => $this->from, 'to' => $this->to,
            'owner' => $this->owner, 'type' => $this->type, 'record' => $this->record,
        ]);
    }

    /** @return LengthAwarePaginator<int, AccessLog> */
    #[Computed]
    public function entries(): LengthAwarePaginator
    {
        $this->authorize('viewAny', AccessLog::class);

        return $this->filters()->query()->paginate(50);
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function users(): Collection
    {
        return User::query()->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function exportUrl(): string
    {
        return route('admin.access-log.export', $this->filters()->toQuery());
    }
}; ?>

<section class="w-full">
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('vet.access_log.title') }}</flux:heading>
            <flux:text class="mt-1">{{ __('vet.access_log.subtitle') }}</flux:text>
        </div>
        @can('export', \App\Models\AccessLog::class)
            <flux:button :href="$this->exportUrl" icon="arrow-down-tray" data-test="export-access-log">{{ __('vet.common.export_csv') }}</flux:button>
        @endcan
    </div>

    <div class="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <flux:select wire:model.live="user" :label="__('vet.access_log.user')">
            <flux:select.option value="">{{ __('vet.common.all') }}</flux:select.option>
            @foreach ($this->users as $u)
                <flux:select.option :value="$u->id">{{ $u->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="action" :label="__('vet.access_log.action')">
            <flux:select.option value="">{{ __('vet.common.all') }}</flux:select.option>
            @foreach (AccessAction::cases() as $case)
                <flux:select.option :value="$case->value">{{ __('vet.access_log.actions.'.$case->value) }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:input wire:model.live="from" type="date" :label="__('vet.common.from')" />
        <flux:input wire:model.live="to" type="date" :label="__('vet.common.to')" />
        <flux:input wire:model.live.debounce.400ms="owner" :label="__('vet.access_log.owner')" />
        <flux:input wire:model.live.debounce.400ms="type" :label="__('vet.access_log.record_type')" :placeholder="__('vet.access_log.record_type_hint')" />
        <flux:input wire:model.live.debounce.400ms="record" :label="__('vet.access_log.record_id')" />
        <div class="flex items-end">
            <flux:button wire:click="clearFilters" variant="ghost">{{ __('vet.common.clear') }}</flux:button>
        </div>
    </div>

    <flux:table :paginate="$this->entries">
        <flux:table.columns>
            <flux:table.column>{{ __('vet.access_log.when') }}</flux:table.column>
            <flux:table.column>{{ __('vet.access_log.user') }}</flux:table.column>
            <flux:table.column>{{ __('vet.access_log.action') }}</flux:table.column>
            <flux:table.column>{{ __('vet.access_log.record') }}</flux:table.column>
            <flux:table.column>{{ __('vet.access_log.ip') }}</flux:table.column>
            <flux:table.column>{{ __('vet.access_log.details') }}</flux:table.column>
        </flux:table.columns>
        <flux:table.rows>
            @forelse ($this->entries as $entry)
                <flux:table.row :key="$entry->id">
                    <flux:table.cell class="whitespace-nowrap">{{ $entry->at->format('j M Y') }}<div class="text-xs text-zinc-500">{{ $entry->at->format('g:i:s A') }}</div></flux:table.cell>
                    <flux:table.cell>
                        {{ $entry->user->name ?? '—' }}
                        @if ($entry->role)
                            <div class="text-xs text-zinc-500">{{ __('vet.roles.'.$entry->role->value) }}</div>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell><flux:badge size="sm" :color="match ($entry->action->value) { 'CREATE', 'UPLOAD', 'IMPORT' => 'green', 'UPDATE' => 'blue', 'DELETE', 'LOGIN_FAILED' => 'red', 'PRINT', 'EXPORT', 'DOWNLOAD' => 'amber', default => 'zinc' }">{{ __('vet.access_log.actions.'.$entry->action->value) }}</flux:badge></flux:table.cell>
                    <flux:table.cell>
                        {{ \App\Support\AccessLogText::record($entry->entity_type) }}
                        @if ($entry->entity_id)<div class="font-mono text-[11px] text-zinc-400" title="{{ __('vet.access_log.record_id') }}">{{ $entry->entity_id }}</div>@endif
                    </flux:table.cell>
                    <flux:table.cell class="text-xs whitespace-nowrap" title="{{ __('vet.access_log.ip_hint') }} {{ $entry->ip_address }}">{{ \App\Support\AccessLogText::ip($entry->ip_address) }}</flux:table.cell>
                    <flux:table.cell class="max-w-sm text-xs whitespace-normal" data-test="log-details">
                        @foreach (\App\Support\AccessLogText::details($entry->details) as $line)
                            <div>{{ $line }}</div>
                        @endforeach
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">{{ __('vet.access_log.empty') }}</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</section>
