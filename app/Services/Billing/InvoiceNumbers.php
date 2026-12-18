<?php

namespace App\Services\Billing;

use App\Models\InvoiceSequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Invoice numbers per branch and year, for example INV-2027-000123 (SPEC 5). The
 * sequence row is locked inside the caller's transaction, so two front desks
 * finalising at the same moment can never get the same number.
 */
final class InvoiceNumbers
{
    public function next(string $branchId, int $year): string
    {
        if (DB::transactionLevel() === 0) {
            return DB::transaction(fn () => $this->next($branchId, $year));
        }

        InvoiceSequence::query()->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'branch_id' => $branchId,
            'year' => $year,
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sequence = InvoiceSequence::query()->where('branch_id', $branchId)->where('year', $year)->lockForUpdate()->firstOrFail();
        $number = $sequence->last_number + 1;
        $sequence->forceFill(['last_number' => $number])->save();

        return sprintf('INV-%d-%06d', $year, $number);
    }
}
