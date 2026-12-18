@php
    use App\Services\Inventory\Stock;
    $pet = $visit->pet;
    $clinicName = $settings?->clinic_name ?? $branch->name;
    $vitals = array_filter([
        __('records.fields.weight_kg') => $visit->weight_kg !== null ? Stock::fmt((string) $visit->weight_kg) : null,
        __('records.fields.temperature_c') => $visit->temperature_c !== null ? (string) (float) $visit->temperature_c : null,
        __('records.fields.heart_rate') => $visit->heart_rate,
        __('records.fields.respiratory_rate') => $visit->respiratory_rate,
        __('records.fields.follow_up_date') => $visit->follow_up_date?->format('j M Y'),
    ], fn ($v) => $v !== null && $v !== '');
    $soap = array_filter(['subjective', 'objective', 'assessment', 'plan'], fn ($f) => filled($visit->{$f}));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 14mm 14mm 16mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1f2937; }
    table { width: 100%; border-collapse: collapse; }
    .demo { color: #b91c1c; text-align: center; font-weight: bold; margin: 0 0 8px; }
    .info td { padding: 2px 4px; vertical-align: top; }
    .info td.k { color: #6b7280; width: 15%; }
    .alert { margin-top: 6px; padding: 5px 8px; border: 1px solid #fca5a5; background: #fef2f2; color: #991b1b; }
    h2 { font-size: 11px; text-transform: uppercase; letter-spacing: .6px; color: #b91419; border-bottom: 1px solid #f5b5b5; padding-bottom: 3px; margin: 14px 0 6px; }
    .grid td { padding: 4px 6px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    .grid th { padding: 4px 6px; text-align: left; background: #fdecec; color: #7f1d1d; font-size: 8.5px; text-transform: uppercase; }
    .grid .r { text-align: right; }
    .vital { display: inline-block; margin: 0 14px 4px 0; }
    .vital span { color: #6b7280; }
    .soap-k { font-weight: bold; margin-top: 5px; }
    .muted { color: #6b7280; }
    .flag { color: #b91c1c; font-weight: bold; }
    .rx { padding: 5px 0; border-bottom: 1px solid #e5e7eb; }
    .rx-name { font-weight: bold; font-size: 10.5px; }
    .addendum { margin: 4px 0; padding: 4px 8px; border-left: 3px solid #f59e0b; background: #fffbeb; }
    .sign { margin-top: 28px; width: 45%; margin-left: 55%; border-top: 1px solid #374151; text-align: center; padding-top: 3px; }
    .foot { position: fixed; bottom: -10mm; left: 0; right: 0; font-size: 8px; color: #9ca3af; text-align: center; }
</style>
</head>
<body>
    @include('pdf._letterhead', ['docTitle' => strtoupper(__('records.summary.title')), 'docNumber' => $visit->started_at->format('j M Y')])
    @unless (app()->isProduction())
        <p class="demo">DEMO — NOT A REAL MEDICAL RECORD</p>
    @endunless

    <table class="info">
        <tr>
            <td class="k">{{ __('records.summary.patient') }}</td>
            <td><strong>{{ $pet->name }}</strong> · {{ $pet->speciesLabel() }}{{ $pet->breed ? ', '.$pet->breed : '' }}{{ $pet->ageLabel() ? ' · '.$pet->ageLabel() : '' }}</td>
            <td class="k">{{ __('records.summary.owner') }}</td>
            <td>{{ $pet->owner->full_name }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('records.summary.date') }}</td>
            <td>{{ $visit->started_at->format('j M Y, H:i') }}</td>
            <td class="k">{{ __('records.summary.vet') }}</td>
            <td>{{ $visit->vet->name ?? '—' }}</td>
        </tr>
        <tr>
            <td class="k">{{ __('records.fields.reason') }}</td>
            <td>{{ $visit->reason ?: '—' }}</td>
            <td class="k">{{ __('records.summary.status') }}</td>
            <td>{{ __('records.visit_status.'.$visit->status->value) }}{{ $visit->signed_at ? ' · '.__('records.signed_by', ['name' => $visit->signedBy->name ?? '—', 'date' => $visit->signed_at->format('j M Y H:i')]) : '' }}</td>
        </tr>
    </table>
    @if ($pet->allergies || $pet->alerts)
        <div class="alert">
            @if ($pet->allergies)<strong>{{ __('owners.pet.allergies') }}:</strong> {{ $pet->allergies }} @endif
            @if ($pet->alerts)<strong>{{ __('records.alerts') }}:</strong> {{ $pet->alerts }}@endif
        </div>
    @endif

    @if ($showNotes)
        @if ($vitals)
            <h2>{{ __('records.vitals') }}</h2>
            @foreach ($vitals as $label => $value)
                <span class="vital"><span>{{ $label }}:</span> <strong>{{ $value }}</strong></span>
            @endforeach
        @endif

        @if ($soap)
            <h2>{{ __('records.soap') }}</h2>
            @foreach ($soap as $field)
                <div class="soap-k">{{ __('records.fields.'.$field) }}</div>
                <div>{!! nl2br(e($visit->{$field})) !!}</div>
            @endforeach
        @endif

        @if ($visit->diagnoses->isNotEmpty() || $visit->procedures->isNotEmpty())
            <table style="margin-top: 4px;"><tr>
                @if ($visit->diagnoses->isNotEmpty())
                    <td style="vertical-align: top; width: 50%; padding-right: 10px;">
                        <h2>{{ __('records.diagnoses') }}</h2>
                        @foreach ($visit->diagnoses as $d)<div>• {{ $d->text }}</div>@endforeach
                    </td>
                @endif
                @if ($visit->procedures->isNotEmpty())
                    <td style="vertical-align: top;">
                        <h2>{{ __('records.procedures') }}</h2>
                        @foreach ($visit->procedures as $p)<div>• {{ $p->serviceType->name ?? '—' }} × {{ $p->quantity }}{{ $p->notes ? ' – '.$p->notes : '' }}</div>@endforeach
                    </td>
                @endif
            </tr></table>
        @endif
    @else
        <p class="muted" style="margin-top: 10px;">{{ __('records.summary.notes_hidden') }}</p>
    @endif

    @if ($showCare && $visit->careRecords->isNotEmpty())
        <h2>{{ __('records.summary.care') }}</h2>
        <table class="grid">
            @foreach ($visit->careRecords as $care)
                <tr>
                    <td><strong>{{ $care->vaccineProduct->name ?? __('records.care_kind.'.$care->kind->value) }}</strong></td>
                    <td>{{ $care->given_at->format('j M Y') }}</td>
                    <td>{{ $care->lot_number ? __('care.lot').' '.$care->lot_number : '' }}</td>
                    <td class="r">{{ $care->next_due_date ? __('records.summary.next_due', ['date' => $care->next_due_date->format('j M Y')]) : '' }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($showRx && $visit->prescriptions->isNotEmpty())
        <h2>{{ __('inventory.rx.title') }}</h2>
        @foreach ($visit->prescriptions as $rx)
            <div class="rx">
                <div class="rx-name">{{ $rx->item->name }}</div>
                <div>{{ Stock::fmt((string) $rx->dose) }} {{ $rx->dose_unit }} · {{ $rx->frequency }}{{ $rx->route ? ' · '.$rx->route : '' }}{{ $rx->duration_days ? ' · '.__('inventory.rx.for_days', ['days' => $rx->duration_days]) : '' }} · {{ __('inventory.rx.quantity') }}: {{ Stock::fmt((string) $rx->quantity) }} {{ $rx->item->unit }}</div>
                @if ($rx->instructions)<div class="muted">{!! nl2br(e($rx->instructions)) !!}</div>@endif
            </div>
        @endforeach
    @endif

    @if ($showLabs && $visit->labPanels->isNotEmpty())
        <h2>{{ __('records.labs.title') }}</h2>
        @foreach ($visit->labPanels as $panel)
            <div style="font-weight: bold; margin: 6px 0 3px;">{{ $panel->template->name ?? __('records.lab') }} · {{ $panel->result_date->format('j M Y') }}</div>
            <table class="grid">
                <tr><th>{{ __('records.labs.test') }}</th><th class="r">{{ __('records.labs.value') }}</th><th>{{ __('records.labs.unit') }}</th><th>{{ __('records.labs.range') }}</th><th></th></tr>
                @foreach ($panel->results as $r)
                    <tr>
                        <td>{{ $r->test_name }}</td>
                        <td class="r {{ $r->abnormal && $r->abnormal->value !== 'NORMAL' ? 'flag' : '' }}">{{ $r->value }}</td>
                        <td class="muted">{{ $r->unit }}</td>
                        <td class="muted">{{ $r->reference_low !== null || $r->reference_high !== null ? (float) $r->reference_low.' – '.(float) $r->reference_high : '' }}</td>
                        <td class="{{ $r->abnormal && $r->abnormal->value !== 'NORMAL' ? 'flag' : 'muted' }}">{{ $r->abnormal ? __('records.labs.flags.'.$r->abnormal->value) : '' }}</td>
                    </tr>
                @endforeach
            </table>
            @if ($panel->notes)<div class="muted" style="margin-top: 3px;">{{ $panel->notes }}</div>@endif
        @endforeach
    @endif

    @if ($showFiles && $visit->attachments->isNotEmpty())
        <h2>{{ __('records.summary.files') }}</h2>
        @foreach ($visit->attachments as $a)
            <div>• {{ $a->title }} <span class="muted">· {{ __('records.attachment_type.'.$a->type->value) }}{{ $a->document_date ? ' · '.$a->document_date->format('j M Y') : '' }}</span></div>
        @endforeach
    @endif

    @if ($showNotes && $visit->addenda->isNotEmpty())
        <h2>{{ __('records.addenda') }}</h2>
        @foreach ($visit->addenda as $ad)
            <div class="addendum">
                <div class="muted" style="font-size: 8.5px;">{{ $ad->author->name ?? '—' }} · {{ $ad->getAttribute('created_at')?->format('j M Y H:i') }}</div>
                {!! nl2br(e($ad->text)) !!}
            </div>
        @endforeach
    @endif

    <div class="sign">{{ $visit->vet->name ?? '' }}<br>{{ __('inventory.rx.signature') }}</div>
    <div class="foot">{{ __('records.summary.printed', ['date' => now()->format('j M Y H:i'), 'name' => $printedBy]) }}</div>
</body>
</html>
