<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Walks the access log in sequence order and checks every hash link.
 * Detects edited rows, deleted rows, inserted rows and a rewound head.
 */
class AccessLogVerifier
{
    /**
     * @return array{rows: int, problems: list<string>}
     */
    public function verify(int $chunkSize = 1000): array
    {
        $problems = [];
        $expectedPrevious = AccessLogger::GENESIS_HASH;
        $expectedSeq = 1;
        $rows = 0;

        DB::table('access_logs')->orderBy('seq')->chunk($chunkSize, function ($chunk) use (&$problems, &$expectedPrevious, &$expectedSeq, &$rows): void {
            foreach ($chunk as $record) {
                $row = (array) $record;
                $rows++;
                $seq = (int) $row['seq'];

                if ($seq !== $expectedSeq) {
                    $problems[] = "Gap in sequence: expected row {$expectedSeq}, found {$seq} (rows missing).";
                }

                if ($row['previous_hash'] !== $expectedPrevious) {
                    $problems[] = "Row {$seq} ({$row['id']}): link to the previous row is broken.";
                }

                if (AccessLogger::hashRow($row) !== $row['row_hash']) {
                    $problems[] = "Row {$seq} ({$row['id']}): contents do not match its hash (row was changed).";
                }

                $expectedPrevious = (string) $row['row_hash'];
                $expectedSeq = $seq + 1;
            }
        });

        $head = DB::table('access_log_heads')->where('id', 1)->first();
        if ($head === null) {
            $problems[] = 'The access_log_heads row is missing.';
        } elseif ((int) $head->last_seq !== $expectedSeq - 1 || $head->last_hash !== $expectedPrevious) {
            $problems[] = 'The chain head does not match the last row (rows were removed from the end, or added outside the app).';
        }

        return ['rows' => $rows, 'problems' => $problems];
    }
}
