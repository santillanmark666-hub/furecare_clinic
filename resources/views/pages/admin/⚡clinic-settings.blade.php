<?php

use App\Enums\AccessAction;
use App\Models\ClinicSettings;
use App\Services\AccessLogger;
use App\Support\CurrentClinic;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Branch clinic settings (SPEC 5). SMS and reminder settings are added in Milestone 4.
 * Money is entered in pesos here and stored in centavos.
 */
new #[Title('Clinic settings')] class extends Component {
    public string $clinic_name = '';

    public string $address = '';

    public string $contact_phone = '';

    public string $tin = '';

    public bool $vat_registered = false;

    public string $vat_rate = '12';

    public string $receipt_footer = '';

    public string $discount_threshold_pesos = '500';

    public int $session_timeout_minutes = 1440;

    public bool $front_desk_can_view_attachments = true;

    public string $privacy_notice_text = '';

    public string $branch_name = '';

    public function mount(CurrentClinic $clinic): void
    {
        $settings = $clinic->settings();
        $this->authorize('view', $settings);

        $this->branch_name = $clinic->branch()->name;
        $this->clinic_name = $settings->clinic_name;
        $this->address = (string) $settings->address;
        $this->contact_phone = (string) $settings->contact_phone;
        $this->tin = (string) $settings->tin;
        $this->vat_registered = $settings->vat_registered;
        $this->vat_rate = (string) $settings->vat_rate;
        $this->receipt_footer = (string) $settings->receipt_footer;
        $this->discount_threshold_pesos = number_format($settings->discount_approval_threshold / 100, 2, '.', '');
        $this->session_timeout_minutes = $settings->session_timeout_minutes;
        $this->front_desk_can_view_attachments = $settings->front_desk_can_view_attachments;
        $this->privacy_notice_text = (string) $settings->privacy_notice_text;
    }

    public function save(CurrentClinic $clinic, AccessLogger $accessLog): void
    {
        $settings = $clinic->settings();
        $this->authorize('update', $settings);

        $validated = $this->validate([
            'clinic_name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'tin' => ['nullable', 'string', 'max:30'],
            'vat_registered' => ['boolean'],
            'vat_rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'receipt_footer' => ['nullable', 'string', 'max:1000'],
            'discount_threshold_pesos' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'session_timeout_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'front_desk_can_view_attachments' => ['boolean'],
            'privacy_notice_text' => ['required', 'string', 'max:5000'],
        ]);

        $settings->fill([
            'clinic_name' => $validated['clinic_name'],
            'address' => $validated['address'] ?: null,
            'contact_phone' => $validated['contact_phone'] ?: null,
            'tin' => $validated['tin'] ?: null,
            'vat_registered' => $validated['vat_registered'],
            'vat_rate' => $validated['vat_rate'],
            'receipt_footer' => $validated['receipt_footer'] ?: null,
            'discount_approval_threshold' => (int) round(((float) $validated['discount_threshold_pesos']) * 100),
            'session_timeout_minutes' => $validated['session_timeout_minutes'],
            'front_desk_can_view_attachments' => $validated['front_desk_can_view_attachments'],
            'privacy_notice_text' => $validated['privacy_notice_text'],
        ]);

        $changed = array_keys($settings->getDirty());
        $settings->save();

        $accessLog->log(AccessAction::UPDATE, $settings, details: ['fields' => $changed]);
        $clinic->forget();

        Flux::toast(variant: 'success', text: __('vet.settings.saved'));
    }
}; ?>

<section class="w-full max-w-3xl">
    <flux:heading size="xl" level="1">{{ __('vet.settings.title') }}</flux:heading>
    <flux:text class="mt-1 mb-8">{{ __('vet.settings.subtitle', ['branch' => $branch_name]) }}</flux:text>

    <form wire:submit="save" class="space-y-10">
        <flux:fieldset>
            <flux:legend>{{ __('vet.settings.clinic') }}</flux:legend>
            <div class="space-y-4">
                <flux:input wire:model="clinic_name" :label="__('vet.settings.clinic_name')" required />
                <flux:input wire:model="address" :label="__('vet.settings.address')" />
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="contact_phone" :label="__('vet.settings.contact_phone')" />
                    <flux:input wire:model="tin" :label="__('vet.settings.tin')" />
                </div>
            </div>
        </flux:fieldset>

        <flux:fieldset>
            <flux:legend>{{ __('vet.settings.billing') }}</flux:legend>
            <div class="space-y-4">
                <flux:switch wire:model.live="vat_registered" :label="__('vet.settings.vat_registered')" />
                @if ($vat_registered)
                    <flux:input wire:model="vat_rate" type="number" step="0.01" :label="__('vet.settings.vat_rate')" />
                @endif
                <flux:input wire:model="discount_threshold_pesos" type="number" step="0.01" :label="__('vet.settings.discount_threshold')" />
                <flux:textarea wire:model="receipt_footer" rows="2" :label="__('vet.settings.receipt_footer')" />
                <flux:switch disabled :label="__('vet.settings.bir_invoicing')" />
            </div>
        </flux:fieldset>

        <flux:fieldset>
            <flux:legend>{{ __('vet.settings.security') }}</flux:legend>
            <div class="space-y-4">
                <flux:input wire:model="session_timeout_minutes" type="number" min="5" max="1440" :label="__('vet.settings.session_timeout')" />
                <flux:switch wire:model="front_desk_can_view_attachments" :label="__('vet.settings.front_desk_attachments')" />
                <flux:textarea wire:model="privacy_notice_text" rows="5" :label="__('vet.settings.privacy_notice')" required />
            </div>
        </flux:fieldset>

        <flux:text variant="subtle">{{ __('vet.settings.sms_note') }}</flux:text>

        <flux:button type="submit" variant="primary" data-test="save-settings">{{ __('vet.common.save') }}</flux:button>
    </form>
</section>
