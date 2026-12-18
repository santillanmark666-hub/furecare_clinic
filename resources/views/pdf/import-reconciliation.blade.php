<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<style>body{font-family:DejaVu Sans,sans-serif;font-size:11px}table{width:100%;border-collapse:collapse}th,td{border-bottom:1px solid #ddd;padding:4px;text-align:left}.r{text-align:right}</style></head>
<body>
<h2>Import reconciliation</h2>
<p>Run {{ $run->id }} · {{ $run->mode->value === 'LIVE' ? 'Live import' : 'Dry run' }} · {{ $run->finished_at?->format('j M Y H:i') }}</p>
<table><thead><tr><th>Record type</th><th class="r">In the source</th><th class="r">Imported</th></tr></thead><tbody>
@foreach ($rows as $r)<tr><td>{{ $r[0] }}</td><td class="r">{{ $r[1] }}</td><td class="r">{{ $r[2] }}</td></tr>@endforeach
</tbody></table>
<p><strong>Outstanding balance:</strong> source ₱{{ number_format(($rec['outstandingSource'] ?? 0) / 100, 2) }} · new system ₱{{ number_format(($rec['outstandingNew'] ?? 0) / 100, 2) }}
 — {{ ($rec['matches'] ?? false) ? 'matches' : 'DOES NOT MATCH' }}</p>
<p>Errors: {{ $run->report['errorCount'] ?? 0 }} · Duplicates: {{ count($run->report['duplicates'] ?? []) }} · Orphans: {{ count($run->report['orphans'] ?? []) }}</p>
</body></html>
