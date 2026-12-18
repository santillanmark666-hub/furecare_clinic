<?php

use App\Models\Attachment;
use App\Services\Records\Attachments;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/*
 * In-browser file viewer (SPEC 6.3). The page itself shows no file content; the
 * PDF or image is loaded from AttachmentController through a 5-minute signed link,
 * and that request is what the access log records.
 */
new class extends Component {
    #[Locked]
    public string $attachmentId;

    public function mount(Attachment $attachment): void
    {
        $this->authorize('view', $attachment);
        $this->attachmentId = $attachment->id;
    }

    public function rendering(\Illuminate\View\View $view): void
    {
        $view->title($this->attachment->title);
    }

    #[Computed]
    public function attachment(): Attachment
    {
        return Attachment::query()->with(['owner', 'pet', 'uploadedBy'])->findOrFail($this->attachmentId);
    }
}; ?>

@php
    $a = $this->attachment;
    $files = app(Attachments::class);
@endphp

<section class="w-full space-y-6">
    @if ($a->visit_id)
        <x-back-link :href="route('visits.show', $a->visit_id)" :to="__('records.visit')" class="-mb-3" />
    @else
        <x-back-link :href="route('owners.show', $a->owner_id)" :to="$a->owner->full_name" class="-mb-3" />
    @endif
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:text size="sm">
                <a href="{{ route('owners.show', $a->owner_id) }}" class="hover:underline" wire:navigate>{{ $a->owner->full_name }}</a>
                @if ($a->pet) › {{ $a->pet->name }} @endif
                @if ($a->visit_id) › <a href="{{ route('visits.show', $a->visit_id) }}" class="hover:underline" wire:navigate>{{ __('records.visit') }}</a> @endif
            </flux:text>
            <flux:heading size="xl">{{ $a->title }}</flux:heading>
            <flux:text size="sm">
                {{ __('records.attachment_type.'.$a->type->value) }} · {{ $a->document_date?->format('j M Y') }} · {{ $a->file_name }} · {{ Number::fileSize($a->size_bytes) }}
                · {{ __('records.viewer.uploaded', ['name' => $a->uploadedBy->name ?? '—', 'date' => $a->created_at?->format('j M Y')]) }}
            </flux:text>
        </div>
        <flux:button icon="arrow-down-tray" :href="$files->fileUrl($a, download: true)">{{ __('records.viewer.download') }}</flux:button>
    </div>

    @if ($files->isPdf($a))
        <iframe src="{{ $files->fileUrl($a) }}" title="{{ $a->title }}" class="h-[80vh] w-full rounded-xl border border-zinc-200 bg-white dark:border-zinc-700"></iframe>
    @elseif ($files->isImage($a))
        <img src="{{ $files->fileUrl($a) }}" alt="{{ $a->title }}" class="max-h-[80vh] rounded-xl border border-zinc-200 dark:border-zinc-700">
    @else
        <flux:callout icon="document">{{ __('records.viewer.no_preview') }}</flux:callout>
    @endif
    <flux:text size="sm" class="text-zinc-500">{{ __('records.viewer.expires') }}</flux:text>
</section>
