<?php

use App\Enums\ApprovalStatus;
use App\Enums\AppointmentStatus;
use App\Enums\BookingRequestStatus;
use App\Enums\InvoiceStatus;
use App\Enums\ReminderKind;
use App\Enums\ReminderResponse;
use App\Enums\ReminderStatus;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\DiscountApproval;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Reminder;
use App\Models\Visit;
use App\Services\Billing\Money;
use App\Services\Reminders\SmsBudget;
use App\Support\CurrentClinic;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * The Today dashboard (SPEC 10): what needs attention now, for the signed-in role. Each block is
 * shown only if the role may use it. Counts are cheap indexed queries; the stock numbers come from
 * the daily stock check (cached), so the page stays fast with a large database.
 */
new #[Title('Today')] class extends Component {
    /** @return Collection<int, Appointment> */
    #[Computed]
    public function appointments(): Collection
    {
        if (! auth()->user()->can('appointments.view')) {
            return collect();
        }
        $user = auth()->user();

        return Appointment::query()->with(['pet:id,name', 'owner:id,full_name', 'vet:id,name'])
            ->whereDate('starts_at', today())
            ->whereNotIn('status', [AppointmentStatus::CANCELLED, AppointmentStatus::REQUESTED])
            ->when($user->role->value === 'VET', fn ($q) => $q->where('vet_id', $user->id))
            ->orderBy('starts_at')->limit(30)->get()->toBase();
    }

    #[Computed]
    public function waiting(): int
    {
        return auth()->user()->can('appointments.view') ? Appointment::query()->whereDate('starts_at', today())->whereIn('status', [AppointmentStatus::CHECKED_IN, AppointmentStatus::IN_CONSULTATION])->count() : 0;
    }

    #[Computed]
    public function newRequests(): int
    {
        return auth()->user()->can('appointments.confirm-online') ? BookingRequest::query()->where('status', BookingRequestStatus::NEW)->count() : 0;
    }

    /** @return Collection<int, Visit> */
    #[Computed]
    public function openVisits(): Collection
    {
        if (! auth()->user()->can('visits.view-reason')) {
            return collect();
        }

        return Visit::query()->with('pet:id,name,owner_id')->where('status', VisitStatus::OPEN)
            ->when(auth()->user()->role->value === 'VET', fn ($q) => $q->where('vet_id', auth()->id()))
            ->latest('started_at')->limit(10)->get()->toBase();
    }

    /** @return array{noResponse: int, missed: int, failed: int}|null */
    #[Computed]
    public function reminders(): ?array
    {
        if (! auth()->user()->can('reminders.view')) {
            return null;
        }

        return [
            'noResponse' => Reminder::query()->where('kind', '!=', ReminderKind::CARE_MISSED)->where('status', ReminderStatus::SENT)->where('response_status', ReminderResponse::NONE)
                ->whereDate('due_date', '>=', today())->whereDate('due_date', '<=', today()->addDay())->count(),
            'missed' => Reminder::query()->where('kind', ReminderKind::CARE_MISSED)->whereDate('due_date', '>=', today()->subDays(30))->distinct('related_id')->count('related_id'),
            'failed' => Reminder::query()->where('status', ReminderStatus::FAILED)->where('updated_at', '>=', now()->subDays(7))->count(),
        ];
    }

    /** @return array{drafts: int, unpaid: int, owed: int, collected: int, approvals: int}|null */
    #[Computed]
    public function billing(): ?array
    {
        if (! auth()->user()->can('billing.view')) {
            return null;
        }
        $day = [today()->startOfDay(), today()->endOfDay()];

        return [
            'drafts' => Invoice::query()->where('status', InvoiceStatus::DRAFT)->count(),
            'unpaid' => Invoice::query()->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID])->count(),
            'owed' => (int) Invoice::query()->whereIn('status', [InvoiceStatus::UNPAID, InvoiceStatus::PARTLY_PAID])->sum('balance'),
            'collected' => (int) Payment::query()->whereBetween('paid_at', $day)->sum('amount') - (int) Refund::query()->whereBetween('refunded_at', $day)->sum('amount'),
            'approvals' => auth()->user()->can('billing.approve-discount') ? DiscountApproval::query()->whereHas('invoice')->where('status', ApprovalStatus::PENDING)->count() : 0,
        ];
    }

    /** @return array{low: int, expiring: int, expired: int}|null */
    #[Computed]
    public function stock(): ?array
    {
        if (! auth()->user()->can('inventory.manage')) {
            return null;
        }

        return Cache::get(\App\Services\Inventory\StockAlerts::cacheKey(app(CurrentClinic::class)->branch()->id));
    }

    /** @return array{percent: int|null, warning: bool, paused: bool}|null */
    #[Computed]
    public function sms(): ?array
    {
        if (! auth()->user()->can('reminders.manage')) {
            return null;
        }
        $b = app(SmsBudget::class);

        return ['percent' => $b->percentUsed(), 'warning' => $b->isWarning(), 'paused' => $b->isPaused()];
    }
}; ?>

@php
    $user = auth()->user();
    $clinicName = app(CurrentClinic::class)->settingsOrNull()?->clinic_name;
    $rem = $this->reminders;
    $bill = $this->billing;
    $stock = $this->stock;
    $sms = $this->sms;
    $statusColor = fn ($s) => match ($s) { AppointmentStatus::CHECKED_IN => 'amber', AppointmentStatus::IN_CONSULTATION => 'violet', AppointmentStatus::DONE => 'green', AppointmentStatus::NO_SHOW => 'red', default => 'zinc' };
    $tile = 'rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900';
@endphp

<section class="w-full max-w-6xl space-y-6" wire:poll.60s>
    <div>
        <flux:heading size="xl" level="1">{{ __('vet.today.title') }}</flux:heading>
        <flux:text class="mt-1">{{ now()->format('l, j F Y') }} · {{ __('vet.today.greeting', ['name' => $user->name, 'clinic' => $clinicName ?? '—']) }}</flux:text>
    </div>

    {{-- Alerts: things that need action --}}
    @if ($sms && ($sms['paused'] || $sms['warning']))
        <flux:callout :variant="$sms['paused'] ? 'danger' : 'warning'" icon="chat-bubble-left-ellipsis">{{ $sms['paused'] ? __('vet.today.sms_paused') : __('vet.today.sms_warning', ['percent' => $sms['percent']]) }}
            <a href="{{ route('admin.sms') }}" wire:navigate class="underline">{{ __('vet.today.open') }}</a></flux:callout>
    @endif
    @if ($stock && ($stock['low'] || $stock['expiring'] || $stock['expired']))
        <flux:callout variant="warning" icon="archive-box">{{ __('vet.today.stock', ['low' => $stock['low'], 'expiring' => $stock['expiring'], 'expired' => $stock['expired']]) }}
            <a href="{{ route('inventory.index') }}" wire:navigate class="underline">{{ __('vet.today.open') }}</a></flux:callout>
    @endif

    {{-- Numbers --}}
    <div class="grid gap-3 grid-cols-2 lg:grid-cols-3" data-test="tiles">
        @if ($user->can('appointments.view'))
            <a href="{{ route('calendar') }}" wire:navigate class="{{ $tile }} hover:border-teal-500">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.appointments') }}</div>
                <div class="text-3xl font-semibold tabular-nums">{{ $this->appointments->count() }}</div>
            </a>
            <a href="{{ route('appointments.queue') }}" wire:navigate class="{{ $tile }} hover:border-teal-500">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.waiting') }}</div>
                <div class="text-3xl font-semibold tabular-nums {{ $this->waiting ? 'text-amber-600' : '' }}">{{ $this->waiting }}</div>
            </a>
        @endif
        @if ($this->newRequests > 0 || $user->can('appointments.confirm-online'))
            <a href="{{ route('appointments.requests') }}" wire:navigate class="{{ $tile }} hover:border-teal-500">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.requests') }}</div>
                <div class="text-3xl font-semibold tabular-nums {{ $this->newRequests ? 'text-amber-600' : '' }}">{{ $this->newRequests }}</div>
            </a>
        @endif
        @if ($rem)
            <a href="{{ route('reminders.index', ['tab' => 'missed']) }}" wire:navigate class="{{ $tile }} hover:border-teal-500">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.overdue') }}</div>
                <div class="text-3xl font-semibold tabular-nums {{ $rem['missed'] ? 'text-red-600' : '' }}">{{ $rem['missed'] }}</div>
            </a>
            <a href="{{ route('reminders.index', ['tab' => 'no_response']) }}" wire:navigate class="{{ $tile }} hover:border-teal-500">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.to_call') }}</div>
                <div class="text-3xl font-semibold tabular-nums {{ $rem['noResponse'] ? 'text-amber-600' : '' }}">{{ $rem['noResponse'] }}</div>
            </a>
        @endif
        @if ($bill)
            <a href="{{ route('billing.index') }}" wire:navigate class="{{ $tile }} hover:border-teal-500">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.unpaid') }}</div>
                <div class="text-3xl font-semibold tabular-nums">{{ $bill['unpaid'] }}</div>
                <div class="text-xs text-zinc-500">{{ Money::format($bill['owed']) }}</div>
            </a>
            <a href="{{ route('billing.index', ['status' => 'DRAFT']) }}" wire:navigate class="{{ $tile }} hover:border-teal-500">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.drafts') }}</div>
                <div class="text-3xl font-semibold tabular-nums">{{ $bill['drafts'] }}</div>
            </a>
            @can('billing.take-payment')
                <a href="{{ route('billing.eod') }}" wire:navigate class="{{ $tile }} hover:border-teal-500">
                    <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.collected') }}</div>
                    <div class="text-3xl font-semibold tabular-nums">{{ Money::format($bill['collected']) }}</div>
                </a>
            @endcan
            @if ($bill['approvals'] > 0)
                <a href="{{ route('billing.index') }}" wire:navigate class="{{ $tile }} border-amber-300 hover:border-teal-500">
                    <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('vet.today.approvals') }}</div>
                    <div class="text-3xl font-semibold tabular-nums text-amber-600">{{ $bill['approvals'] }}</div>
                </a>
            @endif
        @endif
    </div>

    <div class="grid gap-5 lg:grid-cols-2">
        {{-- Schedule --}}
        @if ($user->can('appointments.view'))
            <div class="{{ $tile }}" data-test="schedule">
                <flux:heading class="mb-2">{{ $user->role->value === 'VET' ? __('vet.today.my_schedule') : __('vet.today.schedule') }}</flux:heading>
                <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                    @forelse ($this->appointments as $a)
                        <li class="flex items-center justify-between gap-2 py-2" wire:key="ta-{{ $a->id }}">
                            <div class="min-w-0">
                                <span class="tabular-nums text-zinc-500">{{ $a->starts_at->format('H:i') }}</span>
                                <a href="{{ route('owners.show', $a->owner_id) }}" wire:navigate class="font-medium hover:underline">{{ $a->pet?->name ?? $a->owner->full_name }}</a>
                                <span class="text-zinc-500">{{ $a->pet ? '· '.$a->owner->full_name : '' }}{{ $a->vet && $user->role->value !== 'VET' ? ' · '.$a->vet->name : '' }}</span>
                            </div>
                            <flux:badge size="sm" :color="$statusColor($a->status)">{{ __('appointments.status.'.$a->status->value) }}</flux:badge>
                        </li>
                    @empty
                        <li class="py-4 text-center text-zinc-400">{{ __('vet.today.no_appointments') }}</li>
                    @endforelse
                </ul>
            </div>
        @endif

        {{-- Open visits --}}
        @if ($user->can('visits.view-reason'))
            <div class="{{ $tile }}" data-test="open-visits">
                <flux:heading class="mb-2">{{ __('vet.today.open_visits') }}</flux:heading>
                <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                    @forelse ($this->openVisits as $v)
                        <li class="py-2" wire:key="tv-{{ $v->id }}">
                            <a href="{{ route('visits.show', $v) }}" wire:navigate class="font-medium hover:underline">{{ $v->pet->name }}</a>
                            <span class="text-zinc-500">· {{ $v->started_at->format('j M H:i') }} · {{ $v->reason }}</span>
                        </li>
                    @empty
                        <li class="py-4 text-center text-zinc-400">{{ __('vet.today.no_open_visits') }}</li>
                    @endforelse
                </ul>
            </div>
        @endif
    </div>
</section>
