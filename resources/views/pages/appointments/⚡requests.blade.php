<?php

use App\Enums\AccessAction;
use App\Enums\BookingRequestStatus;
use App\Enums\Role;
use App\Models\BookingRequest;
use App\Models\Owner;
use App\Models\User;
use App\Services\AccessLogger;
use App\Services\Appointments\BookingRequests;
use App\Services\Appointments\SlotTaken;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Online booking requests (SPEC 6.5): front desk confirms each one into an
 * appointment, linking or creating the owner and pet, or declines it.
 * Either way the owner gets an SMS.
 */
new #[Title('Booking requests')] class extends Component {
    public ?string $selectedId = null;

    /** 'new' creates a new owner from the request; otherwise an owner id. */
    public string $ownerChoice = 'new';

    /** 'new' adds the requested pet; otherwise a pet id. */
    public string $petChoice = 'new';

    public ?string $vetId = null;

    public string $formDate = '';

    public string $formTime = '09:00';

    public int $duration = 30;

    public bool $override = false;

    public ?string $overlapMessage = null;

    public string $declineReason = '';

    public function mount(): void
    {
        $this->authorize('appointments.confirm-online');
    }

    /** @return Collection<int, BookingRequest> */
    #[Computed]
    public function newRequests(): Collection
    {
        return BookingRequest::query()->where('status', BookingRequestStatus::NEW)->orderBy('created_at')->get();
    }

    /** @return Collection<int, BookingRequest> */
    #[Computed]
    public function handled(): Collection
    {
        return BookingRequest::query()
            ->with(['handledBy', 'appointment'])
            ->where('status', '!=', BookingRequestStatus::NEW)
            ->latest('handled_at')
            ->limit(15)
            ->get();
    }

    #[Computed]
    public function selected(): ?BookingRequest
    {
        return $this->selectedId ? BookingRequest::query()->find($this->selectedId) : null;
    }

    /** @return Collection<int, Owner> */
    #[Computed]
    public function matches(): Collection
    {
        return $this->selected ? app(BookingRequests::class)->matchingOwners($this->selected) : collect();
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function vets(): Collection
    {
        return User::query()->where('role', Role::VET)->where('active', true)->orderBy('name')->get();
    }

    public function select(string $id): void
    {
        $this->authorize('appointments.confirm-online');
        $request = BookingRequest::query()->findOrFail($id);

        $this->reset(['vetId', 'override', 'overlapMessage', 'declineReason']);
        $this->resetValidation();
        $this->selectedId = $request->id;
        $this->formDate = ($request->preferred_date && $request->preferred_date->isFuture() ? $request->preferred_date : today()->addDay())->toDateString();
        $this->formTime = preg_match('/^\d{2}:\d{2}$/', (string) $request->preferred_time) ? (string) $request->preferred_time : ($request->preferred_time === 'AFTERNOON' ? '14:00' : '09:00');
        $this->duration = 30;

        $first = $this->matches->first();
        $this->ownerChoice = $first?->id ?? 'new';
        $this->petChoice = $first?->pets->first(fn ($p) => mb_strtolower($p->name) === mb_strtolower($request->pet_name))->id ?? 'new';

        app(AccessLogger::class)->log(AccessAction::VIEW, $request);
    }

    public function updatedOwnerChoice(): void
    {
        $this->petChoice = 'new';
    }

    public function confirm(): void
    {
        $this->authorize('appointments.confirm-online');
        $request = $this->selected;
        abort_if($request === null, 404);

        $this->validate([
            'ownerChoice' => ['required', 'string'],
            'petChoice' => ['required', 'string'],
            'vetId' => ['nullable', 'exists:users,id'],
            'formDate' => ['required', 'date_format:Y-m-d'],
            'formTime' => ['required', 'date_format:H:i'],
            'duration' => ['required', 'integer', 'min:5', 'max:480'],
        ]);

        $ownerId = $this->ownerChoice === 'new' ? null : $this->ownerChoice;
        if ($ownerId !== null && ! $this->matches->contains('id', $ownerId)) {
            abort(403);
        }

        try {
            app(BookingRequests::class)->confirm(
                $request,
                CarbonImmutable::parse($this->formDate.' '.$this->formTime),
                $this->vetId,
                $this->duration,
                ownerId: $ownerId,
                petId: $ownerId !== null && $this->petChoice !== 'new' ? $this->petChoice : null,
                override: $this->override,
            );
        } catch (SlotTaken $e) {
            $this->overlapMessage = $e->getMessage();

            return;
        } catch (InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        Flux::toast(__('appointments.booking.confirmed'), variant: 'success');
        $this->selectedId = null;
        unset($this->newRequests, $this->handled);
    }

    public function decline(): void
    {
        $this->authorize('appointments.confirm-online');
        $request = $this->selected;
        abort_if($request === null, 404);
        $this->validate(['declineReason' => ['required', 'string', 'max:255']], attributes: ['declineReason' => __('appointments.booking.decline_reason')]);

        try {
            app(BookingRequests::class)->decline($request, $this->declineReason);
        } catch (InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        Flux::modal('decline-request')->close();
        Flux::toast(__('appointments.booking.declined'));
        $this->selectedId = null;
        unset($this->newRequests, $this->handled);
    }
}; ?>

<section class="w-full space-y-6">
    <x-back-link :href="route('calendar')" :to="__('vet.nav.calendar')" class="-mb-3" />
    <div class="flex items-center justify-between">
        <flux:heading size="xl">{{ __('appointments.requests') }}</flux:heading>
        <flux:button size="sm" icon="calendar-days" :href="route('calendar')" wire:navigate>{{ __('appointments.calendar') }}</flux:button>
    </div>

    <div class="grid items-start gap-6 lg:grid-cols-5">
        <div class="space-y-2 lg:col-span-2">
            <div class="flex h-7 items-center gap-2">
                <flux:heading>{{ __('appointments.booking.new_title') }}</flux:heading>
                <flux:badge size="sm" :color="$this->newRequests->isNotEmpty() ? 'amber' : 'zinc'">{{ $this->newRequests->count() }}</flux:badge>
            </div>
            @forelse ($this->newRequests as $r)
                <button type="button" wire:key="r-{{ $r->id }}" wire:click="select('{{ $r->id }}')"
                    class="block w-full rounded-xl border p-3 text-start {{ $selectedId === $r->id ? 'border-blue-500 bg-blue-50 dark:bg-blue-950/40' : 'border-zinc-200 bg-white hover:border-zinc-300 dark:border-zinc-700 dark:bg-zinc-900' }}">
                    <div class="flex justify-between gap-2">
                        <span class="font-medium">{{ $r->owner_name }}</span>
                        <span class="text-xs text-zinc-500">{{ $r->created_at?->diffForHumans() }}</span>
                    </div>
                    <flux:text size="sm">{{ $r->pet_name }}{{ $r->species ? ' ('.__('owners.species.'.$r->species->value).')' : '' }} · {{ PhoneNumber::display($r->mobile) }}</flux:text>
                    <flux:text size="sm">{{ __('appointments.booking.wants') }}: {{ $r->preferred_date?->format('D j M') ?? '—' }} {{ $r->preferred_time ? ($r->preferred_time === 'CALLBACK' ? __('appointments.booking.callback') : (__('appointments.booking.times')[$r->preferred_time] ?? $r->preferred_time)) : '' }}</flux:text>
                </button>
            @empty
                <div class="flex items-center gap-3 rounded-xl border border-zinc-200 bg-white p-4 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300">
                    <flux:icon.check-circle class="size-5 text-emerald-600" /> {{ __('appointments.booking.empty') }}
                </div>
            @endforelse
        </div>

        <div class="space-y-2 lg:col-span-3">
            <div class="flex h-7 items-center"><flux:heading>{{ __('appointments.booking.details') }}</flux:heading></div>
            @if (! $this->selected)
                <div class="flex items-center gap-3 rounded-xl border border-dashed border-zinc-300 p-4 text-sm text-zinc-500 dark:border-zinc-700">
                    <flux:icon.cursor-arrow-rays class="size-5" />
                    {{ $this->newRequests->isNotEmpty() ? __('appointments.booking.pick') : __('appointments.booking.nothing') }}
                </div>
            @endif
            @if ($this->selected)
                <div class="space-y-4 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                    <div>
                        <flux:heading size="lg">{{ $this->selected->owner_name }}</flux:heading>
                        <flux:text>{{ PhoneNumber::display($this->selected->mobile) }}{{ $this->selected->email ? ' · '.$this->selected->email : '' }}</flux:text>
                        @if ($this->selected->reason)
                            <flux:text class="mt-2">“{{ $this->selected->reason }}”</flux:text>
                        @endif
                        <div class="mt-2 flex gap-2">
                            <flux:badge size="sm" :color="$this->selected->consent_data ? 'green' : 'red'">{{ $this->selected->consent_data ? __('owners.consent.data_on') : __('owners.consent.data_missing') }}</flux:badge>
                            <flux:badge size="sm" :color="$this->selected->consent_reminders ? 'green' : 'zinc'">{{ $this->selected->consent_reminders ? __('owners.consent.reminders_on') : __('owners.consent.reminders_off') }}</flux:badge>
                        </div>
                    </div>

                    <flux:radio.group wire:model.live="ownerChoice" :label="__('appointments.fields.owner')">
                        @foreach ($this->matches as $owner)
                            <flux:radio :value="$owner->id" :label="$owner->full_name.' · '.$owner->mobileDisplay()" :description="$owner->pets->pluck('name')->implode(', ')" />
                        @endforeach
                        <flux:radio value="new" :label="__('appointments.booking.new_owner')" :disabled="! $this->selected->consent_data" />
                    </flux:radio.group>

                    @if ($ownerChoice !== 'new' && ($owner = $this->matches->firstWhere('id', $ownerChoice)))
                        <flux:radio.group wire:model="petChoice" :label="__('appointments.fields.pet')">
                            @foreach ($owner->pets as $pet)
                                <flux:radio :value="$pet->id" :label="$pet->name.' ('.$pet->speciesLabel().')'" :disabled="! $pet->isActive()" />
                            @endforeach
                            <flux:radio value="new" :label="__('appointments.booking.new_pet', ['name' => $this->selected->pet_name])" />
                        </flux:radio.group>
                    @endif

                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input type="date" wire:model="formDate" :label="__('appointments.fields.date')" />
                        <flux:input type="time" step="300" wire:model="formTime" :label="__('appointments.fields.time')" />
                        <flux:select wire:model="vetId" :label="__('appointments.fields.vet')">
                            <flux:select.option value="">{{ __('appointments.unassigned') }}</flux:select.option>
                            @foreach ($this->vets as $vet)
                                <flux:select.option :value="$vet->id">{{ $vet->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input type="number" min="5" max="480" step="5" wire:model="duration" :label="__('appointments.fields.duration')" />
                    </div>

                    @if ($overlapMessage)
                        <flux:callout variant="warning" icon="exclamation-triangle" :heading="$overlapMessage">
                            @can('appointments.override-overlap')
                                <flux:checkbox wire:model="override" :label="__('appointments.override')" class="mt-2" />
                            @endcan
                        </flux:callout>
                    @endif

                    <div class="flex justify-between">
                        <flux:modal.trigger name="decline-request">
                            <flux:button variant="danger">{{ __('appointments.booking.decline') }}</flux:button>
                        </flux:modal.trigger>
                        <flux:button variant="primary" wire:click="confirm">{{ __('appointments.booking.confirm') }}</flux:button>
                    </div>
                </div>
            @endif

        </div>
    </div>

    {{-- Handled recently: a full-width table so every column lines up --}}
    <div class="space-y-2">
        <flux:heading>{{ __('appointments.booking.handled') }}</flux:heading>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <table class="w-full text-sm" data-test="handled-table">
                <thead class="border-b border-zinc-200 bg-zinc-50 text-start text-xs font-medium uppercase tracking-wide text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800/50">
                    <tr>
                        <th class="px-4 py-2 text-start">{{ __('appointments.booking.col_owner') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('appointments.booking.col_appt') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('appointments.booking.col_status') }}</th>
                        <th class="px-4 py-2 text-start">{{ __('appointments.booking.col_by') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($this->handled as $r)
                        <tr wire:key="h-{{ $r->id }}">
                            <td class="px-4 py-2.5"><span class="font-medium text-zinc-900 dark:text-white">{{ $r->owner_name }}</span> <span class="text-zinc-500">· {{ $r->pet_name }}</span></td>
                            <td class="whitespace-nowrap px-4 py-2.5 tabular-nums text-zinc-700 dark:text-zinc-300">{{ $r->appointment?->starts_at->format('D j M, g:i A') ?? '—' }}</td>
                            <td class="px-4 py-2.5"><flux:badge size="sm" :color="$r->status === BookingRequestStatus::CONFIRMED ? 'green' : 'red'">{{ __('appointments.booking.status.'.$r->status->value) }}</flux:badge></td>
                            <td class="px-4 py-2.5 text-zinc-600 dark:text-zinc-400">{{ $r->handledBy?->name ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-4 py-4 text-center text-zinc-400">{{ __('appointments.booking.none_handled') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <flux:modal name="decline-request" class="w-full max-w-md">
        <form wire:submit="decline" class="space-y-4">
            <flux:heading size="lg">{{ __('appointments.booking.decline') }}</flux:heading>
            <flux:input wire:model="declineReason" :label="__('appointments.booking.decline_reason')" required />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('appointments.keep') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="danger">{{ __('appointments.booking.decline') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
