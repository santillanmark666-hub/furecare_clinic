<?php

namespace App\Services\Import;

use App\Enums\AccessAction;
use App\Enums\ImportStatus;
use App\Models\Attachment;
use App\Models\CareRecord;
use App\Models\ConsentRecord;
use App\Models\Diagnosis;
use App\Models\ImportRun;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\LabPanel;
use App\Models\LabResult;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\Pet;
use App\Models\Reminder;
use App\Models\Visit;
use App\Models\WeightRecord;
use App\Services\AccessLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Undoes a whole live import run, children before parents (SPEC 6.9: before go-live). */
final class ImportRollback
{
    private const ORDER = [Payment::class, InvoiceLine::class, Invoice::class, Attachment::class, LabResult::class, LabPanel::class, CareRecord::class,
        Diagnosis::class, Visit::class, WeightRecord::class, ConsentRecord::class, Pet::class, Owner::class];

    public function __construct(private readonly AccessLogger $accessLog) {}

    /** @return array<string, int> rows removed per table */
    public function __invoke(ImportRun $run): array
    {
        $removed = [];
        DB::transaction(function () use ($run, &$removed): void {
            $careIds = CareRecord::withTrashed()->where('import_run_id', $run->id)->pluck('id');
            Reminder::query()->whereIn('related_id', $careIds)->delete();

            foreach (self::ORDER as $class) {
                if ($class === Attachment::class) {
                    foreach (Attachment::withTrashed()->where('import_run_id', $run->id)->get() as $a) {
                        Storage::disk($a->disk)->delete($a->path);
                    }
                }
                $query = $class::withTrashed()->where('import_run_id', $run->id);
                $removed[(new $class)->getTable()] = $query->forceDelete();
            }

            $run->forceFill(['status' => ImportStatus::ROLLED_BACK, 'rolled_back_at' => now()])->save();
            $this->accessLog->log(AccessAction::DELETE, $run, details: ['rolled_back' => $removed]);
        });

        return $removed;
    }
}
