<?php

use App\Enums\AccessAction;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingRequestStatus;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\BranchHour;
use App\Models\Owner;
use App\Models\ServiceType;
use App\Models\User;
use App\Services\AccessLogger;
use App\Services\Appointments\AppointmentScheduler;
use App\Services\Appointments\CheckIn;
use App\Services\Appointments\SlotTaken;
use App\Services\Owners\OwnerSearch;
use App\Support\CurrentClinic;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Day and week calendar with a column per vet (SPEC 6.5). Drag to move, click an
 * empty slot to book, colour by status. Overlaps for the same vet are refused
 * unless an admin or the front desk ticks the override.
 */
new #[Title('Calendar')] class extends Component {
    public const PX_PER_MINUTE = 1.6;

    #[Url]
    public string $date = '';

    #[Url]
    public string $view = 'day';

    /** Form for a new or existing appointment. */
    public ?string $editingId = null;

    public string $ownerSearch = '';

    public ?string $ownerId = null;

    public ?string $petId = null;

    public ?string $vetId = null;

    public ?string $serviceTypeId = null;

    public string $formDate = '';

    public string $formTime = '';

    public int $duration = 30;

    public string $notes = '';

    public bool $override = false;

    public string $cancelReason = '';

    /** Set when a booking hits another appointment, so the admin can choose to override. */
    public ?string $overlapMessage = null;

    public function mount(): void
    {
        $this->date = $this->parseDate($this->date)->toDateString();
        $this->view = in_array($this->view, ['day', 'week'], true) ? $this->view : 'day';

        // Opened from the owner page: start a booking for that owner.
        if ($ownerId = request()->query('owner')) {
            $owner = Owner::query()->find($ownerId);
            if ($owner && auth()->user()->can('view', $owner)) {
                $this->newAppointment(null, null);
                $this->ownerId = $owner->id;
                $this->petId = request()->query('pet') && $owner->pets()->whereKey(request()->query('pet'))->exists()
                    ? (string) request()->query('pet')
                    : $owner->pets()->where('status', 'ACTIVE')->value('id');
            }
        }
    }

    #[Computed]
    public function day(): CarbonImmutable
    {
        return $this->parseDate($this->date);
    }

    /** @return Collection<int, User> */
    #[Computed]
    public function vets(): Collection
    {
        return User::query()->where('role', Role::VET)->where('active', true)->orderBy('name')->get();
    }

    /** @return Collection<int, ServiceType> */
    #[Computed]
    public function services(): Collection
    {
        return ServiceType::query()->where('active', true)->orderBy('name')->get();
    }

    /** @return array{0: int, 1: int} first and last minute of the day shown */
    #[Computed]
    public function hours(): array
    {
        $hour = BranchHour::query()
            ->where('branch_id', app(CurrentClinic::class)->branch()->id)
            ->where('day_of_week', $this->day->dayOfWeekIso)
            ->first();

        $open = $hour && ! $hour->closed && $hour->opens_at ? $this->minutes((string) $hour->opens_at) : 8 * 60;
        $close = $hour && ! $hour->closed && $hour->closes_at ? $this->minutes((string) $hour->closes_at) : 18 * 60;

        foreach ($this->appointments as $a) {
            $start = $a->starts_at->hour * 60 + $a->starts_at->minute;
            $open = min($open, intdiv($start, 60) * 60);
            $close = max($close, $start + $a->duration_minutes);
        }

        return [$open, (int) ceil($close / 60) * 60];
    }

    /** @return Collection<int, Appointment> */
    #[Computed]
    public function appointments(): Collection
    {
        [$from, $to] = $this->view === 'week'
            ? [$this->day->startOfWeek(), $this->day->endOfWeek()]
            : [$this->day->startOfDay(), $this->day->endOfDay()];

        return Appointment::query()
            ->with(['pet', 'owner', 'vet', 'serviceType'])
            ->where('branch_id', app(CurrentClinic::class)->branch()->id)
            ->whereBetween('starts_at', [$from, $to])
            ->where('status', '!=', AppointmentStatus::CANCELLED)
            ->orderBy('starts_at')
            ->get();
    }

    #[Computed]
    public function newRequests(): int
    {
        return BookingRequest::query()->where('status', BookingRequestStatus::NEW)->count();
    }

    /** @return Collection<int, Owner> */
    #[Computed]
    public function ownerResults(): Collection
    {
        if ($this->ownerId !== null) {
            return collect();
        }

        return app(OwnerSearch::class)->search($this->ownerSearch, 8);
    }

    #[Computed]
    public function selectedOwner(): ?Owner
    {
        return $this->ownerId ? Owner::query()->with('pets')->find($this->ownerId) : null;
    }

    #[Computed]
    public function editing(): ?Appointment
    {
        return $this->editingId ? Appointment::query()->with(['pet', 'owner', 'vet', 'serviceType'])->find($this->editingId) : null;
    }

    /**
     * The "Go to date" picker is bound to the day on screen itself, so it always shows that day and there is
     * no second, stale date that could pull the calendar back. A cleared or bad value falls back to today.
     */
    public function updatedDate(mixed $value): void
    {
        $this->date = $this->parseDate((string) $value)->toDateString();
    }

    /**
     * Always draw the page from the date as it is now. Methods such as go() read $this->day before changing the
     * date, and Livewire keeps that value for the rest of the request; without this the page showed the old day.
     */
    public function rendering(): void
    {
        unset($this->day, $this->appointments, $this->hours);
    }

    public function go(string $direction): void
    {
        $step = $this->view === 'week' ? 7 : 1;
        $this->date = match ($direction) {
            'prev' => $this->day->subDays($step)->toDateString(),
            'next' => $this->day->addDays($step)->toDateString(),
            default => today()->toDateString(),
        };
    }

    public function newAppointment(?string $vetId, ?int $minute, ?string $date = null): void
    {
        $this->authorize('appointments.view');
        abort_unless(auth()->user()->can('appointments.manage-all') || auth()->user()->can('appointments.manage-own'), 403);

        $this->resetForm();
        $this->vetId = $vetId ?: (auth()->user()->role === Role::VET ? auth()->id() : null);
        $this->formDate = $date ?? $this->day->toDateString();
        $this->formTime = $minute !== null
            ? sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60)
            : now()->addHour()->startOfHour()->format('H:i');

        Flux::modal('appointment-form')->show();
    }

    public function open(string $id): void
    {
        $appointment = Appointment::query()->findOrFail($id);
        $this->authorize('view', $appointment);

        $this->resetForm();
        $this->editingId = $appointment->id;
        $this->ownerId = $appointment->owner_id;
        $this->petId = $appointment->pet_id;
        $this->vetId = $appointment->vet_id;
        $this->serviceTypeId = $appointment->service_type_id;
        $this->formDate = $appointment->starts_at->toDateString();
        $this->formTime = $appointment->starts_at->format('H:i');
        $this->duration = $appointment->duration_minutes;
        $this->notes = (string) $appointment->notes;

        app(AccessLogger::class)->log(AccessAction::VIEW, $appointment, ownerId: $appointment->owner_id);
        Flux::modal('appointment-form')->show();
    }

    public function pickOwner(string $id): void
    {
        $owner = Owner::query()->findOrFail($id);
        $this->ownerId = $owner->id;
        $this->petId = $owner->pets()->where('status', 'ACTIVE')->value('id');
        $this->ownerSearch = '';
    }

    public function clearOwner(): void
    {
        $this->ownerId = null;
        $this->petId = null;
    }

    public function updatedServiceTypeId(?string $value): void
    {
        if ($value && ($service = ServiceType::query()->find($value)) && $service->default_duration_minutes) {
            $this->duration = (int) $service->default_duration_minutes;
        }
    }

    public function save(): void
    {
        $this->validate([
            'ownerId' => ['required', 'exists:owners,id'],
            'petId' => ['nullable', 'exists:pets,id'],
            'vetId' => ['nullable', 'exists:users,id'],
            'serviceTypeId' => ['nullable', 'exists:service_types,id'],
            'formDate' => ['required', 'date_format:Y-m-d'],
            'formTime' => ['required', 'date_format:H:i'],
            'duration' => ['required', 'integer', 'min:5', 'max:480'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], attributes: [
            'ownerId' => __('appointments.fields.owner'),
            'formDate' => __('appointments.fields.date'),
            'formTime' => __('appointments.fields.time'),
        ]);

        $user = auth()->user();
        if ($user->role === Role::VET && ! $user->can('appointments.manage-all') && $this->vetId !== null && $this->vetId !== $user->id) {
            $this->addError('vetId', __('appointments.own_only'));

            return;
        }

        $startsAt = CarbonImmutable::parse($this->formDate.' '.$this->formTime);
        $scheduler = app(AppointmentScheduler::class);

        try {
            if ($this->editing) {
                $this->authorize('update', $this->editing);
                $this->editing->forceFill([
                    'pet_id' => $this->petId,
                    'service_type_id' => $this->serviceTypeId,
                    'duration_minutes' => $this->duration,
                    'notes' => $this->notes ?: null,
                ])->save();
                if (! $this->editing->starts_at->equalTo($startsAt) || $this->editing->vet_id !== $this->vetId) {
                    $scheduler->move($this->editing, $startsAt, $this->vetId, $this->override);
                }
                Flux::toast(__('appointments.updated'), variant: 'success');
            } else {
                $scheduler->book([
                    'owner_id' => (string) $this->ownerId,
                    'pet_id' => $this->petId,
                    'vet_id' => $this->vetId,
                    'service_type_id' => $this->serviceTypeId,
                    'starts_at' => $startsAt,
                    'duration_minutes' => $this->duration,
                    'source' => AppointmentSource::PHONE,
                    'notes' => $this->notes ?: null,
                ], $this->override);
                Flux::toast(__('appointments.booked'), variant: 'success');
            }
        } catch (SlotTaken $e) {
            $this->overlapMessage = $e->getMessage();

            return;
        } catch (InvalidArgumentException $e) {
            $this->addError('formTime', $e->getMessage());

            return;
        }

        $this->date = $startsAt->toDateString();
        Flux::modal('appointment-form')->close();
        $this->resetForm();
        unset($this->appointments);
    }

    /** Called by drag and drop in the day view: $minute is minutes after midnight. */
    public function moveTo(string $id, ?string $vetId, int $minute): void
    {
        $this->moveAppointment($id, $this->day->startOfDay()->addMinutes(intdiv($minute, 15) * 15), $vetId ?: null, keepVet: false);
    }

    /** Called by drag and drop in the week view: keeps the time and the vet. */
    public function moveToDay(string $id, string $date): void
    {
        $appointment = Appointment::query()->findOrFail($id);
        $target = $this->parseDate($date)->setTime($appointment->starts_at->hour, $appointment->starts_at->minute);
        $this->moveAppointment($id, $target, $appointment->vet_id, keepVet: true);
    }

    public function setStatus(string $status): void
    {
        $appointment = $this->editing;
        abort_if($appointment === null, 404);
        $this->authorize('update', $appointment);

        try {
            if ($status === 'CHECKED_IN') {
                app(CheckIn::class)->checkIn($appointment);
                Flux::toast(__('appointments.checked_in', ['number' => $appointment->refresh()->queue_number]), variant: 'success');
            } else {
                app(AppointmentScheduler::class)->setStatus($appointment, AppointmentStatus::from($status));
                Flux::toast(__('appointments.updated'), variant: 'success');
            }
        } catch (InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        Flux::modal('appointment-form')->close();
        $this->resetForm();
        unset($this->appointments);
    }

    public function cancel(): void
    {
        $appointment = $this->editing;
        abort_if($appointment === null, 404);
        $this->authorize('update', $appointment);
        $this->validate(['cancelReason' => ['required', 'string', 'max:255']], attributes: ['cancelReason' => __('appointments.cancel_reason')]);

        try {
            app(AppointmentScheduler::class)->cancel($appointment, $this->cancelReason);
        } catch (InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');

            return;
        }

        Flux::modal('cancel-appointment')->close();
        Flux::modal('appointment-form')->close();
        Flux::toast(__('appointments.cancelled'));
        $this->resetForm();
        unset($this->appointments);
    }

    public function statusColor(AppointmentStatus $status): string
    {
        return match ($status) {
            AppointmentStatus::REQUESTED => 'border-amber-400 bg-amber-50 text-amber-900',
            AppointmentStatus::BOOKED => 'border-sky-400 bg-sky-50 text-sky-900',
            AppointmentStatus::CONFIRMED => 'border-blue-500 bg-blue-100 text-blue-950',
            AppointmentStatus::CHECKED_IN => 'border-fuchsia-500 bg-fuchsia-100 text-fuchsia-950',
            AppointmentStatus::IN_CONSULTATION => 'border-fuchsia-500 bg-fuchsia-100 text-fuchsia-950',
            AppointmentStatus::DONE => 'border-emerald-500 bg-emerald-50 text-emerald-900',
            AppointmentStatus::NO_SHOW => 'border-red-500 bg-red-50 text-red-900',
            AppointmentStatus::CANCELLED => 'border-zinc-300 bg-zinc-50 text-zinc-500 line-through',
        };
    }

    /**
     * Side-by-side lanes for overlapping appointments in one column (walk-ins and admin
     * overrides can overlap), so no card hides another.
     *
     * @param  Collection<int, Appointment>  $items
     * @return array<string, array{lane: int, lanes: int}>
     */
    public function lanes(Collection $items): array
    {
        $layout = [];
        $cluster = [];
        $clusterEnd = null;
        $laneEnds = [];

        $close = function () use (&$layout, &$cluster, &$laneEnds): void {
            foreach ($cluster as $id) {
                $layout[$id]['lanes'] = max(count($laneEnds), 1);
            }
            $cluster = [];
            $laneEnds = [];
        };

        foreach ($items->sortBy('starts_at') as $a) {
            $start = $a->starts_at;
            $end = $start->addMinutes(max($a->duration_minutes, 15));
            if ($clusterEnd !== null && $start->gte($clusterEnd)) {
                $close();
                $clusterEnd = null;
            }
            $lane = 0;
            while (isset($laneEnds[$lane]) && $laneEnds[$lane]->gt($start)) {
                $lane++;
            }
            $laneEnds[$lane] = $end;
            $layout[$a->id] = ['lane' => $lane, 'lanes' => 1];
            $cluster[] = $a->id;
            $clusterEnd = $clusterEnd === null || $end->gt($clusterEnd) ? $end : $clusterEnd;
        }
        $close();

        return $layout;
    }

    private function moveAppointment(string $id, CarbonImmutable $startsAt, ?string $vetId, bool $keepVet): void
    {
        $appointment = Appointment::query()->findOrFail($id);
        $this->authorize('update', $appointment);

        $user = auth()->user();
        if (! $keepVet && ! $user->can('appointments.manage-all') && $vetId !== $user->id) {
            Flux::toast(__('appointments.own_only'), variant: 'danger');

            return;
        }

        try {
            app(AppointmentScheduler::class)->move($appointment, $startsAt, $vetId);
            Flux::toast(__('appointments.moved'), variant: 'success');
        } catch (SlotTaken|InvalidArgumentException $e) {
            Flux::toast($e->getMessage(), variant: 'danger');
        }

        unset($this->appointments);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'ownerSearch', 'ownerId', 'petId', 'vetId', 'serviceTypeId', 'formDate', 'formTime', 'notes', 'override', 'cancelReason', 'overlapMessage']);
        $this->duration = 30;
        $this->resetValidation();
    }

    private function parseDate(string $value): CarbonImmutable
    {
        try {
            return $value !== '' ? CarbonImmutable::createFromFormat('Y-m-d', $value)->startOfDay() : today()->toImmutable();
        } catch (Throwable) {
            return today()->toImmutable();
        }
    }

    private function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time) + [0, 0]);

        return $h * 60 + $m;
    }
}; ?>

@php
    [$dayStart, $dayEnd] = $this->hours;
    $px = self::PX_PER_MINUTE;
    $columns = $this->vets->map(fn ($v) => ['id' => $v->id, 'name' => $v->name])->push(['id' => '', 'name' => __('appointments.unassigned')]);
    $canBook = auth()->user()->can('appointments.manage-all') || auth()->user()->can('appointments.manage-own');
@endphp

<section class="w-full space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">{{ __('appointments.calendar') }}</flux:heading>
        <div class="flex flex-wrap items-center gap-2">
            @can('appointments.confirm-online')
                <flux:button size="sm" icon="inbox-arrow-down" :href="route('appointments.requests')" wire:navigate>
                    {{ __('appointments.requests') }}
                    @if ($this->newRequests > 0)
                        <flux:badge size="sm" color="amber" class="ms-1">{{ $this->newRequests }}</flux:badge>
                    @endif
                </flux:button>
            @endcan
            <flux:button size="sm" icon="queue-list" :href="route('appointments.queue')" wire:navigate>{{ __('appointments.queue') }}</flux:button>
            @if ($canBook)
                <flux:button size="sm" variant="primary" icon="plus" wire:click="newAppointment(null, null)">{{ __('appointments.new') }}</flux:button>
            @endif
        </div>
    </div>

    {{-- Date bar: where you are, how to move, and which view --}}
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white px-4 py-3 dark:border-zinc-700 dark:bg-zinc-900" data-test="calendar-bar">
        @php($isCurrent = $view === 'day' ? $this->day->isToday() : $this->day->isCurrentWeek())
        @php($diff = $view === 'week' ? intdiv((int) today()->startOfWeek()->diffInDays($this->day->startOfWeek(), false), 7) : (int) today()->diffInDays($this->day, false))
        <div class="flex flex-wrap items-center gap-3">
            {{-- Arrows sit on both sides of the date they change --}}
            <div class="flex items-center gap-1">
                <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="go('prev')" :aria-label="$view === 'week' ? __('appointments.prev_week') : __('appointments.prev_day')" :tooltip="$view === 'week' ? __('appointments.prev_week') : __('appointments.prev_day')" />
                <div class="min-w-56 px-1 text-center">
                    <div class="text-lg font-semibold leading-tight text-zinc-900 dark:text-white" data-test="calendar-date">
                        @if ($view === 'week')
                            {{ $this->day->startOfWeek()->format('j M') }} – {{ $this->day->endOfWeek()->format('j M Y') }}
                        @else
                            {{ $this->day->format('l, j F Y') }}
                        @endif
                    </div>
                    <div class="text-sm text-zinc-500">
                        @if ($isCurrent)
                            <span class="font-medium text-blue-600">{{ $view === 'week' ? __('appointments.this_week') : __('appointments.today') }}</span>
                        @elseif ($view === 'week')
                            {{ $diff > 0 ? trans_choice('appointments.weeks_ahead', $diff, ['n' => $diff]) : trans_choice('appointments.weeks_ago', abs($diff), ['n' => abs($diff)]) }}
                        @else
                            {{ $diff === 1 ? __('appointments.tomorrow') : ($diff === -1 ? __('appointments.yesterday') : ($diff > 0 ? __('appointments.days_ahead', ['n' => $diff]) : __('appointments.days_ago', ['n' => abs($diff)]))) }}
                        @endif
                        · {{ trans_choice('appointments.count', $this->appointments->count()) }}
                    </div>
                </div>
                <flux:button size="sm" variant="ghost" icon="chevron-right" wire:click="go('next')" :aria-label="$view === 'week' ? __('appointments.next_week') : __('appointments.next_day')" :tooltip="$view === 'week' ? __('appointments.next_week') : __('appointments.next_day')" />
            </div>
            @unless ($isCurrent)
                <flux:button size="sm" icon="arrow-uturn-left" wire:click="go('today')" data-test="back-to-today">{{ $view === 'week' ? __('appointments.back_this_week') : __('appointments.back_today') }}</flux:button>
            @endunless
        </div>
        <div class="flex flex-wrap items-end gap-2">
            <flux:input type="date" size="sm" wire:model.live.blur="date" :aria-label="__('appointments.go_to_date')" :placeholder="__('appointments.go_to_date')" class="w-40" />
            <flux:radio.group wire:model.live="view" variant="segmented" size="sm">
                <flux:radio value="day" :label="__('appointments.day')" />
                <flux:radio value="week" :label="__('appointments.week')" />
            </flux:radio.group>
        </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-2">
        <flux:text size="sm" class="flex items-center gap-1.5 text-zinc-500">
            <flux:icon.information-circle variant="micro" />
            {{ $view === 'week' ? __('appointments.week_hint') : ($canBook ? __('appointments.day_hint') : __('appointments.day_hint_view')) }}
        </flux:text>
        <div class="flex flex-wrap items-center gap-1.5 text-xs" data-test="calendar-legend">
            <span class="text-zinc-500">{{ __('appointments.legend') }}</span>
            @foreach (collect(AppointmentStatus::cases())->reject(fn ($st) => $st === AppointmentStatus::CANCELLED)->unique(fn ($st) => __('appointments.status.'.$st->value)) as $status)
                <span class="rounded border-s-4 px-2 py-0.5 {{ $this->statusColor($status) }}">{{ __('appointments.status.'.$status->value) }}</span>
            @endforeach
        </div>
    </div>

    @if ($view === 'day')
        @if ($this->appointments->isEmpty())
            <flux:callout icon="calendar" color="zinc" :heading="__('appointments.empty_day')">
                @if ($canBook)<flux:callout.text>{{ __('appointments.empty_day_hint') }}</flux:callout.text>@endif
            </flux:callout>
        @endif
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <div class="grid min-w-max" style="grid-template-columns: 4rem repeat({{ $columns->count() }}, minmax(11rem, 1fr));">
                <div class="sticky top-0 border-b border-zinc-200 dark:border-zinc-700"></div>
                @foreach ($columns as $column)
                    <div class="border-b border-s border-zinc-200 px-2 py-2 text-sm font-medium dark:border-zinc-700">{{ $column['name'] }}</div>
                @endforeach

                {{-- Time labels --}}
                <div class="relative" style="height: {{ ($dayEnd - $dayStart) * $px }}px">
                    @for ($m = $dayStart; $m < $dayEnd; $m += 60)
                        <div class="absolute end-2 -translate-y-2 text-xs text-zinc-500" style="top: {{ ($m - $dayStart) * $px }}px">{{ \Carbon\CarbonImmutable::today()->setTime(intdiv($m, 60), 0)->format('g A') }}</div>
                    @endfor
                </div>

                @foreach ($columns as $column)
                    <div
                        class="relative border-s border-zinc-200 dark:border-zinc-700"
                        style="height: {{ ($dayEnd - $dayStart) * $px }}px; background-image: repeating-linear-gradient(to bottom, transparent 0, transparent {{ 30 * $px - 1 }}px, rgb(228 228 231 / .7) {{ 30 * $px - 1 }}px, rgb(228 228 231 / .7) {{ 30 * $px }}px);"
                        x-data
                        x-on:dragover.prevent
                        x-on:drop.prevent="
                            const id = $event.dataTransfer.getData('text/appointment');
                            if (!id) return;
                            const offset = $event.clientY - $el.getBoundingClientRect().top - Number($event.dataTransfer.getData('text/grab') || 0);
                            $wire.moveTo(id, @js($column['id']), {{ $dayStart }} + Math.max(0, Math.round(offset / {{ $px }} / 15) * 15));
                        "
                        @if ($canBook)
                            x-on:click.self="$wire.newAppointment(@js($column['id']), {{ $dayStart }} + Math.floor(($event.offsetY) / {{ $px }} / 15) * 15)"
                        @endif
                    >
                        @if ($this->day->isToday() && now()->hour * 60 + now()->minute >= $dayStart && now()->hour * 60 + now()->minute < $dayEnd)
                            <div class="pointer-events-none absolute inset-x-0 z-10 border-t-2 border-red-500" style="top: {{ (now()->hour * 60 + now()->minute - $dayStart) * $px }}px" data-test="now-line"></div>
                        @endif
                        @php($inColumn = $this->appointments->filter(fn ($a) => (string) $a->vet_id === $column['id']))
                        @php($lanes = $this->lanes($inColumn))
                        @foreach ($inColumn as $a)
                            @php($top = ($a->starts_at->hour * 60 + $a->starts_at->minute - $dayStart) * $px)
                            @php($w = 100 / $lanes[$a->id]['lanes'])
                            <button
                                type="button"
                                wire:key="appt-{{ $a->id }}"
                                wire:click="open('{{ $a->id }}')"
                                @can('update', $a)
                                    draggable="true"
                                    x-on:dragstart="$event.dataTransfer.setData('text/appointment', '{{ $a->id }}'); $event.dataTransfer.setData('text/grab', $event.offsetY)"
                                @endcan
                                class="absolute overflow-hidden rounded-md border-s-4 px-2 py-1 text-start text-xs shadow-sm {{ $this->statusColor($a->status) }}"
                                style="top: {{ $top }}px; left: calc({{ $w * $lanes[$a->id]['lane'] }}% + 2px); width: calc({{ $w }}% - 4px); height: {{ max($a->duration_minutes * $px - 2, 22) }}px"
                            >
                                <span class="font-semibold">{{ $a->starts_at->format('g:i') }}</span>
                                {{ $a->pet->name ?? '—' }}
                                <span class="text-[11px] opacity-75">· {{ $a->owner->full_name }}</span>
                                @if ($a->queue_number)
                                    <span class="float-end font-semibold">#{{ $a->queue_number }}</span>
                                @endif
                                <span class="block truncate opacity-75">{{ $a->serviceType->name ?? $a->notes }} · {{ __('appointments.status.'.$a->status->value) }}</span>
                            </button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        </div>
    @else
        <div class="grid grid-cols-1 gap-2 md:grid-cols-7">
            @for ($i = 0; $i < 7; $i++)
                @php($d = $this->day->startOfWeek()->addDays($i))
                <div
                    wire:key="week-{{ $d->toDateString() }}"
                    class="flex min-h-56 flex-col rounded-xl border p-2 {{ $d->isToday() ? 'border-blue-400 bg-blue-50/50 ring-1 ring-blue-400 dark:bg-blue-950/30' : ($d->lt(today()) ? 'border-zinc-200 bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-900/50' : 'border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900') }}"
                    x-data
                    x-on:dragover.prevent
                    x-on:drop.prevent="const id = $event.dataTransfer.getData('text/appointment'); if (id) $wire.moveToDay(id, '{{ $d->toDateString() }}')"
                >
                    @php($dayItems = $this->appointments->filter(fn ($a) => $a->starts_at->isSameDay($d)))
                    <div class="mb-2 flex items-start justify-between gap-1">
                        <button type="button" class="group text-start" wire:click="$set('date', '{{ $d->toDateString() }}'); $set('view', 'day')" title="{{ __('appointments.open_day') }}">
                            <span class="block text-xs font-medium uppercase tracking-wide {{ $d->isToday() ? 'text-blue-600' : 'text-zinc-500' }}">{{ $d->format('D') }}@if ($d->isToday()) · {{ __('appointments.today') }}@endif</span>
                            <span class="block text-xl font-semibold leading-tight group-hover:underline {{ $d->lt(today()) ? 'text-zinc-400' : 'text-zinc-900 dark:text-white' }}">{{ $d->format('j') }} <span class="text-sm font-normal text-zinc-500">{{ $d->format('M') }}</span></span>
                            <span class="block text-xs text-zinc-500">{{ trans_choice('appointments.count', $dayItems->count()) }}</span>
                        </button>
                        @if ($canBook)
                            <flux:button size="xs" variant="ghost" icon="plus" wire:click="newAppointment(null, null, '{{ $d->toDateString() }}')" :aria-label="__('appointments.new')" />
                        @endif
                    </div>
                    <div class="flex flex-1 flex-col gap-1">
                        @forelse ($dayItems->take(8) as $a)
                            <button
                                type="button"
                                wire:key="w-appt-{{ $a->id }}"
                                wire:click="open('{{ $a->id }}')"
                                @can('update', $a)
                                    draggable="true"
                                    x-on:dragstart="$event.dataTransfer.setData('text/appointment', '{{ $a->id }}')"
                                @endcan
                                class="block w-full rounded-md border-s-4 px-2 py-1 text-start text-xs {{ $this->statusColor($a->status) }}"
                            >
                                <span class="font-semibold">{{ $a->starts_at->format('g:i A') }}</span> {{ $a->pet->name ?? '—' }}
                                <span class="block truncate opacity-75">{{ $a->owner->full_name ?? '' }}</span>
                                <span class="block truncate opacity-75">{{ $a->vet->name ?? __('appointments.unassigned') }}</span>
                            </button>
                        @empty
                            @if ($canBook && ! $d->lt(today()))
                                <button type="button" wire:click="newAppointment(null, null, '{{ $d->toDateString() }}')" class="flex flex-1 flex-col items-center justify-center gap-1 rounded-lg border border-dashed border-zinc-300 text-sm text-zinc-400 hover:border-zinc-400 hover:bg-zinc-50 hover:text-zinc-700 dark:border-zinc-700 dark:hover:bg-zinc-800">
                                    <flux:icon.plus variant="mini" />{{ __('appointments.book_here') }}
                                </button>
                            @endif
                        @endforelse
                        @if ($dayItems->count() > 8)
                            <button type="button" class="rounded-md px-2 py-1 text-start text-xs font-medium text-blue-700 hover:bg-blue-50 dark:text-blue-300 dark:hover:bg-blue-950" wire:click="$set('date', '{{ $d->toDateString() }}'); $set('view', 'day')">{{ __('appointments.more', ['count' => $dayItems->count() - 8]) }}</button>
                        @endif
                    </div>
                </div>
            @endfor
        </div>
    @endif

    {{-- New / edit appointment --}}
    <flux:modal name="appointment-form" class="w-full max-w-xl" x-on:close="$wire.call('$refresh')">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ $this->editing ? __('appointments.edit') : __('appointments.new') }}</flux:heading>

            @if ($this->editing)
                <div class="flex flex-wrap items-center gap-2">
                    <flux:badge>{{ __('appointments.status.'.$this->editing->status->value) }}</flux:badge>
                    <flux:badge color="zinc">{{ __('appointments.source.'.$this->editing->source->value) }}</flux:badge>
                    @if ($this->editing->queue_number)
                        <flux:badge color="violet">#{{ $this->editing->queue_number }}</flux:badge>
                    @endif
                    @if ($this->editing->cancel_reason)
                        <flux:text size="sm">{{ $this->editing->cancel_reason }}</flux:text>
                    @endif
                </div>
            @endif

            @if ($this->selectedOwner)
                <div class="flex items-center justify-between rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                    <div>
                        <a href="{{ route('owners.show', $this->selectedOwner) }}" class="font-medium hover:underline" wire:navigate>{{ $this->selectedOwner->full_name }}</a>
                        <flux:text size="sm">{{ $this->selectedOwner->mobileDisplay() }}</flux:text>
                    </div>
                    @unless ($this->editing)
                        <flux:button size="xs" variant="ghost" wire:click="clearOwner">{{ __('appointments.change_owner') }}</flux:button>
                    @endunless
                </div>
                <flux:select wire:model="petId" :label="__('appointments.fields.pet')">
                    <flux:select.option value="">—</flux:select.option>
                    @foreach ($this->selectedOwner->pets as $pet)
                        <flux:select.option :value="$pet->id" :disabled="! $pet->isActive()">{{ $pet->name }} ({{ $pet->speciesLabel() }})</flux:select.option>
                    @endforeach
                </flux:select>
            @else
                <flux:input wire:model.live.debounce.300ms="ownerSearch" :label="__('appointments.fields.owner_search')" icon="magnifying-glass" autocomplete="off" />
                @error('ownerId') <flux:text size="sm" class="text-red-600">{{ $message }}</flux:text> @enderror
                @if ($this->ownerResults->isNotEmpty())
                    <div class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-800 dark:border-zinc-700">
                        @foreach ($this->ownerResults as $owner)
                            <button type="button" wire:key="pick-{{ $owner->id }}" wire:click="pickOwner('{{ $owner->id }}')" class="block w-full px-3 py-2 text-start text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                <span class="font-medium">{{ $owner->full_name }}</span>
                                <span class="text-zinc-500">· {{ $owner->pets->pluck('name')->implode(', ') }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="vetId" :label="__('appointments.fields.vet')">
                    <flux:select.option value="">{{ __('appointments.unassigned') }}</flux:select.option>
                    @foreach ($this->vets as $vet)
                        <flux:select.option :value="$vet->id">{{ $vet->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <div>
                    <x-search-select model="serviceTypeId" live :label="__('appointments.fields.service')" :none="__('vet.search_select.no_choice')"
                        :options="$this->services->mapWithKeys(fn ($service) => [$service->id => $service->name])->all()" />
                    @can('settings.manage')
                        <a href="{{ route('admin.services') }}" target="_blank" class="mt-1 inline-flex items-center gap-1 text-xs text-zinc-500 hover:text-zinc-900 hover:underline dark:hover:text-white">
                            <flux:icon.plus variant="micro" />{{ __('services.manage') }}
                        </a>
                    @endcan
                </div>
                <flux:input type="date" wire:model="formDate" :label="__('appointments.fields.date')" />
                <flux:input type="time" step="300" wire:model="formTime" :label="__('appointments.fields.time')" />
                <flux:input type="number" min="5" max="480" step="5" wire:model="duration" :label="__('appointments.fields.duration')" />
            </div>
            <flux:textarea wire:model="notes" rows="2" :label="__('appointments.fields.notes')" />

            @if ($overlapMessage)
                <flux:callout variant="warning" icon="exclamation-triangle" :heading="$overlapMessage">
                    @can('appointments.override-overlap')
                        <flux:checkbox wire:model="override" :label="__('appointments.override')" class="mt-2" />
                    @endcan
                </flux:callout>
            @endif

            <div class="flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap gap-2">
                    @if ($this->editing && auth()->user()->can('update', $this->editing))
                        @if (in_array($this->editing->status, AppointmentScheduler::OPEN, true))
                            <flux:button size="sm" icon="arrow-right-end-on-rectangle" wire:click="setStatus('CHECKED_IN')">{{ __('appointments.check_in') }}</flux:button>
                            @if ($this->editing->status !== AppointmentStatus::CONFIRMED)
                                <flux:button size="sm" wire:click="setStatus('CONFIRMED')">{{ __('appointments.confirm') }}</flux:button>
                            @endif
                            <flux:button size="sm" wire:click="setStatus('NO_SHOW')" wire:confirm="{{ __('appointments.no_show') }}?">{{ __('appointments.no_show') }}</flux:button>
                            <flux:modal.trigger name="cancel-appointment">
                                <flux:button size="sm" variant="danger">{{ __('appointments.cancel_appointment') }}</flux:button>
                            </flux:modal.trigger>
                        @endif
                    @endif
                </div>
                @if (! $this->editing || (auth()->user()->can('update', $this->editing) && in_array($this->editing->status, AppointmentScheduler::OPEN, true)))
                    <flux:button type="submit" variant="primary">{{ $this->editing ? __('appointments.save') : __('appointments.book') }}</flux:button>
                @endif
            </div>
        </form>
    </flux:modal>

    <flux:modal name="cancel-appointment" class="w-full max-w-md">
        <form wire:submit="cancel" class="space-y-4">
            <flux:heading size="lg">{{ __('appointments.cancel_appointment') }}</flux:heading>
            <flux:input wire:model="cancelReason" :label="__('appointments.cancel_reason')" required />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">{{ __('appointments.keep') }}</flux:button></flux:modal.close>
                <flux:button type="submit" variant="danger">{{ __('appointments.cancel_appointment') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</section>
