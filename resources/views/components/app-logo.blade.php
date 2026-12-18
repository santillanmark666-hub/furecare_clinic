@props([
    'sidebar' => false,
])

@if($sidebar)
    <flux:sidebar.brand name="Furcare Veterinary" {{ $attributes }}>
        <x-slot name="logo" class="flex size-9 items-center justify-center">
            <x-app-logo-icon class="size-9 rounded-full" />
        </x-slot>
    </flux:sidebar.brand>
@else
    <flux:brand name="Furcare Veterinary" {{ $attributes }}>
        <x-slot name="logo" class="flex size-9 items-center justify-center">
            <x-app-logo-icon class="size-9 rounded-full" />
        </x-slot>
    </flux:brand>
@endif
