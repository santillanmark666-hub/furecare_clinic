{{-- Owner fields bound to $ownerForm (OwnerForm). Used on registration and the owner page. --}}
<div class="grid gap-4 sm:grid-cols-2">
    <flux:input wire:model="ownerForm.full_name" :label="__('owners.fields.full_name')" required autocomplete="off" class="sm:col-span-2" />
    <flux:input wire:model="ownerForm.mobile" type="tel" :label="__('owners.fields.mobile')" :description="__('owners.fields.mobile_help')" autocomplete="off" />
    <flux:input wire:model="ownerForm.email" type="email" :label="__('owners.fields.email')" autocomplete="off" />
    <flux:input wire:model="ownerForm.address" :label="__('owners.fields.address')" autocomplete="off" class="sm:col-span-2" />
    <flux:select wire:model="ownerForm.preferred_channel" :label="__('owners.fields.preferred_channel')">
        @foreach (['SMS', 'EMAIL', 'BOTH'] as $channel)
            <flux:select.option :value="$channel">{{ __('owners.channels.'.$channel) }}</flux:select.option>
        @endforeach
    </flux:select>
    <div class="hidden sm:block"></div>
    <flux:input wire:model="ownerForm.secondary_contact_name" :label="__('owners.fields.secondary_contact_name')" autocomplete="off" />
    <flux:input wire:model="ownerForm.secondary_contact_mobile" type="tel" :label="__('owners.fields.secondary_contact_mobile')" autocomplete="off" />
    <flux:textarea wire:model="ownerForm.notes" :label="__('owners.fields.notes')" rows="2" class="sm:col-span-2" />
</div>
