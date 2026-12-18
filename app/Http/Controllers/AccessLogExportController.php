<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Models\AccessLog;
use App\Services\AccessLogger;
use App\Support\AccessLogFilters;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV export of the filtered access log. The export itself is logged (SPEC 6.8). */
class AccessLogExportController extends Controller
{
    public function __invoke(Request $request, AccessLogger $accessLog): StreamedResponse
    {
        Gate::authorize('export', AccessLog::class);

        $filters = AccessLogFilters::fromArray($request->query());
        $accessLog->log(AccessAction::EXPORT, 'AccessLog', details: ['filters' => $filters->toQuery()]);

        $fileName = 'access-log-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($filters): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['seq', 'at', 'user', 'role', 'action', 'record_type', 'record_id', 'owner_id', 'ip_address', 'details', 'row_hash'], escape: '');

            $filters->query()->reorder('seq')->chunk(1000, function ($rows) use ($out): void {
                foreach ($rows as $row) {
                    /** @var AccessLog $row */
                    fputcsv($out, [
                        $row->seq,
                        $row->at->format('Y-m-d H:i:s'),
                        $row->user->name ?? '',
                        $row->role->value ?? '',
                        $row->action->value,
                        $row->entity_type,
                        $row->entity_id,
                        $row->owner_id,
                        $row->ip_address,
                        $row->details === null ? '' : json_encode($row->details),
                        $row->row_hash,
                    ], escape: '');
                }
            });

            fclose($out);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
