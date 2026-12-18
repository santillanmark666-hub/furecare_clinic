<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Models\ControlledDrugLog;
use App\Services\AccessLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV export of the controlled drug log for a date range; the export is logged (SPEC 6.6). */
class ControlledDrugLogExportController extends Controller
{
    public function __invoke(Request $request, AccessLogger $accessLog): StreamedResponse
    {
        Gate::authorize('controlled-log.export');
        $data = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'item' => ['nullable', 'string', 'max:26'],
        ]);

        $accessLog->log(AccessAction::EXPORT, 'ControlledDrugLog', details: array_filter($data));

        return response()->streamDownload(function () use ($data): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['at', 'item', 'lot', 'quantity', 'balance_after', 'pet', 'visit_id', 'used_by', 'reason'], escape: '');

            ControlledDrugLog::query()
                ->with(['item', 'batch', 'pet', 'usedBy'])
                ->when($data['from'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
                ->when($data['to'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
                ->when($data['item'] ?? null, fn ($q, $v) => $q->where('item_id', $v))
                ->orderBy('created_at')
                ->orderBy('id')
                ->chunk(1000, function ($rows) use ($out): void {
                    foreach ($rows as $row) {
                        /** @var ControlledDrugLog $row */
                        fputcsv($out, [
                            $row->getAttribute('created_at')?->format('Y-m-d H:i:s'),
                            $row->item->name ?? '',
                            $row->batch->lot_number ?? '',
                            $row->quantity,
                            $row->balance_after,
                            $row->pet->name ?? '',
                            $row->visit_id,
                            $row->usedBy->name ?? '',
                            $row->reason,
                        ], escape: '');
                    }
                });
            fclose($out);
        }, 'controlled-drug-log-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv', 'Cache-Control' => 'no-store']);
    }
}
