{{-- One report table; $cell formats a value (money, percent, dates). --}}
<table class="w-full text-sm">
    <thead class="bg-zinc-50 text-xs uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/60">
        <tr>@foreach ($t['columns'] as $c)<th scope="col" class="px-4 py-2 whitespace-nowrap {{ $loop->first ? 'text-start' : 'text-end' }}">{{ $c }}</th>@endforeach</tr>
    </thead>
    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
        @forelse ($t['rows'] as $row)
            <tr class="{{ ($t['chart']['skipLast'] ?? false) && $loop->last ? 'bg-zinc-50 font-semibold dark:bg-zinc-800/40' : '' }}">
                @foreach ($row as $i => $value)
                    <td class="px-4 py-2 tabular-nums {{ $loop->first ? 'text-start' : 'text-end' }}">{{ $cell($row, $i) }}</td>
                @endforeach
            </tr>
        @empty
            <tr><td class="px-4 py-6 text-center text-zinc-400" colspan="{{ count($t['columns']) }}">{{ __('reports.empty') }}</td></tr>
        @endforelse
    </tbody>
</table>
