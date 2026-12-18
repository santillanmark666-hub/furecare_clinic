<?php

use App\Enums\AccessAction;
use App\Enums\ReminderKind;
use App\Services\AccessLogger;
use App\Services\Reminders\ReminderTemplates;
use App\Services\Reminders\SmsBudget;
use App\Support\CurrentClinic;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * SMS and reminder settings (SPEC 6.4, admin only). The API key is write-only:
 * it is never sent back to the browser, only "a key is saved".
 */
new #[Title('SMS and reminders')] class extends Component {
    public string $apiKey = '';

    public bool $hasKey = false;

    public string $senderName = '';

    public string $careOffsets = '';

    public string $appointmentOffsets = '';

    public string $missedDays = '';

    public string $sendTime = '07:00';

    public string $quietStart = '20:00';

    public string $quietEnd = '08:00';

    public string $budget = '';

    /** @var array<string, string> */
    public array $templates = [];

    public function mount(CurrentClinic $clinic): void
    {
        $this->authorize('reminders.manage');
        $s = $clinic->settings();

        $this->hasKey = filled($s->sms_api_key);
        $this->senderName = (string) $s->sms_sender_name;
        $this->careOffsets = implode(', ', (array) $s->care_reminder_offsets_days);
        $this->appointmentOffsets = implode(', ', (array) $s->appointment_reminder_offsets_days);
        $this->missedDays = implode(', ', (array) $s->missed_dose_follow_up_days);
        $this->sendTime = (string) $s->reminder_send_time;
        $this->quietStart = (string) $s->quiet_hours_start;
        $this->quietEnd = (string) $s->quiet_hours_end;
        $this->budget = $s->monthly_sms_budget ? number_format($s->monthly_sms_budget / 100, 2, '.', '') : '';

        foreach ([ReminderKind::CARE_DUE, ReminderKind::CARE_MISSED, ReminderKind::APPOINTMENT] as $kind) {
            $this->templates[$kind->value] = ReminderTemplates::for($kind, $s);
        }
    }

    /** Put back the suggested wording for one message (not saved until "Save settings"). */
    public function useSuggested(string $kind): void
    {
        $this->authorize('reminders.manage');
        if (array_key_exists($kind, ReminderTemplates::defaults())) {
            $this->templates[$kind] = ReminderTemplates::defaults()[$kind];
        }
    }

    public function save(CurrentClinic $clinic, AccessLogger $accessLog): void
    {
        $this->authorize('reminders.manage');

        $this->validate([
            'apiKey' => ['nullable', 'string', 'max:100'],
            'senderName' => ['nullable', 'regex:/^[A-Za-z0-9 ]{1,11}$/'],
            'careOffsets' => ['required', 'regex:/^\s*\d{1,3}(\s*,\s*\d{1,3})*\s*$/'],
            'appointmentOffsets' => ['required', 'regex:/^\s*\d{1,2}(\s*,\s*\d{1,2})*\s*$/'],
            'missedDays' => ['required', 'regex:/^\s*\d{1,3}(\s*,\s*\d{1,3})*\s*$/'],
            'sendTime' => ['required', 'date_format:H:i'],
            'quietStart' => ['required', 'date_format:H:i'],
            'quietEnd' => ['required', 'date_format:H:i'],
            'budget' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'templates.*' => ['required', 'string', 'max:480'],
        ], [
            'careOffsets.regex' => __('reminders.settings.bad_list'),
            'appointmentOffsets.regex' => __('reminders.settings.bad_list'),
            'missedDays.regex' => __('reminders.settings.bad_list'),
        ]);

        $list = fn (string $v): array => array_values(array_unique(array_map('intval', preg_split('/\s*,\s*/', trim($v)) ?: [])));
        $settings = $clinic->settings();

        $changes = [
            'sms_sender_name' => $this->senderName !== '' ? $this->senderName : null,
            'care_reminder_offsets_days' => $list($this->careOffsets),
            'appointment_reminder_offsets_days' => $list($this->appointmentOffsets),
            'missed_dose_follow_up_days' => $list($this->missedDays),
            'reminder_send_time' => $this->sendTime,
            'quiet_hours_start' => $this->quietStart,
            'quiet_hours_end' => $this->quietEnd,
            'monthly_sms_budget' => $this->budget !== '' ? (int) round((float) $this->budget * 100) : null,
            'sms_templates' => $this->templates,
        ];
        if (trim($this->apiKey) !== '') {
            $changes['sms_api_key'] = trim($this->apiKey);
        }

        $settings->forceFill($changes)->save();
        $clinic->forget();

        // Never log the key itself, only that it changed.
        $accessLog->log(AccessAction::UPDATE, $settings, details: ['section' => 'sms', 'api_key_changed' => trim($this->apiKey) !== '']);

        $this->hasKey = $this->hasKey || trim($this->apiKey) !== '';
        $this->apiKey = '';
        Flux::toast(__('reminders.settings.saved'), variant: 'success');
    }
}; ?>

@php

    $budget = app(SmsBudget::class);

@endphp

<section class="w-full max-w-4xl space-y-6">
    <div>
        <flux:heading size="xl">{{ __('reminders.settings.title') }}</flux:heading>
        <flux:text class="mt-1">{{ __('reminders.settings.intro') }}</flux:text>
    </div>

    @if (config('vet.sms.provider') === 'log')
        <flux:callout icon="information-circle" color="sky" :text="__('reminders.settings.provider_note')" />
    @endif

    @php
        $card = 'rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900';
        $head = 'flex items-start gap-3 border-b border-zinc-100 px-5 py-4 dark:border-zinc-800';
        $icon = 'flex size-9 shrink-0 items-center justify-center rounded-lg bg-red-50 text-red-600 dark:bg-red-500/10';
        $row = 'grid gap-2 px-5 py-4 sm:grid-cols-[1fr_16rem] sm:items-center sm:gap-6';
        $spent = $budget->spentCentavos();
        $limit = $this->budget !== '' ? (int) round((float) $this->budget * 100) : null;
    @endphp

    <form wire:submit="save" class="space-y-6">
        {{-- 1. Account --}}
        <div class="{{ $card }}">
            <div class="{{ $head }}">
                <div class="{{ $icon }}"><flux:icon.key variant="mini" /></div>
                <div class="flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:heading>{{ __('reminders.settings.account') }}</flux:heading>
                        @if ($hasKey)
                            <flux:badge size="sm" color="green" icon="check">{{ __('reminders.settings.connected') }}</flux:badge>
                        @else
                            <flux:badge size="sm" color="amber">{{ __('reminders.settings.not_connected') }}</flux:badge>
                        @endif
                    </div>
                    <flux:text size="sm">{{ __('reminders.settings.account_hint') }}</flux:text>
                </div>
            </div>
            <div class="divide-y divide-zinc-100 dark:divide-zinc-800">
                <div class="{{ $row }}">
                    <div>
                        <label for="sms-api-key" class="text-sm font-medium text-zinc-800 dark:text-white">{{ __('reminders.settings.api_key') }}</label>
                        <flux:text size="sm">{{ $hasKey ? __('reminders.settings.api_key_set') : __('reminders.settings.api_key_hint') }}</flux:text>
                    </div>
                    <div>
                        <flux:input id="sms-api-key" wire:model="apiKey" type="password" autocomplete="off" :placeholder="$hasKey ? '••••••••••••' : __('reminders.settings.api_key_placeholder')" />
                        <flux:error name="apiKey" />
                    </div>
                </div>
                <div class="{{ $row }}">
                    <div>
                        <label for="sms-sender" class="text-sm font-medium text-zinc-800 dark:text-white">{{ __('reminders.settings.sender_short') }}</label>
                        <flux:text size="sm">{{ __('reminders.settings.sender_hint') }}</flux:text>
                    </div>
                    <div>
                        <flux:input id="sms-sender" wire:model="senderName" maxlength="11" />
                        <flux:error name="senderName" />
                    </div>
                </div>
            </div>
        </div>

        {{-- 2. When reminders go out --}}
        <div class="{{ $card }}">
            <div class="{{ $head }}">
                <div class="{{ $icon }}"><flux:icon.calendar-days variant="mini" /></div>
                <div>
                    <flux:heading>{{ __('reminders.settings.timing') }}</flux:heading>
                    <flux:text size="sm">{{ __('reminders.settings.list_hint') }}</flux:text>
                </div>
            </div>
            <div class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ([
                    ['careOffsets', 'care_offsets', 'care_offsets_hint', 'days_before'],
                    ['appointmentOffsets', 'appointment_offsets', 'appointment_offsets_hint', 'days_before'],
                    ['missedDays', 'missed_days', 'missed_days_hint', 'days_after'],
                ] as [$model, $label, $hint, $unit])
                    <div class="{{ $row }}">
                        <div>
                            <div class="text-sm font-medium text-zinc-800 dark:text-white">{{ __('reminders.settings.'.$label) }}</div>
                            <flux:text size="sm">{{ __('reminders.settings.'.$hint) }}</flux:text>
                        </div>
                        <div>
                            <flux:input.group>
                                <flux:input wire:model="{{ $model }}" :aria-label="__('reminders.settings.'.$label)" />
                                <flux:input.group.suffix>{{ __('reminders.settings.'.$unit) }}</flux:input.group.suffix>
                            </flux:input.group>
                            <flux:error :name="$model" />
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        {{-- 3. Sending hours --}}
        <div class="{{ $card }}">
            <div class="{{ $head }}">
                <div class="{{ $icon }}"><flux:icon.clock variant="mini" /></div>
                <div>
                    <flux:heading>{{ __('reminders.settings.hours') }}</flux:heading>
                    <flux:text size="sm">{{ __('reminders.settings.hours_hint') }}</flux:text>
                </div>
            </div>
            <div class="grid gap-4 p-5 sm:grid-cols-3">
                <flux:input wire:model="sendTime" type="time" :label="__('reminders.settings.send_time')" />
                <flux:input wire:model="quietStart" type="time" :label="__('reminders.settings.quiet_start')" />
                <flux:input wire:model="quietEnd" type="time" :label="__('reminders.settings.quiet_end')" />
            </div>
        </div>

        {{-- 4. Budget --}}
        <div class="{{ $card }}">
            <div class="{{ $head }}">
                <div class="{{ $icon }}"><flux:icon.banknotes variant="mini" /></div>
                <div>
                    <flux:heading>{{ __('reminders.settings.budget_title') }}</flux:heading>
                    <flux:text size="sm">{{ __('reminders.settings.budget_hint') }}</flux:text>
                </div>
            </div>
            <div class="{{ $row }}">
                <div class="space-y-2">
                    <div class="text-sm text-zinc-700 dark:text-zinc-200">
                        {{ __('reminders.settings.used', ['spent' => number_format($spent / 100, 2), 'credits' => $budget->creditsThisMonth()]) }}
                        @if ($limit)
                            <span class="text-zinc-500">{{ __('reminders.settings.of_limit', ['limit' => number_format($limit / 100, 2)]) }}</span>
                        @endif
                    </div>
                    @if ($limit)
                        @php
                            $pct = min(100, (int) round($spent / max(1, $limit) * 100));
                        @endphp
                        <div class="h-2 w-full max-w-md rounded-full bg-zinc-100 dark:bg-zinc-800" role="progressbar" aria-valuenow="{{ $pct }}" aria-valuemin="0" aria-valuemax="100">
                            <div class="h-2 rounded-full {{ $pct >= 90 ? 'bg-red-500' : ($pct >= 70 ? 'bg-amber-500' : 'bg-emerald-500') }}" style="width: {{ $pct }}%"></div>
                        </div>
                    @endif
                </div>
                <div>
                    <flux:input.group>
                        <flux:input.group.prefix>₱</flux:input.group.prefix>
                        <flux:input wire:model="budget" type="number" step="0.01" min="0" :placeholder="__('reminders.settings.no_limit')" :aria-label="__('reminders.settings.budget_title')" />
                    </flux:input.group>
                    <flux:error name="budget" />
                </div>
            </div>
        </div>

        {{-- 5. Templates --}}
        <div class="{{ $card }}">
            <div class="{{ $head }}">
                <div class="{{ $icon }}"><flux:icon.chat-bubble-left-right variant="mini" /></div>
                <div>
                    <flux:heading>{{ __('reminders.settings.templates') }}</flux:heading>
                    <flux:text size="sm">{{ __('reminders.settings.templates_hint') }}</flux:text>
                    <div class="mt-2 flex flex-wrap gap-1">
                        @foreach (ReminderTemplates::PLACEHOLDERS as $ph)
                            <code class="rounded bg-zinc-100 px-1.5 py-0.5 text-xs text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">{{ $ph }}</code>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($templates as $kind => $text)
                    @php
                        $length = ReminderTemplates::sampleLength($text);
                    @endphp
                    <div wire:key="tpl-{{ $kind }}" class="px-5 py-4">
                        <div class="mb-1.5 flex items-center justify-between gap-3">
                            <label for="tpl-{{ $kind }}" class="text-sm font-medium text-zinc-800 dark:text-white">{{ __('reminders.kinds.'.$kind) }}</label>
                            <span class="text-xs tabular-nums {{ $length > 160 ? 'font-medium text-red-600' : 'text-zinc-500' }}">{{ __('reminders.settings.chars', ['count' => $length]) }}</span>
                        </div>
                        <flux:textarea id="tpl-{{ $kind }}" wire:model.live.debounce.400ms="templates.{{ $kind }}" rows="2" />
                        <div class="mt-2 flex items-start gap-2">
                            <div class="min-w-0 flex-1 rounded-2xl rounded-ss-sm bg-zinc-100 px-3 py-2 text-sm text-zinc-800 dark:bg-zinc-800 dark:text-zinc-100" data-test="sms-preview">
                                <div class="mb-0.5 text-[11px] font-medium uppercase tracking-wide text-zinc-500">{{ __('reminders.settings.preview') }}</div>
                                {{ ReminderTemplates::preview($text) }}
                            </div>
                            @if ($text !== (ReminderTemplates::defaults()[$kind] ?? $text))
                                <flux:button size="xs" variant="ghost" icon="arrow-path" wire:click="useSuggested('{{ $kind }}')">{{ __('reminders.settings.use_suggested') }}</flux:button>
                            @endif
                        </div>
                        @if (ReminderTemplates::hasSpecialCharacters($text))
                            <flux:text size="sm" class="mt-1 text-amber-600">{{ __('reminders.settings.special_chars') }}</flux:text>
                        @endif
                        @if ($length > 160)
                            <flux:text size="sm" class="mt-1 text-red-600">{{ __('reminders.settings.too_long') }}</flux:text>
                        @endif
                        <flux:error name="templates.{{ $kind }}" />
                    </div>
                @endforeach
            </div>
        </div>

        <div class="sticky bottom-0 z-10 -mx-1 flex items-center justify-end gap-3 border-t border-zinc-200 bg-white/90 px-1 py-3 backdrop-blur dark:border-zinc-700 dark:bg-zinc-900/90">
            <flux:text size="sm" class="me-auto">{{ __('reminders.settings.save_hint') }}</flux:text>
            <flux:button type="submit" variant="primary" icon="check">{{ __('reminders.settings.save') }}</flux:button>
        </div>
    </form>
</section>
