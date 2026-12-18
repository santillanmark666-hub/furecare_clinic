@props(['href', 'to'])
{{-- "Back to …" link at the top of pages opened from a list. $to is the name of the page it goes back to. --}}
<a href="{{ $href }}" wire:navigate data-test="back-link"
   {{ $attributes->merge(['class' => 'inline-flex w-fit items-center gap-1.5 rounded-md py-1 pe-2 text-sm font-medium text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white']) }}>
    <flux:icon.arrow-left variant="micro" />
    {{ __('vet.common.back_to', ['page' => $to]) }}
</a>
