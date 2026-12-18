<?php

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Refund;
use App\Services\Billing\Money;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/* End-of-day summary (SPEC 6.7): payments and refunds by method for the cash count. */
new #[Title('End of day')] class extends Component {
    #[Url]
    public string $date = '';

    public function mount(): void
    {
        $this->authorize('billing.take-payment');
        $this->date = $this->date ?: today()->toDateString();
    }

    /** @return array{rows: array<string, array{count: int, received: int, refunded: int}>, invoices: int, invoiced: int} */
    #[Computed]
    public function summary(): array
    {
        $day = CarbonImmutable::parse($this->date);
        $range = [$day->startOfDay(), $day->endOfDay()];

        $rows = [];
        foreach (PaymentMethod::cases() as $m) {
            $rows[$m->value] = ['count' => 0, 'received' => 0, 'refunded' => 0];
        }
        Payment::query()->whereBetween('paid_at', $range)->whereNull('import_run_id')
            ->selectRaw('method, COUNT(*) as c, SUM(amount) as s')->groupBy('method')->get()
            ->each(function ($r) use (&$rows): void {
                $method = $r->getRawOriginal('method');
                $rows[$method]['count'] = (int) $r->getAttribute('c');
                $rows[$method]['received'] = (int) $r->getAttribute('s');
            });
        Refund::query()->whereBetween('refunded_at', $range)->with('payment:id,method')->get()
            ->each(function (Refund $r) use (&$rows): void {
                $rows[$r->payment->method->value]['refunded'] += $r->amount;
            });

        $finalised = Invoice::query()->whereBetween('issued_at', $range)->where('status', '!=', InvoiceStatus::VOID)->where('imported', false);

        return ['rows' => $rows, 'invoices' => (clone $finalised)->count(), 'invoiced' => (int) $finalised->sum('total')];
    }
}; ?>

@php($s = $this->summary)

<section class="w-full max-w-3xl space-y-6">
    <x-back-link :href="route('billing.index')" :to="__('vet.nav.billing')" class="-mb-3" />
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <flux:heading size="xl">{{ __('billing.eod_title') }}</flux:heading>
            <flux:text size="sm">{{ __('billing.eod_hint') }}</flux:text>
        </div>
        <div class="flex items-end gap-2">
            <flux:input wire:model.live="date" type="date" size="sm" />
            <flux:button size="sm" icon="printer" onclick="window.print()">{{ __('billing.eod_print') }}</flux:button>
        </div>
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <table class="w-full text-sm" data-test="eod">
            <thead class="border-b border-zinc-200 text-xs text-zinc-500 dark:border-zinc-700">
                <tr>
                    <th class="px-3 py-2 text-start">{{ __('billing.eod_method') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('billing.eod_count') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('billing.eod_received') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('billing.eod_refunded') }}</th>
                    <th class="px-3 py-2 text-end">{{ __('billing.eod_net') }}</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @foreach ($s['rows'] as $method => $r)
                    <tr>
                        <td class="px-3 py-2 {{ $method === 'CASH' ? 'font-semibold' : '' }}">{{ __('billing.methods.'.$method) }}</td>
                        <td class="px-3 py-2 text-end tabular-nums">{{ $r['count'] }}</td>
                        <td class="px-3 py-2 text-end tabular-nums">{{ Money::format($r['received']) }}</td>
                        <td class="px-3 py-2 text-end tabular-nums">{{ $r['refunded'] ? '-'.Money::format($r['refunded']) : '' }}</td>
                        <td class="px-3 py-2 text-end tabular-nums {{ $method === 'CASH' ? 'font-semibold' : '' }}">{{ Money::format($r['received'] - $r['refunded']) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="border-t border-zinc-300 font-semibold dark:border-zinc-600">
                <tr>
                    <td class="px-3 py-2">{{ __('billing.eod_total') }}</td>
                    <td class="px-3 py-2 text-end tabular-nums">{{ array_sum(array_column($s['rows'], 'count')) }}</td>
                    <td class="px-3 py-2 text-end tabular-nums">{{ Money::format(array_sum(array_column($s['rows'], 'received'))) }}</td>
                    <td class="px-3 py-2 text-end tabular-nums">-{{ Money::format(array_sum(array_column($s['rows'], 'refunded'))) }}</td>
                    <td class="px-3 py-2 text-end tabular-nums">{{ Money::format(array_sum(array_column($s['rows'], 'received')) - array_sum(array_column($s['rows'], 'refunded'))) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
    <flux:text>{{ __('billing.eod_invoices', ['count' => $s['invoices'], 'total' => Money::format($s['invoiced'])]) }}</flux:text>
</section>
