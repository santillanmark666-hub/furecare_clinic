<?php

use App\Models\Branch;
use App\Services\Billing\Money;
use App\Services\Reports\Reports;
use App\Support\CurrentClinic;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Reports (SPEC 6.12): one screen for every report the role may open, with date range and branch
 * filters. The numbers come from the Reports service, the same one the CSV export uses.
 */
new #[Title('Reports')] class extends Component {
    #[Url]
    public string $report = '';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $branch = 'all';

    public function mount(): void
    {
        $available = Reports::availableTo(auth()->user());
        if (! array_key_exists($this->report, $available)) {
            $this->report = (string) array_key_first($available);
        }
        $this->from = $this->from ?: now()->startOfMonth()->toDateString();
        $this->to = $this->to ?: now()->toDateString();
    }

    /** @return array<string, string> */
    #[Computed]
    public function available(): array
    {
        return Reports::availableTo(auth()->user());
    }

    /** @return Collection<int, Branch> */
    #[Computed]
    public function branches(): Collection
    {
        return app(CurrentClinic::class)->allowedBranches();
    }

    /** @return array{title: string, tables: list<array{title: string, columns: list<string>, rows: list<list<string|int|float|null>>, money: list<int>, percent: list<int>}>}|null */
    #[Computed]
    public function result(): ?array
    {
        if (! array_key_exists($this->report, $this->available)) {
            return null;
        }
        try {
            $from = CarbonImmutable::parse($this->from);
            $to = CarbonImmutable::parse($this->to);
        } catch (\Throwable) {
            return null;
        }
        if ($to->lt($from)) {
            $this->addError('to', __('reports.bad_range'));

            return null;
        }

        return app(Reports::class)->run($this->report, $from, $to, Reports::branchIds($this->branch), auth()->user());
    }
}; ?>

<section class="w-full max-w-6xl space-y-6">
    <div>
        <flux:heading size="xl" level="1">{{ __('reports.title') }}</flux:heading>
        <flux:text class="mt-1">{{ __('reports.intro') }}</flux:text>
    </div>

    @if ($this->available === [])
        <flux:callout icon="information-circle">{{ __('reports.none') }}</flux:callout>
    @else
        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                <div class="lg:col-span-2">
                    <flux:select wire:model.live="report" :label="__('reports.report')">
                        @foreach ($this->available as $key => $label)
                            <flux:select.option value="{{ $key }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <flux:input wire:model.live="from" type="date" :label="__('reports.from')" />
                <flux:input wire:model.live="to" type="date" :label="__('reports.to')" />
                @if ($this->branches->count() > 1)
                    <flux:select wire:model.live="branch" :label="__('reports.branch')">
                        <flux:select.option value="all">{{ __('reports.all_branches') }}</flux:select.option>
                        @foreach ($this->branches as $b)
                            <flux:select.option value="{{ $b->id }}">{{ $b->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endif
            </div>
            <flux:error name="to" />
            <div class="mt-3 flex flex-wrap items-center justify-between gap-3 border-t border-zinc-100 pt-3 dark:border-zinc-800">
                <flux:text size="sm" class="max-w-3xl">{{ __('reports.range_note') }}</flux:text>
                <flux:button size="sm" icon="arrow-down-tray" :href="route('reports.export', ['report' => $report, 'from' => $from, 'to' => $to, 'branch' => $branch])">{{ __('reports.export') }}</flux:button>
            </div>
        </div>

        @if ($this->result)
            @if ($this->result['summary'] !== [])
                <div class="grid gap-3 sm:grid-cols-2 {{ count($this->result['summary']) >= 4 ? 'lg:grid-cols-4' : 'lg:grid-cols-3' }}" data-test="report-summary">
                    @foreach ($this->result['summary'] as $stat)
                        <div class="rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                            <div class="text-sm text-zinc-500">{{ $stat['label'] }}</div>
                            <div class="mt-1 text-2xl font-semibold tabular-nums text-zinc-900 dark:text-white">{{ $stat['value'] }}</div>
                            @isset($stat['note'])<div class="mt-0.5 text-sm tabular-nums text-zinc-600 dark:text-zinc-300">{{ $stat['note'] }}</div>@endisset
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="grid gap-4 {{ count($this->result['tables']) > 1 && collect($this->result['tables'])->every(fn ($t) => ($t['chart']['type'] ?? null) === 'bar') ? 'lg:grid-cols-2' : '' }}">
                @foreach ($this->result['tables'] as $t)
                    @php
                        $cell = function ($row, $i) use ($t) {
                            $v = $row[$i] ?? null;
                            if (in_array($i, $t['money'], true)) {
                                return \App\Services\Billing\Money::format((int) $v);
                            }
                            if (in_array($i, $t['percent'], true)) {
                                return $v.'%';
                            }
                            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                                return \Carbon\CarbonImmutable::parse($v)->format('D, j M Y');
                            }
                            if (is_string($v) && preg_match('/^\d{4}-\d{2}$/', $v)) {
                                return \Carbon\CarbonImmutable::parse($v.'-01')->format('F Y');
                            }

                            return is_int($v) || is_float($v) ? number_format($v, fmod((float) $v, 1.0) === 0.0 ? 0 : 1) : $v;
                        };
                        $charted = $t['chart'] !== null && $t['rows'] !== [];
                    @endphp
                    <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900" wire:key="t-{{ $report }}-{{ $loop->index }}" data-test="report-table">
                        <div class="flex items-center justify-between gap-3 border-b border-zinc-100 px-4 py-3 dark:border-zinc-800">
                            <div class="font-medium">{{ $t['title'] }}</div>
                            @if ($charted)<flux:text size="sm">{{ $t['columns'][$t['chart']['value']] }}</flux:text>@endif
                        </div>
                        @if ($charted)
                            <x-report-chart :table="$t" :from="$from" :to="$to" />
                        @endif
                        @php
                            $tableHtml = view()->make('components.report-table-body', ['t' => $t, 'cell' => $cell])->render();
                        @endphp
                        @if ($charted)
                            <details class="group border-t border-zinc-100 dark:border-zinc-800">
                                <summary class="flex cursor-pointer list-none items-center gap-1.5 px-4 py-2.5 text-sm font-medium text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-white">
                                    <flux:icon.chevron-right variant="micro" class="transition group-open:rotate-90" />{{ __('reports.show_table') }}
                                </summary>
                                <div class="overflow-x-auto">{!! $tableHtml !!}</div>
                            </details>
                        @else
                            <div class="overflow-x-auto">{!! $tableHtml !!}</div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    @endif
</section>
