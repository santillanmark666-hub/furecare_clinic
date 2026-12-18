<?php

use App\Enums\AccessAction;
use App\Enums\ReminderKind;
use App\Enums\ReminderResponse;
use App\Enums\ReminderStatus;
use App\Models\Reminder;
use App\Services\AccessLogger;
use App\Services\Reminders\ReminderPlanner;
use App\Services\Reminders\ReminderSender;
use App\Services\Reminders\SmsBudget;
use Flux\Flux;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Front desk reminders board (SPEC 6.4): today's and tomorrow's due list with sent,
 * delivery and response status; a No response filter for owners to call; missed
 * doses; failed or held texts. One click records the result of a call.
 */
new #[Title('Reminders')] class extends Component {
    #[Url]
    public string $tab = 'today';

    public function mount(): void
    {
        $this->authorize('reminders.view');
    }

    /** @return Collection<int, Reminder> */
    #[Computed]
    public function rows(): Collection
    {
        $query = Reminder::query()
            ->with(['owner', 'pet', 'handledBy'])
            ->whereIn('kind', [ReminderKind::CARE_DUE, ReminderKind::CARE_MISSED, ReminderKind::APPOINTMENT]);

        match ($this->tab) {
            'tomorrow' => $query->whereDate('due_date', today()->addDay())->where('kind', '!=', ReminderKind::CARE_MISSED),
            'no_response' => $query->where('kind', '!=', ReminderKind::CARE_MISSED)
                ->where('status', ReminderStatus::SENT)
                ->where('response_status', ReminderResponse::NONE)
                ->whereDate('due_date', '>=', today())
                ->whereDate('due_date', '<=', today()->addDay()),
            'missed' => $query->where('kind', ReminderKind::CARE_MISSED)->whereDate('due_date', '>=', today()->subDays(30)),
            'flagged' => $query->where('flagged', true)->where('updated_at', '>=', now()->subDays(14)),
            default => $query->whereDate('due_date', today())->where('kind', '!=', ReminderKind::CARE_MISSED),
        };

        return $query->orderBy('due_date')->orderBy('id')->limit(300)->get()
            // One row per record: the latest reminder for it.
            ->groupBy(fn (Reminder $r) => $r->kind->value.$r->related_id)
            ->map(fn (Collection $g) => $g->sortByDesc('scheduled_for')->first())
            ->values();
    }

    #[Computed]
    public function counts(): array
    {
        $base = fn () => Reminder::query()->whereIn('kind', [ReminderKind::CARE_DUE, ReminderKind::APPOINTMENT]);

        return [
            'no_response' => $base()->where('status', ReminderStatus::SENT)->where('response_status', ReminderResponse::NONE)
                ->whereDate('due_date', '>=', today())->whereDate('due_date', '<=', today()->addDay())->distinct()->count('related_id'),
            'flagged' => Reminder::query()->where('flagged', true)->where('updated_at', '>=', now()->subDays(14))->count(),
        ];
    }

    #[Computed]
    public function budget(): SmsBudget
    {
        return app(SmsBudget::class);
    }

    public function mark(string $id, string $result): void
    {
        $this->authorize('reminders.mark-response');
        $reminder = Reminder::query()->findOrFail($id);
        $response = match ($result) {
            'CALLED_CONFIRMED' => ReminderResponse::CALLED_CONFIRMED,
            'CALLED_NO_ANSWER' => ReminderResponse::CALLED_NO_ANSWER,
            'RESCHEDULED' => ReminderResponse::RESCHEDULE_REQUESTED,
            default => abort(422),
        };

        $reminder->forceFill([
            'response_status' => $response,
            'responded_at' => $reminder->responded_at ?? now(),
            'handled_by_id' => auth()->id(),
            'last_action' => 'staff:'.$result,
            'last_action_at' => now(),
            'flagged' => false,
        ])->save();

        app(AccessLogger::class)->log(AccessAction::UPDATE, $reminder, ownerId: $reminder->owner_id, details: ['response' => $response->value, 'source' => 'board']);
        unset($this->rows, $this->counts);
        Flux::toast(__('reminders.marked'), variant: 'success');
    }

    public function runNow(ReminderPlanner $planner, ReminderSender $sender): void
    {
        $this->authorize('reminders.manage');
        $planned = $planner->plan();
        $totals = $sender->sendDue();
        unset($this->rows, $this->counts);
        Flux::toast(__('reminders.run_done', ['planned' => $planned, 'sent' => $totals['sent'], 'failed' => $totals['failed']]));
    }
}; ?>

@php
    $sender = app(ReminderSender::class);
    $budget = $this->budget;
    $percent = $budget->percentUsed();
@endphp

<section class="w-full space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">{{ __('reminders.title') }}</flux:heading>
        @can('reminders.manage')
            <flux:button size="sm" icon="paper-airplane" wire:click="runNow" wire:confirm="{{ __('reminders.run_now') }}?">{{ __('reminders.run_now') }}</flux:button>
        @endcan
    </div>

    @if ($budget->isPaused())
        <flux:callout variant="danger" icon="pause-circle">{{ __('reminders.budget_paused') }}</flux:callout>
    @elseif ($budget->isWarning())
        <flux:callout variant="warning" icon="exclamation-triangle">{{ __('reminders.budget_warning', ['percent' => $percent, 'spent' => number_format($budget->spentCentavos() / 100, 2), 'budget' => number_format($budget->budgetCentavos() / 100, 2)]) }}</flux:callout>
    @endif

    <flux:radio.group wire:model.live="tab" variant="segmented" size="sm">
        <flux:radio value="today" :label="__('reminders.today')" />
        <flux:radio value="tomorrow" :label="__('reminders.tomorrow')" />
        <flux:radio value="no_response" :label="__('reminders.no_response').' ('.$this->counts['no_response'].')'" />
        <flux:radio value="missed" :label="__('reminders.missed')" />
        <flux:radio value="flagged" :label="__('reminders.flagged').' ('.$this->counts['flagged'].')'" />
    </flux:radio.group>

    @if ($tab === 'no_response')
        <flux:text size="sm">{{ __('reminders.no_response_hint') }}</flux:text>
    @endif

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm">
            <thead class="border-b border-zinc-200 text-start text-xs text-zinc-500 dark:border-zinc-700">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('reminders.due') }}</th>
                    <th class="min-w-44 px-3 py-2 text-start">{{ __('reminders.owner_pet') }}</th>
                    <th class="min-w-48 px-3 py-2 text-start">{{ __('reminders.item') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('reminders.sent') }}</th>
                    <th class="min-w-28 px-3 py-2 text-start">{{ __('reminders.delivery') }}</th>
                    <th class="px-3 py-2 text-start">{{ __('reminders.response') }}</th>
                    <th class="min-w-32 px-3 py-2 text-start">{{ __('reminders.last_action') }}</th>
                    <th class="px-3 py-2"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->rows as $r)
                    @php([$item, $date, $time] = $sender->describe($r))
                    <tr wire:key="rem-{{ $r->id }}" class="{{ $r->flagged ? 'bg-red-50/60 dark:bg-red-950/20' : '' }}">
                        <td class="px-3 py-2 whitespace-nowrap">{{ $r->due_date?->format('D j M') }} {{ $time }}</td>
                        <td class="px-3 py-2">
                            <a href="{{ route('owners.show', $r->owner_id) }}" class="font-medium hover:underline" wire:navigate>{{ $r->owner->full_name }}</a>
                            <span class="text-zinc-500">· {{ $r->pet->name ?? '' }}</span>
                            <div class="text-xs text-zinc-500">{{ $r->owner->mobileDisplay() }}</div>
                        </td>
                        <td class="px-3 py-2">{{ $item }} <div class="text-xs text-zinc-500">{{ __('reminders.kinds.'.$r->kind->value) }}</div></td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <flux:badge size="sm" :color="match ($r->status) { ReminderStatus::SENT => 'green', ReminderStatus::FAILED => 'red', ReminderStatus::CANCELLED => 'zinc', default => 'amber' }">{{ __('reminders.statuses.'.$r->status->value) }}</flux:badge>
                            <div class="text-xs text-zinc-500">{{ $r->sent_at?->format('j M H:i') }} {{ $r->channel->value }}{{ $r->email_sent_at ? ' · '.__('reminders.email_sent') : '' }}</div>
                        </td>
                        <td class="px-3 py-2 text-xs">{{ $r->provider_status ?? '—' }} @if ($r->error)<div class="text-red-600">{{ Str::limit($r->error, 60) }}</div>@endif</td>
                        <td class="px-3 py-2"><flux:badge size="sm" :color="$r->response_status === ReminderResponse::NONE ? 'zinc' : 'blue'">{{ __('reminders.responses.'.$r->response_status->value) }}</flux:badge></td>
                        <td class="px-3 py-2 text-xs text-zinc-500">{{ $r->last_action_at?->format('j M H:i') }} {{ $r->handledBy?->name }}</td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            @can('reminders.mark-response')
                                <flux:dropdown>
                                    <flux:button size="xs" icon="phone">…</flux:button>
                                    <flux:menu>
                                        <flux:menu.item wire:click="mark('{{ $r->id }}', 'CALLED_CONFIRMED')">{{ __('reminders.call_confirmed') }}</flux:menu.item>
                                        <flux:menu.item wire:click="mark('{{ $r->id }}', 'CALLED_NO_ANSWER')">{{ __('reminders.call_no_answer') }}</flux:menu.item>
                                        <flux:menu.item wire:click="mark('{{ $r->id }}', 'RESCHEDULED')">{{ __('reminders.rescheduled') }}</flux:menu.item>
                                    </flux:menu>
                                </flux:dropdown>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-3 py-6 text-center text-zinc-400">{{ __('reminders.empty') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
