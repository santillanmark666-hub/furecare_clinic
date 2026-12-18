<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Models\ImportRun;
use App\Services\AccessLogger;
use App\Services\Import\ImportSchema;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/** Reconciliation report for one import run, as CSV or PDF (SPEC 6.9). The report holds counts and amounts only. */
class ImportReportController extends Controller
{
    public function __invoke(ImportRun $run, string $format, AccessLogger $accessLog): Response
    {
        $accessLog->log(AccessAction::EXPORT, $run, details: ['document' => 'import reconciliation', 'format' => $format]);

        $rows = [];
        foreach (ImportSchema::ORDER as $entity) {
            if (isset($run->counts_by_source[$entity])) {
                $rows[] = [ImportSchema::entities()[$entity]['label'], $run->counts_by_source[$entity], $run->counts_imported[$entity] ?? 0];
            }
        }
        $rec = (array) ($run->report['reconciliation'] ?? []);

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('pdf.import-reconciliation', ['run' => $run, 'rows' => $rows, 'rec' => $rec])->setPaper('a4')->output();

            return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="import-reconciliation.pdf"', 'Cache-Control' => 'no-store, private']);
        }

        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['Record type', 'In the source', 'Imported'], ',', '"', '');
        foreach ($rows as $r) {
            fputcsv($out, $r, ',', '"', '');
        }
        fputcsv($out, ['Outstanding balance (PHP)', number_format(($rec['outstandingSource'] ?? 0) / 100, 2, '.', ''), number_format(($rec['outstandingNew'] ?? 0) / 100, 2, '.', '')], ',', '"', '');
        rewind($out);

        return response((string) stream_get_contents($out), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="import-reconciliation.csv"', 'Cache-Control' => 'no-store, private']);
    }
}
