@php
    $logoFile = public_path('images/logo-128.png');
    $logoData = is_file($logoFile) ? 'data:image/png;base64,'.base64_encode((string) file_get_contents($logoFile)) : null;
    $lhName = $clinicName ?? ($settings?->clinic_name ?? $branch->name);
    $lhPhone = \App\Support\PhoneNumber::display($settings?->contact_phone ?? $branch->phone);
@endphp
<table style="width: 100%; border-collapse: collapse; border-bottom: 2px solid #d71920; margin-bottom: 12px;">
    <tr>
        @if ($logoData)
            <td style="width: 64px; padding: 0 12px 10px 0; vertical-align: middle;">
                <img src="{{ $logoData }}" alt="" style="width: 60px; height: 60px;">
            </td>
        @endif
        <td style="padding: 0 0 10px 0; vertical-align: middle;">
            <div style="font-size: 16px; font-weight: bold; color: #d71920; line-height: 1.2;">{{ $lhName }}</div>
            <div style="color: #4b5563; margin-top: 3px;">{{ $settings?->address ?? $branch->address }}</div>
            <div style="color: #4b5563;">
                {{ $lhPhone }}
                @if (($showTin ?? false) && $settings?->tin) · {{ __('billing.tin', ['tin' => $settings->tin]) }}@endif
            </div>
        </td>
        @isset($docTitle)
            <td style="padding: 0 0 10px 12px; vertical-align: bottom; text-align: right; white-space: nowrap;">
                <div style="font-size: 18px; font-weight: bold; letter-spacing: 2px; color: #111827;">{{ $docTitle }}</div>
                @if (! empty($docNumber))<div style="font-size: 11px; color: #4b5563; margin-top: 2px;">{{ $docNumber }}</div>@endif
            </td>
        @endisset
    </tr>
</table>
