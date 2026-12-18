@php
    use App\Services\Inventory\Stock;
    $clinicName = $settings?->clinic_name ?? $branch->name;
    $pet = $rx->pet;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 14mm 12mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; }
    .head { border-bottom: 2px solid #d71920; padding-bottom: 6px; margin-bottom: 10px; }
    .clinic { font-size: 15px; font-weight: bold; color: #d71920; }
    h1 { font-size: 13px; text-transform: uppercase; letter-spacing: 1px; margin: 8px 0; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 2px 3px; vertical-align: top; }
    td.k { color: #6b7280; width: 26%; }
    .rx { margin-top: 10px; padding: 8px; border: 1px solid #f5b5b5; background: #fdecec; }
    .drug { font-size: 13px; font-weight: bold; }
    .instructions { margin-top: 12px; padding: 8px; border: 1px dashed #9ca3af; }
    .sign { margin-top: 36px; width: 55%; margin-left: 45%; border-top: 1px solid #374151; text-align: center; padding-top: 3px; }
    .demo { color: #b91c1c; text-align: center; font-weight: bold; }
</style>
</head>
<body>
    @include('pdf._letterhead')
    @unless (app()->isProduction())
        <p class="demo">DEMO — NOT A VALID PRESCRIPTION</p>
    @endunless

    <h1>{{ __('inventory.rx.heading') }}</h1>
    <table>
        <tr><td class="k">{{ __('inventory.rx.patient') }}</td><td><strong>{{ $pet->name }}</strong> · {{ ucfirst(strtolower($pet->species->value)) }}{{ $pet->breed ? ', '.$pet->breed : '' }}</td></tr>
        <tr><td class="k">{{ __('inventory.rx.owner') }}</td><td>{{ $pet->owner->full_name }}</td></tr>
        <tr><td class="k">{{ __('inventory.rx.weight') }}</td><td>{{ $rx->weight_used_kg !== null ? Stock::fmt((string) $rx->weight_used_kg).' kg' : '—' }}</td></tr>
        <tr><td class="k">{{ __('inventory.when') }}</td><td>{{ $rx->getAttribute('created_at')?->format('j M Y') }}</td></tr>
    </table>

    <div class="rx">
        <div class="drug">{{ $rx->item->name }}{{ $rx->item->strength_value !== null ? ' '.Stock::fmt((string) $rx->item->strength_value).' '.$rx->item->strength_unit : '' }}</div>
        <div>{{ __('inventory.rx.dose') }}: {{ Stock::fmt((string) $rx->dose) }} {{ $rx->dose_unit }} · {{ $rx->frequency }}{{ $rx->route ? ' · '.$rx->route : '' }}{{ $rx->duration_days ? ' · '.__('inventory.rx.for_days', ['days' => $rx->duration_days]) : '' }}</div>
        <div>{{ __('inventory.rx.quantity') }}: {{ Stock::fmt((string) $rx->quantity) }} {{ $rx->item->unit }}</div>
    </div>

    <div class="instructions">
        <strong>{{ __('inventory.rx.owner_instructions', ['pet' => $pet->name]) }}</strong><br>
        {{ __('inventory.rx.give', ['dose' => Stock::fmt((string) $rx->dose), 'unit' => $rx->dose_unit, 'frequency' => strtolower($rx->frequency)]) }}{{ $rx->duration_days ? ' '.__('inventory.rx.for_days', ['days' => $rx->duration_days]) : '' }}.
        @if ($rx->instructions)
            <br>{!! nl2br(e($rx->instructions)) !!}
        @endif
    </div>

    <div class="sign">
        {{ $rx->vet->name ?? '' }}<br>{{ __('inventory.rx.signature') }}
    </div>
</body>
</html>
