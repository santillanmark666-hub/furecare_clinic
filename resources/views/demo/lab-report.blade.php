{{-- Fake PDF lab report used only by DemoMedicalSeeder. --}}
<!DOCTYPE html>
<html><head><meta charset="utf-8"><style>
body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #222; }
h1 { font-size: 16px; margin: 0 0 4px; } .muted { color: #777; }
table { width: 100%; border-collapse: collapse; margin-top: 12px; } th, td { border-bottom: 1px solid #ddd; padding: 4px; text-align: left; }
.stamp { margin-top: 20px; padding: 6px; border: 2px solid #c00; color: #c00; display: inline-block; font-weight: bold; }
</style></head><body>
<h1>Demo Veterinary Laboratory</h1>
<div class="muted">Sample report for testing only. Not a real laboratory.</div>
<p>Patient: <strong>{{ $visit->pet->name }}</strong> ({{ $visit->pet->speciesLabel() }}) · Owner: {{ $visit->pet->owner->full_name }}<br>
Sample date: {{ $visit->started_at->format('j F Y') }}</p>
@forelse ($visit->labPanels as $panel)
    <strong>{{ $panel->template->name ?? 'Panel' }}</strong>
    <table><tr><th>Test</th><th>Result</th><th>Unit</th><th>Range</th></tr>
    @foreach ($panel->results as $r)
        <tr><td>{{ $r->test_name }}</td><td>{{ $r->value }}</td><td>{{ $r->unit }}</td><td>{{ (float) $r->reference_low }} – {{ (float) $r->reference_high }}</td></tr>
    @endforeach
    </table>
@empty
    <p>Fecal examination: no parasite eggs seen. Skin scraping: negative for mites.</p>
@endforelse
<div class="stamp">DEMO – FAKE DATA</div>
</body></html>
