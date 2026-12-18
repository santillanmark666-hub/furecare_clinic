@php
    $clinicName = $settings?->clinic_name ?? $branch->name;
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 28mm 20mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #1f2937; }
    .head { border-bottom: 2px solid #d71920; padding-bottom: 8px; margin-bottom: 14px; }
    .clinic { font-size: 18px; font-weight: bold; color: #d71920; }
    h1 { font-size: 16px; text-align: center; letter-spacing: 1px; text-transform: uppercase; margin: 14px 0; }
    table { width: 100%; border-collapse: collapse; }
    .info td { padding: 3px 4px; vertical-align: top; }
    .info td.k { color: #6b7280; width: 22%; }
    .list { margin-top: 14px; }
    .list th { background: #fdecec; text-align: left; padding: 6px 4px; border-bottom: 1px solid #f5b5b5; font-size: 10px; }
    .list td { padding: 6px 4px; border-bottom: 1px solid #e5e7eb; }
    .sign { margin-top: 50px; width: 45%; margin-left: 55%; border-top: 1px solid #374151; text-align: center; padding-top: 4px; }
    .foot { position: fixed; bottom: -14mm; left: 0; right: 0; font-size: 9px; color: #9ca3af; text-align: center; }
    .demo { color: #b91c1c; text-align: center; font-weight: bold; }
</style>
</head>
<body>
    @include('pdf._letterhead')

    @unless (app()->isProduction())
        <p class="demo">DEMO — NOT A VALID CERTIFICATE</p>
    @endunless

    <h1>{{ __('care.cert.heading') }}</h1>

    <table class="info">
        <tr><td class="k">{{ __('care.cert.pet') }}</td><td><strong>{{ $pet->name }}</strong></td>
            <td class="k">{{ __('care.cert.owner') }}</td><td>{{ $pet->owner->full_name }}</td></tr>
        <tr><td class="k">{{ __('care.cert.species_breed') }}</td><td>{{ ucfirst(strtolower($pet->species->value)) }}{{ $pet->breed ? ', '.$pet->breed : '' }}</td>
            <td class="k">{{ __('care.cert.sex') }}</td><td>{{ ucfirst(strtolower(str_replace('_', ' ', $pet->sex->value ?? (string) $pet->sex))) }}</td></tr>
        <tr><td class="k">{{ __('care.cert.dob') }}</td><td>{{ $pet->date_of_birth?->format('j M Y') ?? '—' }}{{ $pet->date_of_birth_estimated ? ' (est.)' : '' }}</td>
            <td class="k">{{ __('care.cert.microchip') }}</td><td>{{ $pet->microchip_number ?? '—' }}</td></tr>
    </table>

    <table class="list">
        <thead>
            <tr>
                <th>{{ __('care.cert.vaccine') }}</th>
                <th>{{ __('care.cert.lot') }}</th>
                <th>{{ __('care.cert.given') }}</th>
                <th>{{ __('care.cert.next') }}</th>
                <th>{{ __('care.cert.vet') }}</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($records as $r)
                <tr>
                    <td>{{ $r->vaccineProduct->name ?? __('records.care_kind.VACCINE') }}{{ $r->vaccineProduct?->manufacturer ? ' ('.$r->vaccineProduct->manufacturer.')' : '' }}</td>
                    <td>{{ $r->lot_number ?? '—' }}</td>
                    <td>{{ $r->given_at->format('j M Y') }}</td>
                    <td>{{ $r->next_due_date?->format('j M Y') ?? '—' }}</td>
                    <td>{{ $r->givenBy->name ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="5">—</td></tr>
            @endforelse
        </tbody>
    </table>

    <div class="sign">
        {{ $vet->name ?? '' }}<br>
        {{ __('care.cert.signature') }}
    </div>

    <div class="foot">{{ __('care.cert.issued', ['date' => now()->format('j M Y')]) }} · {{ $clinicName }}</div>
</body>
</html>
