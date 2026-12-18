@php
    use App\Services\Billing\Money;
    use App\Services\Inventory\Stock;
    $refunded = (int) $payment->refunds->sum('amount');
@endphp
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"></head>
<body>
    @include('pdf._billing-head')

    <h1>{{ __('billing.acknowledgement') }}</h1>
    <table class="info">
        <tr><td class="k">{{ __('billing.date') }}</td><td>{{ $payment->paid_at->format('j M Y H:i') }}</td></tr>
        <tr><td class="k">{{ __('billing.invoice') }}</td><td>{{ $invoice->number }}</td></tr>
        <tr><td class="k">{{ __('billing.owner') }}</td><td>{{ $invoice->owner->full_name }}{{ $invoice->pet ? ' · '.$invoice->pet->name : '' }}</td></tr>
        <tr><td class="k">{{ __('billing.method') }}</td><td>{{ __('billing.methods.'.$payment->method->value) }}{{ $payment->reference ? ' · '.$payment->reference : '' }}</td></tr>
        <tr><td class="k">{{ __('billing.amount') }}</td><td><strong>{{ Money::format($payment->amount) }}</strong>{{ $refunded ? ' ('.__('billing.refunds').': -'.Money::format($refunded).')' : '' }}</td></tr>
    </table>

    <table class="lines">
        <thead><tr><th>{{ __('billing.description') }}</th><th class="c">{{ __('billing.qty') }}</th><th class="r">{{ __('billing.line_total') }}</th></tr></thead>
        <tbody>
            @foreach ($invoice->lines as $l)
                <tr><td>{{ $l->description }}</td><td class="c">{{ Stock::fmt((string) $l->quantity) }}</td><td class="r">{{ Money::format($l->line_total) }}</td></tr>
            @endforeach
        </tbody>
    </table>
    <table class="totals">
        <tr class="grand"><td>{{ __('billing.total') }}</td><td class="r">{{ Money::format($invoice->total) }}</td></tr>
        @if ($settings?->vat_registered)<tr><td>{{ __('billing.vat', ['rate' => rtrim(rtrim((string) $settings->vat_rate, '0'), '.')]) }}</td><td class="r">{{ Money::format($invoice->vat_amount) }}</td></tr>@endif
        <tr class="due"><td>{{ __('billing.balance') }}</td><td class="r">{{ Money::format($invoice->balance) }}</td></tr>
    </table>

    <p class="note">{{ __('billing.received_by', ['name' => $payment->receivedBy->name ?? '']) }}</p>
    <p class="note"><strong>{{ __('billing.not_official') }}</strong> {{ $settings?->receipt_footer }}</p>
</body>
</html>
