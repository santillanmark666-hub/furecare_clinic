@php
    use App\Services\Billing\Money;
    use App\Services\Inventory\Stock;
    $hasDiscount = $invoice->lines->contains(fn ($l) => (int) $l->discount > 0);
@endphp
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"></head>
<body>
    @include('pdf._billing-head', [
        'docTitle' => strtoupper(__('billing.invoice')),
        'docNumber' => $invoice->number ?? '('.__('billing.draft').')',
    ])

    @if ($invoice->status->value === 'VOID')
        <div class="void">VOID — {{ $invoice->void_reason }}</div>
    @endif

    <table class="info">
        <tr><td class="k">{{ __('billing.date') }}</td><td>{{ ($invoice->issued_at ?? $invoice->getAttribute('created_at'))?->format('j M Y H:i') }}</td>
            <td class="k">{{ __('billing.status') }}</td><td>{{ __('billing.statuses.'.$invoice->status->value) }}</td></tr>
        <tr><td class="k">{{ __('billing.owner') }}</td><td><strong>{{ $invoice->owner->full_name }}</strong></td>
            <td class="k">{{ __('billing.pet') }}</td><td>{{ $invoice->pet->name ?? '—' }}</td></tr>
    </table>

    <table class="lines">
        <thead><tr>
            <th>{{ __('billing.description') }}</th>
            <th class="c" style="width: 10%;">{{ __('billing.qty') }}</th>
            <th class="r" style="width: 18%;">{{ __('billing.unit_price') }}</th>
            @if ($hasDiscount)<th class="r" style="width: 15%;">{{ __('billing.discount') }}</th>@endif
            <th class="r" style="width: 18%;">{{ __('billing.line_total') }}</th>
        </tr></thead>
        <tbody>
            @foreach ($invoice->lines as $l)
                <tr>
                    <td>{{ $l->description }}</td>
                    <td class="c">{{ Stock::fmt((string) $l->quantity) }}</td>
                    <td class="r">{{ Money::format($l->unit_price) }}</td>
                    @if ($hasDiscount)<td class="r">{{ $l->discount ? '-'.Money::format($l->discount) : '—' }}</td>@endif
                    <td class="r">{{ Money::format($l->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td>{{ __('billing.subtotal') }}</td><td class="r">{{ Money::format($invoice->subtotal) }}</td></tr>
        @if ($invoice->discount_total)<tr><td>{{ __('billing.discount_total') }}</td><td class="r">-{{ Money::format($invoice->discount_total) }}</td></tr>@endif
        <tr class="grand"><td>{{ __('billing.total') }}</td><td class="r">{{ Money::format($invoice->total) }}</td></tr>
        @if ($settings?->vat_registered)<tr><td>{{ __('billing.vat', ['rate' => rtrim(rtrim((string) $settings->vat_rate, '0'), '.')]) }}</td><td class="r">{{ Money::format($invoice->vat_amount) }}</td></tr>@endif
        <tr><td>{{ __('billing.paid') }}</td><td class="r">{{ Money::format($invoice->amount_paid) }}</td></tr>
        <tr class="due"><td>{{ __('billing.balance') }}</td><td class="r">{{ Money::format($invoice->balance) }}</td></tr>
    </table>

    <p class="note">{{ $settings?->receipt_footer ?? __('billing.not_official') }}</p>
</body>
</html>
