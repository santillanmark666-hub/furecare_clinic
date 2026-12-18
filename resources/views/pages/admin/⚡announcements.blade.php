<?php

use App\Enums\AccessAction;
use App\Models\Announcement;
use App\Models\Branch;
use App\Services\AccessLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * Announcements (clinic website and owner portal). Admins and front desk write the notice, optionally upload
 * the poster picture, choose the dates and publish. Pictures are public by design, so no personal data goes in.
 */
new #[Title('Announcements')] class extends Component {
    use WithFileUploads;

    public ?string $editingId = null;

    public string $kind = 'INFO';

    public string $title = '';

    public string $body = '';

    public string $branchId = '';

    public string $showFrom = '';

    public string $showUntil = '';

    public bool $pinned = false;

    public bool $published = true;

    public string $imageAlt = '';

    public bool $removeImage = false;

    public $image = null;

    public ?string $currentImagePath = null;

    public function mount(): void
    {
        $this->authorize('announcements.manage');
    }

    /** @return Collection<int, Announcement> */
    #[Computed]
    public function announcements(): Collection
    {
        return Announcement::query()->with('branch:id,name')->orderByDesc('pinned')->orderByDesc('created_at')->limit(100)->get();
    }

    /** @return Collection<int, Branch> */
    #[Computed]
    public function branches(): Collection
    {
        return Branch::query()->where('active', true)->orderBy('created_at')->get();
    }

    public function create(): void
    {
        $this->authorize('announcements.manage');
        $this->reset(['editingId', 'title', 'body', 'branchId', 'showFrom', 'showUntil', 'imageAlt', 'removeImage', 'image', 'currentImagePath']);
        $this->kind = 'INFO';
        $this->pinned = false;
        $this->published = true;
        $this->resetValidation();
        Flux::modal('announcement')->show();
    }

    public function edit(string $id): void
    {
        $this->authorize('announcements.manage');
        $a = Announcement::query()->findOrFail($id);
        $this->editingId = $a->id;
        $this->kind = $a->kind;
        $this->title = $a->title;
        $this->body = (string) $a->body;
        $this->branchId = (string) $a->branch_id;
        $this->showFrom = $a->show_from?->toDateString() ?? '';
        $this->showUntil = $a->show_until?->toDateString() ?? '';
        $this->pinned = $a->pinned;
        $this->published = $a->published;
        $this->imageAlt = (string) $a->image_alt;
        $this->removeImage = false;
        $this->image = null;
        $this->currentImagePath = $a->image_path;
        $this->resetValidation();
        Flux::modal('announcement')->show();
    }

    public function save(AccessLogger $accessLog): void
    {
        $this->authorize('announcements.manage');
        $this->validate([
            'kind' => ['required', Rule::in(Announcement::KINDS)],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:2000'],
            'branchId' => ['nullable', Rule::exists('branches', 'id')],
            'showFrom' => ['nullable', 'date'],
            'showUntil' => ['nullable', 'date'],
            'imageAlt' => ['nullable', 'string', 'max:200'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ], attributes: ['title' => __('announcements.heading'), 'body' => __('announcements.message'), 'image' => __('announcements.picture')]);

        if ($this->showFrom !== '' && $this->showUntil !== '' && $this->showUntil < $this->showFrom) {
            $this->addError('showUntil', __('announcements.bad_dates'));

            return;
        }

        $a = $this->editingId ? Announcement::query()->findOrFail($this->editingId) : new Announcement;
        $a->fill([
            'kind' => $this->kind, 'title' => trim($this->title), 'body' => trim($this->body) ?: null, 'branch_id' => $this->branchId ?: null,
            'show_from' => $this->showFrom ?: null, 'show_until' => $this->showUntil ?: null, 'pinned' => $this->pinned, 'published' => $this->published,
            'image_alt' => trim($this->imageAlt) ?: null,
        ]);

        if (($this->removeImage || $this->image) && $a->image_path) {
            Storage::disk('local')->delete($a->image_path);
            $a->image_path = null;
            $a->image_mime = null;
        }
        if ($this->image) {
            $a->image_path = $this->image->store('announcements', 'local');
            $a->image_mime = $this->image->getMimeType();
        }

        $creating = ! $a->exists;
        $a->save();
        $accessLog->log($creating ? AccessAction::CREATE : AccessAction::UPDATE, $a, details: ['entity' => 'announcement']);

        unset($this->announcements);
        Flux::modal('announcement')->close();
        Flux::toast(__('announcements.saved'), variant: 'success');
    }

    public function togglePublished(string $id, AccessLogger $accessLog): void
    {
        $this->authorize('announcements.manage');
        $a = Announcement::query()->findOrFail($id);
        $a->forceFill(['published' => ! $a->published])->save();
        $accessLog->log(AccessAction::UPDATE, $a, details: ['entity' => 'announcement', 'published' => $a->published]);
        unset($this->announcements);
    }

    public function remove(string $id, AccessLogger $accessLog): void
    {
        $this->authorize('announcements.manage');
        $a = Announcement::query()->findOrFail($id);
        $a->delete(); // archived, not erased
        $accessLog->log(AccessAction::DELETE, $a, details: ['entity' => 'announcement']);
        unset($this->announcements);
        Flux::toast(__('announcements.deleted'), variant: 'success');
    }
}; ?>

<section class="w-full max-w-4xl space-y-6">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="max-w-2xl">
            <flux:heading size="xl" level="1">{{ __('announcements.title') }}</flux:heading>
            <flux:text class="mt-1">{{ __('announcements.intro') }}</flux:text>
        </div>
        <flux:button variant="primary" icon="plus" wire:click="create">{{ __('announcements.add') }}</flux:button>
    </div>

    <div class="divide-y divide-zinc-100 rounded-xl border border-zinc-200 bg-white dark:divide-zinc-800 dark:border-zinc-700 dark:bg-zinc-900" data-test="announcements">
        @forelse ($this->announcements as $a)
            @php
                $state = ! $a->published ? 'hidden' : ($a->show_from && $a->show_from->gt(today()) ? 'scheduled' : ($a->show_until && $a->show_until->lt(today()) ? 'ended' : 'live'));
                $color = ['live' => 'green', 'scheduled' => 'amber', 'ended' => 'zinc', 'hidden' => 'zinc'][$state];
            @endphp
            @php
                $icon = ['CLOSURE' => 'no-symbol', 'PROMO' => 'tag', 'INFO' => 'megaphone'][$a->kind] ?? 'megaphone';
                $tile = ['CLOSURE' => 'bg-red-50 text-red-600 dark:bg-red-500/10', 'PROMO' => 'bg-amber-50 text-amber-600 dark:bg-amber-500/10', 'INFO' => 'bg-sky-50 text-sky-600 dark:bg-sky-500/10'][$a->kind] ?? 'bg-zinc-100 text-zinc-600';
            @endphp
            <div class="flex flex-col gap-3 p-4 sm:flex-row sm:items-center sm:gap-4" wire:key="a-{{ $a->id }}">
                <div class="flex min-w-0 flex-1 items-start gap-4">
                    <div class="flex size-11 shrink-0 items-center justify-center rounded-lg {{ $tile }}">
                        <flux:icon :name="$icon" class="size-5" />
                    </div>
                    <div class="min-w-0 flex-1 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <flux:badge size="sm" :color="$color">{{ __('announcements.'.$state) }}</flux:badge>
                            <flux:badge size="sm">{{ __('announcements.kinds.'.$a->kind) }}</flux:badge>
                            @if ($a->pinned)<flux:badge size="sm" color="red">{{ __('announcements.pinned') }}</flux:badge>@endif
                        </div>
                        <div class="line-clamp-2 font-medium text-zinc-900 dark:text-white" title="{{ $a->title }}">{{ $a->title }}</div>
                        <div class="text-sm text-zinc-500">
                            {{ $a->branch?->name ?? __('announcements.all_branches') }}
                            @if ($a->show_from || $a->show_until) · {{ $a->show_from?->format('j M Y') ?? '…' }} – {{ $a->show_until?->format('j M Y') ?? '…' }} @endif
                            @if ($a->image_path) · {{ __('announcements.has_picture') }} @endif
                        </div>
                    </div>
                </div>
                <div class="flex shrink-0 items-center gap-1 ps-15 sm:ps-0">
                    <flux:button size="sm" icon="pencil-square" wire:click="edit('{{ $a->id }}')">{{ __('announcements.edit_short') }}</flux:button>
                    <flux:button size="sm" variant="ghost" :icon="$a->published ? 'eye-slash' : 'eye'" wire:click="togglePublished('{{ $a->id }}')">{{ $a->published ? __('announcements.hide') : __('announcements.publish') }}</flux:button>
                    <flux:button size="sm" variant="ghost" icon="trash" class="text-red-600!" wire:click="remove('{{ $a->id }}')" wire:confirm="{{ __('announcements.delete') }}?">{{ __('announcements.delete') }}</flux:button>
                </div>
            </div>
        @empty
            <p class="p-6 text-center text-zinc-400">{{ __('announcements.none') }}</p>
        @endforelse
    </div>

    <flux:modal name="announcement" class="w-full max-w-xl">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? __('announcements.edit') : __('announcements.add') }}</flux:heading>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="kind" :label="__('announcements.kind')">
                    @foreach (__('announcements.kinds') as $k => $label)
                        <flux:select.option value="{{ $k }}">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="branchId" :label="__('announcements.branch')">
                    <flux:select.option value="">{{ __('announcements.all_branches') }}</flux:select.option>
                    @foreach ($this->branches as $b)
                        <flux:select.option value="{{ $b->id }}">{{ $b->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>
            <flux:input wire:model="title" :label="__('announcements.heading')" required maxlength="160" />
            <flux:textarea wire:model="body" rows="4" :label="__('announcements.message')" />
            <div>
                <flux:input wire:model="image" type="file" accept="image/png,image/jpeg,image/webp" :label="__('announcements.picture')" />
                <flux:text class="mt-1 text-xs">{{ __('announcements.picture_note') }}</flux:text>
                @if ($currentImagePath && ! $image)
                    <flux:checkbox wire:model="removeImage" class="mt-2" :label="__('announcements.remove_picture')" />
                @endif
            </div>
            <flux:input wire:model="imageAlt" :label="__('announcements.picture_alt')" maxlength="200" />
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="showFrom" type="date" :label="__('announcements.show_from')" />
                <flux:input wire:model="showUntil" type="date" :label="__('announcements.show_until')" />
            </div>
            <flux:text class="text-xs">{{ __('announcements.dates_note') }}</flux:text>
            <div class="flex flex-wrap gap-6">
                <flux:switch wire:model="published" :label="__('announcements.published')" />
                <flux:switch wire:model="pinned" :label="__('announcements.pinned')" />
            </div>
            <flux:button type="submit" variant="primary">{{ __('announcements.save') }}</flux:button>
        </form>
    </flux:modal>
</section>
