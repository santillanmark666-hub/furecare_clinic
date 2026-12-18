<style>
    @page { margin: 14mm 14mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10.5px; color: #1f2937; }
    h1 { font-size: 13px; letter-spacing: 1px; margin: 8px 0; }
    table { width: 100%; border-collapse: collapse; }
    .info { margin-top: 4px; }
    .info td { padding: 3px 4px; vertical-align: top; }
    .info td.k { color: #6b7280; width: 16%; }
    .lines { margin-top: 14px; }
    .lines th { text-align: left; padding: 6px 6px; background: #fdecec; color: #7f1d1d; border-bottom: 1px solid #f5b5b5; font-size: 9.5px; text-transform: uppercase; letter-spacing: .5px; }
    .lines td { padding: 6px; border-bottom: 1px solid #e5e7eb; }
    .lines th.r, .lines td.r, .r { text-align: right; }
    .lines th.c, .lines td.c { text-align: center; }
    .totals { width: 46%; margin-left: 54%; margin-top: 10px; }
    .totals td { padding: 3px 6px; }
    .totals tr.grand td { font-weight: bold; font-size: 12px; border-top: 1px solid #374151; padding-top: 5px; }
    .totals tr.due td { font-weight: bold; background: #fdecec; color: #b91419; padding: 6px; }
    .note { margin-top: 18px; font-size: 9px; color: #6b7280; }
    .demo { color: #b91c1c; text-align: center; font-weight: bold; margin: 0 0 8px; }
    .void { color: #b91c1c; font-size: 20px; font-weight: bold; text-align: center; border: 3px solid #b91c1c; padding: 4px; margin: 6px 0; }
</style>
@include('pdf._letterhead', ['showTin' => true])
@unless (app()->isProduction())
    <p class="demo">DEMO — NOT A REAL DOCUMENT</p>
@endunless
