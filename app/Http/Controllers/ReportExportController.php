<?php

namespace App\Http\Controllers;

use App\Enums\AccessAction;
use App\Services\AccessLogger;
use App\Services\Reports\Reports;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV export of one report (SPEC 6.12). Exports can hold personal data, so each one is access-logged. */
class ReportExportController extends Controller
{
    public function __invoke(Request $request, string $report, Reports $reports, AccessLogger $accessLog): StreamedResponse
    {
        abort_unless(array_key_exists($report, Reports::availableTo($request->user())), 403);

        $from = $this->date($request->query('from'), now()->startOfMonth());
        $to = $this->date($request->query('to'), now());
        $branchIds = Reports::branchIds((string) $request->query('branch', 'all'));
        $result = $reports->run($report, $from, $to, $branchIds, $request->user());

        $accessLog->log(AccessAction::EXPORT, $request->user(), details: ['document' => 'report: '.$report, 'from' => $from->toDateString(), 'to' => $to->toDateString(), 'format' => 'csv']);

        $name = 'report-'.str_replace('_', '-', $report).'-'.$from->toDateString().'-to-'.$to->toDateString().'.csv';

        return response()->streamDownload(function () use ($result): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads the peso and dash characters correctly
            foreach ($result['tables'] as $i => $table) {
                if ($i > 0) {
                    fputcsv($out, [], ',', '"', '');
                }
                fputcsv($out, [self::safe($table['title'])], ',', '"', '');
                fputcsv($out, array_map(self::safe(...), $table['columns']), ',', '"', '');
                foreach ($table['rows'] as $row) {
                    fputcsv($out, array_map(function ($cell, $col) use ($table) {
                        if (in_array($col, $table['money'], true) && is_numeric($cell)) {
                            return number_format($cell / 100, 2, '.', '');
                        }

                        return self::safe($cell);
                    }, $row, array_keys($row)), ',', '"', '');
                }
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    /** Stops spreadsheet programs from running a cell that starts like a formula. */
    private static function safe(string|int|float|null $cell): string|int|float|null
    {
        if (is_string($cell) && $cell !== '' && in_array($cell[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$cell;
        }

        return $cell;
    }

    private function date(mixed $value, CarbonImmutable|Carbon $default): CarbonImmutable
    {
        try {
            return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : CarbonImmutable::instance($default);
        } catch (\Throwable) {
            return CarbonImmutable::instance($default);
        }
    }
}
