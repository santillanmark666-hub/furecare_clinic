@props(['weights'])
{{-- Simple line chart of a pet's weights (SPEC 6.1). Plain SVG, no chart library. --}}
@php
    $points = collect($weights)->sortBy('recorded_at')->values()->map(fn ($w) => [
        'x' => $w->recorded_at->getTimestamp(),
        'y' => (float) $w->weight_kg,
        'date' => $w->recorded_at->format('j M Y'),
    ]);
    $width = 600; $height = 200; $padL = 44; $padR = 16; $padT = 16; $padB = 28;
    $minX = $points->min('x'); $maxX = $points->max('x');
    $minY = $points->min('y'); $maxY = $points->max('y');
    $spanY = max($maxY - $minY, max($maxY * 0.1, 0.5));
    $lowY = max(0, $minY - $spanY * 0.15); $highY = $maxY + $spanY * 0.15;
    $sx = fn ($x) => $padL + ($maxX === $minX ? 0.5 : ($x - $minX) / ($maxX - $minX)) * ($width - $padL - $padR);
    $sy = fn ($y) => $padT + (1 - ($y - $lowY) / ($highY - $lowY)) * ($height - $padT - $padB);
    $path = $points->map(fn ($p) => round($sx($p['x']), 1).','.round($sy($p['y']), 1))->implode(' ');
    $ticks = collect([$lowY, ($lowY + $highY) / 2, $highY]);
    $fmt = fn ($v) => rtrim(rtrim(number_format($v, 1), '0'), '.');
@endphp
<figure class="w-full">
    <svg viewBox="0 0 {{ $width }} {{ $height }}" class="h-auto w-full text-zinc-400" role="img"
         aria-label="{{ __('owners.weight.chart') }}: {{ $points->map(fn ($p) => $p['date'].' '.$fmt($p['y']).' kg')->implode(', ') }}">
        @foreach ($ticks as $t)
            <line x1="{{ $padL }}" x2="{{ $width - $padR }}" y1="{{ $sy($t) }}" y2="{{ $sy($t) }}" stroke="currentColor" stroke-opacity="0.25" stroke-dasharray="3 3" />
            <text x="{{ $padL - 6 }}" y="{{ $sy($t) + 4 }}" text-anchor="end" font-size="11" fill="currentColor">{{ $fmt($t) }}</text>
        @endforeach
        <polyline points="{{ $path }}" fill="none" stroke="#0f766e" stroke-width="2.5" stroke-linejoin="round" stroke-linecap="round" />
        @foreach ($points as $p)
            <circle cx="{{ $sx($p['x']) }}" cy="{{ $sy($p['y']) }}" r="3.5" fill="#0f766e"><title>{{ $p['date'] }}: {{ $fmt($p['y']) }} kg</title></circle>
        @endforeach
        <text x="{{ $padL }}" y="{{ $height - 8 }}" font-size="11" fill="currentColor">{{ $points->first()['date'] }}</text>
        <text x="{{ $width - $padR }}" y="{{ $height - 8 }}" font-size="11" text-anchor="end" fill="currentColor">{{ $points->last()['date'] }}</text>
    </svg>
    <figcaption class="sr-only">{{ __('owners.weight.chart') }}</figcaption>
</figure>
