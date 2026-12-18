<x-layouts::app :title="__($section)">
    <div class="flex w-full flex-col gap-4">
        <flux:heading size="xl" level="1">{{ __($section) }}</flux:heading>
        <flux:callout icon="wrench-screwdriver">
            <flux:callout.text>{{ __('vet.coming_soon.body', ['milestone' => $milestone]) }}</flux:callout.text>
        </flux:callout>
    </div>
</x-layouts::app>
