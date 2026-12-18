<?php

use App\Enums\AppointmentStatus;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Pet;
use App\Models\User;
use App\Services\Appointments\AppointmentScheduler;
use App\Services\Appointments\CheckIn;
use App\Services\Owners\OwnerSearch;
use App\Support\CurrentClinic;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Walk-in queue (SPEC 6.5): today's queue numbers per vet. Checking in an
 * expected appointment or adding a walk-in opens a visit for the vet.
 */
new #[Title('Walk-in queue')] class extends Component {
    public string $ownerName = '';

    /** Register step (owner not found): extra fields for the new client. */
    public bool $registering = false;

    /** Set when adding a new pet to a client who is already registered. */
    public ?string $registerOwnerId = null;

    public string $mobile = '';

    public string $petName = '';

    public string $species = 'DOG';

    /** Set when the front desk picks an existing client from the suggestions. */
    public ?string $petId = null;

    public ?string $vetId = null;

    public bool $consent = false;

    /** @return Collection<int, Appointment> */
    #[Computed]
    public function today(): Collection
    {
        return Appointment::query()
            ->with(['pet', 'owner', 'vet', 'serviceType', 'visit'])
            ->where('branch_id', app(CurrentClinic::class)->branch()->id)
            ->whereBetween('starts_at', [today()->startOfDay(), today()->endOfDay()])
            ->whereNotIn('status', [AppointmentStatus::CANCELLED])
            ->orderByRaw('queue_number is null, queue_number')
            ->orderBy('starts_at')
            ->get();
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function vets(): Collection
    {
        return User::query()->where('role', Role::VET)->where('active', true)->orderBy('name')->get();
    }

    /** @return Collection<int, Pet> */
    #[Computed]
    public function petResults(): Collection
    {
        if ($this->petId !== null) {
            return collect();
        }

        if (mb_strlen(trim($this->ownerName)) < 2) {
            return collect();
        }

        return app(OwnerSearch::class)->search($this->ownerName, 8)
            ->flatMap(fn ($owner) => $owner->pets->filter->isActive()->each(fn (Pet $p) => $p->setRelation('owner', $owner)))
            ->take(12)
            ->values();
    }

    #[Computed]
    public function registerOwner(): ?\App\Models\Owner
    {
        return $this->registerOwnerId ? \App\Models\Owner::query()->find($this->registerOwnerId) : null;
    }

    /** Opens the register step; with an owner id, only a new pet is added to that client. */
    public function startRegister(?string $ownerId = null): void
    {
        $this->authorize('create', $ownerId ? Pet::class : \App\Models\Owner::class);
        $this->registering = true;
        $this->registerOwnerId = $ownerId;
        $this->reset(['mobile', 'petName', 'consent']);
        $this->species = 'DOG';
        $this->resetValidation();
    }

    public function cancelRegister(): void
    {
        $this->reset(['registering', 'registerOwnerId']);
        $this->resetValidation();
    }

    public function register(): void
    {
        $owner = $this->registerOwner;
        $this->authorize('create', $owner ? Pet::class : \App\Models\Owner::class);

        $rules = [
            'petName' => ['required', 'string', 'max:255'],
            'species' => ['required', \Illuminate\Validation\Rule::enum(\App\Enums\Species::class)],
        ];
        if ($owner === null) {
            $rules += [
                'ownerName' => ['required', 'string', 'min:2', 'max:255'],
                'mobile' => ['nullable', 'string', 'max:30', function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && trim($value) !== '' && ! \App\Support\PhoneNumber::isValid($value)) {
                        $fail(__('owners.validation.mobile'));
                    }
                }],
                'consent' => ['accepted'],
            ];
        }
        $this->validate($rules, ['consent.accepted' => __('appointments.queue_page.consent_required')], [
            'ownerName' => __('appointments.queue_page.owner_name'),
            'petName' => __('appointments.queue_page.pet_name'),
            'mobile' => __('appointments.queue_page.mobile'),
        ]);

        $pet = app(CheckIn::class)->registerClient($this->ownerName, $this->mobile ?: null, $this->petName, \App\Enums\Species::from($this->species), $owner);

        $this->petId = $pet->id;
        $this->reset(['registering', 'registerOwnerId']);
        Flux::toast($owner ? __('appointments.queue_page.pet_added') : __('appointments.queue_page.registered'), variant: 'success');
    }
    #[Computed]
    public function selectedPet(): ?Pet
    {
        return $this->petId ? Pet::query()->with('owner')->find($this->petId) : null;
    }

    public function openWalkIn(): void
    {
        $this->authorize('appointments.view');
        $this->reset(['ownerName', 'petName', 'petId', 'consent', 'registering', 'registerOwnerId', 'mobile']);
        $this->vetId = auth()->user()->role === Role::VET ? auth()->id() : null;
        $this->resetValidation();
        Flux::modal('walk-in')->show();
    }

    public function addWalkIn(): void
    {
        abort_unless(auth()->user()->can('appointments.manage-all') || auth()->user()->can('appointments.manage-own'), 403);

        // The pet must be picked from the list, or registered first.
        $this->validate(['petId' => ['required', 'exists:pets,id'], 'vetId' => ['nullable', 'exists:users,id']],
            ['petId.required' => __('appointments.queue_page.pick_first')]);
        $pet = Pet::query()->findOrFail($this->petId);
        $this->authorize('view', $pet);
        $visit = app(CheckIn::class)->walkIn($pet, $this->vetId, null, null);
        $number = $visit->appointment?->queue_number;

        Flux::modal('walk-in')->close();
        Flux::toast(__('appointments.queue_page.added', ['number' => $number]), variant: 'success');
        unset($this->today);
    }

    public function checkIn(string $id): void
    {
        $appointment = Appointment::query()->findOrFail($id);
        $this->authorize('update', $appointment);

        try {
            app(CheckIn::class)->checkIn($appointment);
            Flux::toast(__('appointments.checked_in', ['number' => $appointment->refresh()->queue_number]), variant: 'success');
        } catch (InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');
        }
        unset($this->today);
    }

    public function advance(string $id, string $status): void
    {
        $appointment = Appointment::query()->findOrFail($id);
        $this->authorize('update', $appointment);

        try {
            app(AppointmentScheduler::class)->setStatus($appointment, AppointmentStatus::from($status));
        } catch (InvalidArgumentException|ValueError $e) {
            Flux::toast($e->getMessage(), variant: 'danger');
        }
        unset($this->today);
    }
}; ?>

@php
    // No waiting step: arrivals go straight into consultation (older CHECKED_IN rows are shown there too).
    $inConsult = $this->today->whereIn('status', [AppointmentStatus::CHECKED_IN, AppointmentStatus::IN_CONSULTATION]);
    $done = $this->today->where('status', AppointmentStatus::DONE);
    $expected = $this->today->filter(fn ($a) => in_array($a->status, AppointmentScheduler::OPEN, true));
@endphp

<section class="w-full space-y-6" wire:poll.30s>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <flux:heading size="xl">{{ __('appointments.queue_page.title') }}</flux:heading>
            <flux:text>{{ today()->format('l, j F Y') }}</flux:text>
        </div>
        <div class="flex gap-2">
            <flux:button size="sm" icon="calendar-days" :href="route('calendar')" wire:navigate>{{ __('appointments.calendar') }}</flux:button>
            @if (auth()->user()->can('appointments.manage-all') || auth()->user()->can('appointments.manage-own'))
                <flux:button size="sm" variant="primary" icon="plus" wire:click="openWalkIn">{{ __('appointments.queue_page.walk_in') }}</flux:button>
            @endif
        </div>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        @foreach ([
            ['label' => __('appointments.queue_page.in_consult'), 'items' => $inConsult, 'next' => 'DONE', 'action' => __('appointments.finish')],
            ['label' => __('appointments.queue_page.done_today'), 'items' => $done, 'next' => null, 'action' => null],
        ] as $lane)
            <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <flux:heading class="mb-3">{{ $lane['label'] }} <span class="text-zinc-400">({{ $lane['items']->count() }})</span></flux:heading>
                <div class="space-y-2">
                    @forelse ($lane['items'] as $a)
                        <div wire:key="q-{{ $a->id }}" class="flex items-center gap-3 rounded-lg border border-zinc-100 p-2 dark:border-zinc-800">
                            <div class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-violet-100 text-lg font-bold text-violet-900">{{ $a->queue_number }}</div>
                            <div class="min-w-0 flex-1">
                                <a href="{{ route('owners.show', $a->owner_id) }}" class="block truncate font-medium hover:underline" wire:navigate>{{ $a->pet->name ?? '—' }} <span class="text-sm font-normal text-zinc-500">· {{ $a->owner->full_name }}</span></a>
                                <flux:text size="sm" class="truncate">{{ $a->vet->name ?? __('appointments.unassigned') }} · {{ $a->serviceType->name ?? $a->notes ?? __('appointments.source.'.$a->source->value) }}</flux:text>
                            </div>
                            @php($visitId = $a->visit?->id)
                            @if ($visitId && auth()->user()->can('visits.view-reason'))
                                <flux:button size="xs" variant="ghost" icon="clipboard-document-list" :href="route('visits.show', $visitId)" wire:navigate>{{ __('appointments.queue_page.open_visit') }}</flux:button>
                            @endif
                            @if ($lane['next'] && auth()->user()->can('update', $a))
                                <flux:button size="xs" wire:click="advance('{{ $a->id }}', '{{ $lane['next'] }}')">{{ $lane['action'] }}</flux:button>
                            @endif
                        </div>
                    @empty
                        <flux:text size="sm" class="text-zinc-400">{{ $lane['next'] ? __('appointments.queue_page.empty') : __('appointments.queue_page.none_done') }}</flux:text>
                    @endforelse
                </div>
            </div>
        @endforeach
    </div>

    <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <flux:heading class="mb-3">{{ __('appointments.queue_page.expected') }}</flux:heading>
        <div class="divide-y divide-zinc-100 dark:divide-zinc-800">
            @forelse ($expected as $a)
                <div wire:key="e-{{ $a->id }}" class="flex items-center gap-3 py-2">
                    <span class="w-14 font-semibold">{{ $a->starts_at->format('H:i') }}</span>
                    <div class="min-w-0 flex-1">
                        <span class="font-medium">{{ $a->pet->name ?? '—' }}</span>
                        <span class="text-sm text-zinc-500">· {{ $a->owner->full_name }} · {{ $a->vet->name ?? __('appointments.unassigned') }}</span>
                    </div>
                    <flux:badge size="sm">{{ __('appointments.status.'.$a->status->value) }}</flux:badge>
                    @can('update', $a)
                        <flux:button size="xs" icon="arrow-right-end-on-rectangle" wire:click="checkIn('{{ $a->id }}')">{{ __('appointments.check_in') }}</flux:button>
                    @endcan
                </div>
            @empty
                <flux:text size="sm" class="text-zinc-400">{{ __('appointments.no_appointments') }}</flux:text>
            @endforelse
        </div>
    </div>

    <flux:modal name="walk-in" class="w-full max-w-lg">
        <form wire:submit="addWalkIn" class="space-y-4">
            <flux:heading size="lg">{{ __('appointments.queue_page.walk_in') }}</flux:heading>

            @if ($registering)
                {{-- Step 2: owner not found, register them (or add a new pet) first. --}}
                <flux:text>{{ $this->registerOwner ? __('appointments.queue_page.new_pet_intro', ['name' => $this->registerOwner->full_name]) : __('appointments.queue_page.register_intro') }}</flux:text>
                @unless ($this->registerOwner)
                    <flux:input wire:model="ownerName" :label="__('appointments.queue_page.owner_name')" autocomplete="off" required />
                    <flux:input wire:model="mobile" type="tel" :label="__('appointments.queue_page.mobile')" :description="__('appointments.queue_page.mobile_hint')" placeholder="09XX XXX XXXX" autocomplete="off" />
                @endunless
                <div class="grid gap-4 sm:grid-cols-2">
                    <flux:input wire:model="petName" :label="__('appointments.queue_page.pet_name')" autocomplete="off" required />
                    <flux:select wire:model="species" :label="__('appointments.queue_page.species')">
                        @foreach (\App\Enums\Species::cases() as $sp)
                            <flux:select.option :value="$sp->value">{{ __('owners.species.'.$sp->value) }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                @unless ($this->registerOwner)
                    <flux:checkbox wire:model="consent" :label="__('appointments.queue_page.consent')" />
                @endunless
                <div class="flex justify-between gap-2">
                    <flux:button variant="ghost" icon="arrow-left" wire:click="cancelRegister">{{ __('appointments.queue_page.back') }}</flux:button>
                    <flux:button variant="primary" icon="user-plus" wire:click="register">{{ $this->registerOwner ? __('appointments.queue_page.add_pet') : __('appointments.queue_page.register') }}</flux:button>
                </div>
            @elseif ($this->selectedPet)
                {{-- Step 3: client chosen, start the consultation. --}}
                <div class="flex items-center justify-between rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                    <div>
                        <div class="font-medium">{{ $this->selectedPet->name }} <span class="text-sm text-zinc-500">({{ $this->selectedPet->speciesLabel() }})</span></div>
                        <flux:text size="sm">{{ $this->selectedPet->owner->full_name }}</flux:text>
                    </div>
                    <flux:button size="xs" variant="ghost" wire:click="$set('petId', null)">{{ __('appointments.change_owner') }}</flux:button>
                </div>

                <flux:select wire:model="vetId" :label="__('appointments.fields.vet')">
                    <flux:select.option value="">{{ __('appointments.fields.any_vet') }}</flux:select.option>
                    @foreach ($this->vets as $vet)
                        <flux:select.option :value="$vet->id">{{ $vet->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <div class="flex justify-end">
                    <flux:button type="submit" variant="primary" icon="play">{{ __('appointments.queue_page.start_now') }}</flux:button>
                </div>
            @else
                {{-- Step 1: find the client. --}}
                <flux:text>{{ __('appointments.queue_page.walk_in_intro') }}</flux:text>
                <flux:input wire:model.live.debounce.300ms="ownerName" :label="__('appointments.queue_page.owner_name')" icon="magnifying-glass" autocomplete="off" autofocus />
                @error('petId') <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text> @enderror

                @if (mb_strlen(trim($ownerName)) >= 2)
                    @if ($this->petResults->isNotEmpty())
                        <div>
                            <flux:text size="sm" class="mb-1">{{ __('appointments.queue_page.existing') }}</flux:text>
                            <div class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                                @foreach ($this->petResults as $pet)
                                    <button type="button" wire:key="wp-{{ $pet->id }}" wire:click="$set('petId', '{{ $pet->id }}')" class="block w-full px-3 py-2 text-start text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                        <span class="font-medium">{{ $pet->name }}</span>
                                        <span class="text-zinc-500">· {{ $pet->speciesLabel() }} · {{ $pet->owner->full_name }}</span>
                                    </button>
                                @endforeach
                            </div>
                            <div class="mt-2 flex flex-wrap gap-2">
                                @foreach ($this->petResults->pluck('owner')->unique('id')->take(3) as $o)
                                    <flux:button size="xs" variant="ghost" icon="plus" wire:key="np-{{ $o->id }}" wire:click="startRegister('{{ $o->id }}')">{{ __('appointments.queue_page.new_pet_for', ['name' => $o->full_name]) }}</flux:button>
                                @endforeach
                            </div>
                        </div>
                    @else
                        <flux:callout icon="user-plus" color="amber">
                            <flux:callout.heading>{{ __('appointments.queue_page.not_found', ['name' => trim($ownerName)]) }}</flux:callout.heading>
                            <flux:callout.text>{{ __('appointments.queue_page.not_found_hint') }}</flux:callout.text>
                        </flux:callout>
                    @endif

                    @can('create', \App\Models\Owner::class)
                        <flux:button class="w-full" :variant="$this->petResults->isEmpty() ? 'primary' : 'outline'" icon="user-plus" wire:click="startRegister">{{ __('appointments.queue_page.register_new') }}</flux:button>
                    @endcan
                @endif
            @endif
        </form>
    </flux:modal>
</section>
