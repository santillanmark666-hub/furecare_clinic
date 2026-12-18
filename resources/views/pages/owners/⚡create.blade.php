<?php

use App\Enums\AccessAction;
use App\Enums\ConsentMethod;
use App\Livewire\Forms\OwnerForm;
use App\Livewire\Forms\PetForm;
use App\Models\Owner;
use App\Models\Pet;
use App\Services\AccessLogger;
use App\Services\Owners\RecordConsents;
use App\Services\Pets\PetPhotos;
use App\Support\CurrentClinic;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * Owner registration (SPEC 6.1): owner details, the privacy notice with both
 * consents (method and date recorded), and optionally the first pet.
 */
new #[Title('Register owner')] class extends Component {
    use WithFileUploads;

    public OwnerForm $ownerForm;

    public PetForm $petForm;

    public bool $addPet = true;

    public bool $consentDataProcessing = false;

    public bool $consentReminders = false;

    public string $consentMethod = 'PAPER_FORM';

    public string $consentDate = '';

    public function mount(): void
    {
        $this->authorize('create', Owner::class);
        $this->consentDate = now()->toDateString();
    }

    public function privacyNotice(): string
    {
        return app(CurrentClinic::class)->settingsOrNull()?->privacy_notice_text ?: __('vet.privacy.default_notice');
    }

    public function save(AccessLogger $accessLog, RecordConsents $recordConsents, PetPhotos $photos): void
    {
        $this->authorize('create', Owner::class);

        $this->validate([
            'consentDataProcessing' => ['accepted'],
            'consentReminders' => ['boolean'],
            'consentMethod' => ['required', Rule::in([ConsentMethod::PAPER_FORM->value, ConsentMethod::VERBAL->value])],
            'consentDate' => ['required', 'date', 'before_or_equal:today'],
        ], ['consentDataProcessing.accepted' => __('owners.consent.data_required')]);

        $ownerData = $this->ownerForm->payload();
        $petData = $this->addPet ? $this->petForm->payload() : null;

        $owner = DB::transaction(function () use ($ownerData, $petData, $accessLog, $recordConsents): Owner {
            $owner = Owner::query()->create($ownerData);
            $accessLog->log(AccessAction::CREATE, $owner);

            $recordConsents($owner, [
                'DATA_PROCESSING' => $this->consentDataProcessing,
                'REMINDERS' => $this->consentReminders,
            ], ConsentMethod::from($this->consentMethod), CarbonImmutable::parse($this->consentDate)->setTimeFrom(now()));

            if ($petData !== null) {
                $pet = Pet::query()->create($petData + ['owner_id' => $owner->id]);
                $accessLog->log(AccessAction::CREATE, $pet, ownerId: $owner->id);
            }

            return $owner;
        });

        if ($petData !== null && $this->petForm->photo !== null) {
            $photos->store($owner->pets()->firstOrFail(), $this->petForm->photo);
        }

        session()->flash('status', __('owners.profile.created', ['name' => $owner->full_name]));
        $this->redirectRoute('owners.show', $owner, navigate: true);
    }
}; ?>

<section class="w-full max-w-3xl">
    <x-back-link :href="route('owners.index')" :to="__('vet.nav.owners')" class="mb-3" />
    <flux:heading size="xl" level="1" class="mb-6">{{ __('owners.register_title') }}</flux:heading>

    <form wire:submit="save" class="space-y-8">
        <flux:fieldset>
            <flux:legend>{{ __('owners.title') }}</flux:legend>
            @include('partials.owners.owner-fields')
        </flux:fieldset>

        <flux:fieldset>
            <flux:legend>{{ __('owners.consent.section') }}</flux:legend>
            <flux:text class="mb-2 text-xs">{{ __('owners.consent.read_notice') }}</flux:text>
            <div class="mb-4 rounded-lg border border-zinc-200 bg-zinc-50 p-4 text-sm leading-relaxed dark:border-zinc-700 dark:bg-zinc-800" data-test="privacy-notice">
                {{ $this->privacyNotice() }}
            </div>
            <div class="space-y-3">
                <flux:checkbox wire:model="consentDataProcessing" :label="__('owners.consent.data_processing')" />
                <flux:error name="consentDataProcessing" />
                <flux:checkbox wire:model="consentReminders" :label="__('owners.consent.reminders')" />
                <flux:text class="text-xs">{{ __('owners.consent.no_reminders_warning') }}</flux:text>
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:select wire:model="consentMethod" :label="__('owners.consent.method')">
                        @foreach (['PAPER_FORM', 'VERBAL'] as $method)
                            <flux:select.option :value="$method">{{ __('owners.consent_methods.'.$method) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input type="date" wire:model="consentDate" :label="__('owners.consent.date')" :max="now()->toDateString()" />
                </div>
            </div>
        </flux:fieldset>

        <flux:fieldset>
            <flux:legend>{{ __('owners.pet.add') }}</flux:legend>
            <flux:switch wire:model.live="addPet" :label="__('owners.pet.add')" class="mb-4" />
            @if ($addPet)
                @include('partials.owners.pet-fields')
            @endif
        </flux:fieldset>

        <div class="flex justify-end gap-2">
            <flux:button :href="route('owners.index')" wire:navigate variant="ghost">{{ __('vet.common.cancel') }}</flux:button>
            <flux:button type="submit" variant="primary" data-test="save-owner" wire:loading.attr="disabled" wire:target="petForm.photo, save">{{ __('owners.register') }}</flux:button>
        </div>
    </form>
</section>
