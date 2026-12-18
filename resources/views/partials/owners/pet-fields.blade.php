{{-- Pet fields bound to $petForm (PetForm). Used on registration and the owner page. --}}
<div class="grid gap-4 sm:grid-cols-2">
    <flux:input wire:model="petForm.name" :label="__('owners.pet.name')" required autocomplete="off" />
    <flux:select wire:model.live="petForm.species" :label="__('owners.pet.species')">
        @foreach (App\Enums\Species::cases() as $species)
            <flux:select.option :value="$species->value">{{ __('owners.species.'.$species->value) }}</flux:select.option>
        @endforeach
    </flux:select>
    @if ($petForm->species === 'OTHER')
        <flux:input wire:model="petForm.species_other" :label="__('owners.pet.species_other')" />
    @endif
    <flux:input wire:model="petForm.breed" :label="__('owners.pet.breed')" />
    <flux:select wire:model="petForm.sex" :label="__('owners.pet.sex')">
        @foreach (App\Enums\Sex::cases() as $sex)
            <flux:select.option :value="$sex->value">{{ __('owners.sexes.'.$sex->value) }}</flux:select.option>
        @endforeach
    </flux:select>
    <div class="flex items-end pb-2">
        <flux:checkbox wire:model="petForm.neutered" :label="__('owners.pet.neutered')" />
    </div>
    <flux:input type="date" wire:model="petForm.date_of_birth" :label="__('owners.pet.date_of_birth')" :max="now()->toDateString()" />
    <div class="flex items-end pb-2">
        <flux:checkbox wire:model="petForm.date_of_birth_estimated" :label="__('owners.pet.dob_estimated')" />
    </div>
    <flux:input wire:model="petForm.colour_markings" :label="__('owners.pet.colour_markings')" />
    <flux:input wire:model="petForm.microchip_number" :label="__('owners.pet.microchip')" autocomplete="off" />
    <flux:textarea wire:model="petForm.alerts" :label="__('owners.pet.alerts')" rows="2" />
    <flux:textarea wire:model="petForm.allergies" :label="__('owners.pet.allergies')" rows="2" />
    <div class="sm:col-span-2">
        {{-- The key changes once a photo is taken in or saved, so the box never shows a file that was already used. --}}
        <div wire:key="pet-photo-{{ $petForm->petId ?? 'new' }}-{{ $petForm->photo ? 'chosen' : 'empty' }}">
            <flux:input type="file" wire:model="petForm.photo" :label="__('owners.pet.photo')" :description="__('owners.pet.photo_help')" accept="image/jpeg,image/png,image/heic,image/heif" data-test="pet-photo-input" />
        </div>
        <div wire:loading.flex wire:target="petForm.photo" class="mt-2 items-center gap-2 text-sm text-zinc-600">
            <flux:icon.arrow-path variant="mini" class="animate-spin" /> {{ __('owners.pet.photo_uploading') }}
        </div>
        @if ($petForm->photo)
            <div wire:loading.remove wire:target="petForm.photo" class="mt-2 flex items-center gap-3 rounded-lg border border-emerald-200 bg-emerald-50 p-2 text-sm text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200" data-test="pet-photo-ready">
                @php
                    try { $preview = $petForm->photo->temporaryUrl(); } catch (\Throwable) { $preview = null; }
                @endphp
                @if ($preview)
                    <img src="{{ $preview }}" alt="" class="size-12 rounded-md object-cover">
                @else
                    <flux:icon.photo class="size-6" />
                @endif
                <span>{{ __('owners.pet.photo_ready') }}</span>
            </div>
        @endif
    </div>
</div>
