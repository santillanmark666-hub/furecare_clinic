@props(['table', 'from' => null, 'to' => null])
@php
    use App\Services\Billing\Money;
    use Carbon\CarbonImmutable;

    $spec = $table['chart'];
    $vi = $spec['value'];
    $rows = $table['rows'];
    if (($spec['skipLast'] ?? false) && count($rows) > 1) {
        array_pop($rows); // e.g. the "All vets" total row is not a bar of its own
    }
    $isMoney = in_array($vi, $table['money'], true);
    $isPercent = in_array($vi, $table['percent'], true);
    $fmt = function ($v) use ($isMoney, $isPercent): string {
        if ($isMoney) {
            return Money::format((int) $v);
        }
        $s = number_format((float) $v, fmod((float) $v, 1.0) === 0.0 ? 0 : 1);

        return $isPercent ? $s.'%' : $s;
    };
    $axisFmt = function ($v) use ($isMoney, $isPercent): string {
        if ($isMoney) {
            $p = $v / 100;

            return '₱'.($p >= 1000000 ? round($p / 1000000, 1).'M' : ($p >= 1000 ? round($p / 1000, 1).'k' : number_format($p)));
        }

        return number_format($v).($isPercent ? '%' : '');
    };

    // Points: [label, value, tooltip label]. Days and months with nothing in them still get a (zero) slot, so time reads evenly.
    $points = [];
    if ($spec['type'] === 'time' && $rows !== []) {
        $byKey = collect($rows)->mapWithKeys(fn ($r) => [(string) $r[0] => (float) $r[$vi]]);
        $monthly = strlen((string) $rows[0][0]) === 7;
        $cursor = CarbonImmutable::parse($monthly ? $rows[0][0].'-01' : $rows[0][0]);
        $last = CarbonImmutable::parse($monthly ? end($rows)[0].'-01' : end($rows)[0]);
        // Stretch to the chosen date range (not past today), so quiet days and months show as zero.
        if ($from && $to) {
            $f = CarbonImmutable::parse($from);
            $t = CarbonImmutable::parse(min($to, now()->toDateString()));
            $f = $monthly ? $f->startOfMonth() : $f;
            $t = $monthly ? $t->startOfMonth() : $t;
            if ($f->diffInDays($t) <= 400) {
                $cursor = $cursor->min($f);
                $last = $last->max($t);
            }
        }
        while ($cursor->lte($last) && count($points) < 400) {
            $key = $cursor->format($monthly ? 'Y-m' : 'Y-m-d');
            $points[] = [$cursor->format($monthly ? 'M Y' : 'j M'), $byKey[$key] ?? 0.0, $cursor->format($monthly ? 'F Y' : 'D j M Y')];
            $cursor = $monthly ? $cursor->addMonth() : $cursor->addDay();
        }
    } else {
        foreach ($rows as $r) {
            $points[] = [(string) $r[0], (float) $r[$vi], (string) $r[0]];
        }
    }

    // A round top for the scale: 1, 2, 2.5 or 5 × 10^n.
    $max = max(array_merge([0.0], array_column($points, 1)));
    $top = 1.0;
    if ($max > 0) {
        $mag = 10 ** floor(log10($max));
        foreach ([1, 2, 2.5, 5, 10] as $m) {
            if ($m * $mag >= $max) {
                $top = $m * $mag;
                break;
            }
        }
    }
    $ticks = [0, $top / 4, $top / 2, $top * 3 / 4, $top];
    $n = count($points);
    $labelEvery = max(1, (int) ceil($n / 12));
    $measure = $table['columns'][$vi];
@endphp

@if ($n > 0 && $max > 0)
    <div class="px-4 pt-4 pb-3" data-test="report-chart" role="img" aria-label="{{ $table['title'] }}: {{ $measure }}">
        @if ($spec['type'] === 'time')
            <div class="flex">
                {{-- y axis --}}
                <div class="relative h-52 w-14 shrink-0 text-end text-[11px] text-zinc-400" aria-hidden="true">
                    @foreach ($ticks as $t)
                        <span class="absolute right-2 -translate-y-1/2 tabular-nums" style="bottom: {{ $t / $top * 100 }}%; transform: translateY(50%)">{{ $axisFmt($t) }}</span>
                    @endforeach
                </div>
                <div class="relative h-52 flex-1">
                    @foreach ($ticks as $t)
                        <div class="absolute inset-x-0 border-t {{ $t == 0 ? 'border-zinc-300 dark:border-zinc-600' : 'border-dashed border-zinc-100 dark:border-zinc-800' }}" style="bottom: {{ $t / $top * 100 }}%"></div>
                    @endforeach
                    <div class="absolute inset-0 flex items-end gap-[2px]">
                        @foreach ($points as [$label, $value, $long])
                            <div class="group relative flex h-full min-w-0 flex-1 items-end justify-center rounded-sm hover:bg-zinc-100/70 dark:hover:bg-zinc-800/60">
                                <div class="w-full max-w-10 rounded-t-[4px] bg-[#257de0] dark:bg-[#338ced]" style="height: {{ $value / $top * 100 }}%"></div>
                                <div class="pointer-events-none absolute z-10 hidden -translate-x-1/2 whitespace-nowrap rounded-md bg-zinc-900 px-2 py-1 text-xs text-white shadow-lg group-hover:block dark:bg-white dark:text-zinc-900"
                                     style="left: 50%; bottom: calc({{ $value / $top * 100 }}% + 6px)">
                                    {{ $long }} · <strong>{{ $fmt($value) }}</strong> {{ strtolower($measure) }}
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
            {{-- x axis --}}
            <div class="ms-14 mt-1.5 flex gap-[2px] text-[11px] text-zinc-500" aria-hidden="true">
                @foreach ($points as [$label])
                    <div class="min-w-0 flex-1 text-center whitespace-nowrap">{{ $loop->index % $labelEvery === 0 ? $label : '' }}</div>
                @endforeach
            </div>
        @else
            <div class="space-y-2">
                @foreach ($points as [$label, $value])
                    <div class="grid grid-cols-[minmax(6rem,11rem)_1fr_auto] items-center gap-3 text-sm" title="{{ $label }}: {{ $fmt($value) }}">
                        <div class="truncate text-zinc-600 dark:text-zinc-300">{{ $label }}</div>
                        <div class="h-5 rounded-sm bg-zinc-100 dark:bg-zinc-800">
                            <div class="h-full rounded-e-[4px] bg-[#257de0] dark:bg-[#338ced]" style="width: {{ $value > 0 ? max(0.5, $value / $top * 100) : 0 }}%"></div>
                        </div>
                        <div class="min-w-16 text-end font-medium tabular-nums text-zinc-800 dark:text-zinc-100">{{ $fmt($value) }}</div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
@endif
