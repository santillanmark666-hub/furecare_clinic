<?php

namespace App\Services\Import;

use App\Enums\AccessAction;
use App\Enums\AttachmentType;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\InvoiceStatus;
use App\Models\Attachment;
use App\Models\CareRecord;
use App\Models\ConsentRecord;
use App\Models\Diagnosis;
use App\Models\ImportRun;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\LabPanel;
use App\Models\LabPanelTemplate;
use App\Models\LabResult;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\Pet;
use App\Models\VaccineProduct;
use App\Models\Visit;
use App\Models\WeightRecord;
use App\Services\AccessLogger;
use App\Services\Records\Attachments;
use App\Support\CurrentClinic;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs an import (SPEC 6.9). A dry run does exactly what a live run does inside a database
 * transaction that is rolled back at the end, so its report (rows ok, errors, duplicates,
 * orphans, reconciliation) is what the live import will produce. Records keep their source id
 * in legacy_id, so running the same import again updates instead of duplicating.
 *
 * Error messages and the report never contain the data of a row, only its number.
 */
final class ImportRunner
{
    private const MAX_ERRORS = 500;

    private ImportRun $run;

    private Transformer $transformer;

    /** @var array<string, mixed> */
    private array $profile = [];

    private bool $dry = true;

    private string $dir = '';

    /** @var array<string, array<string, string>> entity => legacy id => our id */
    private array $ids = [];

    /** @var list<array{entity: string, row: int, message: string}> */
    private array $errors = [];

    /** @var array{duplicates: list<array<string, mixed>>, orphans: list<array<string, mixed>>, warnings: list<string>, consents: int, newProducts: int} */
    private array $report = ['duplicates' => [], 'orphans' => [], 'warnings' => [], 'consents' => 0, 'newProducts' => 0];

    /** @var array<string, int> */
    private array $sourceCounts = [];

    /** @var array<string, int> */
    private array $imported = [];

    /** @var array<string, int> invoice legacy id => total in the source file */
    private array $sourceTotals = [];

    /** @var array<string, int> invoice legacy id => paid according to the source */
    private array $sourcePaid = [];

    /** @var array<string, bool> */
    private array $invoicesWithPayments = [];

    private int $done = 0;

    public function __construct(
        private readonly FileReader $reader,
        private readonly AccessLogger $accessLog,
        private readonly Attachments $attachments,
        private readonly CurrentClinic $clinic,
    ) {}

    public static function directory(string $filesDir): string
    {
        return Storage::disk('local')->path('imports/'.$filesDir);
    }

    public function execute(ImportRun $run): void
    {
        $this->run = $run;
        $this->profile = (array) $run->mapping_profile;
        $this->dry = $run->mode === ImportMode::DRY_RUN;
        $this->dir = self::directory((string) $run->files_dir);
        $this->transformer = new Transformer((array) ($this->profile['options'] ?? []), (array) ($this->profile['codes'] ?? []));

        $run->forceFill(['status' => ImportStatus::RUNNING, 'started_at' => now(), 'progress_done' => 0, 'stage' => 'reading'])->save();

        $inTransaction = false;
        try {
            $files = $this->load();
            $run->forceFill(['progress_total' => array_sum(array_map('count', $files))])->save();

            if ($this->dry) {
                DB::beginTransaction();
                $inTransaction = true;
            }

            foreach (ImportSchema::ORDER as $entity) {
                if (! isset($files[$entity])) {
                    continue;
                }
                $run->forceFill(['stage' => $entity])->save();
                $this->sourceCounts[$entity] = count($files[$entity]);
                foreach ($files[$entity] as $i => $row) {
                    $this->processRow($entity, $i + 2, $row);
                    if (++$this->done % 100 === 0) {
                        ImportRun::query()->whereKey($run->id)->update(['progress_done' => $this->done]);
                    }
                }
                if ($entity === 'payments') {
                    $this->settleInvoices();
                }
            }

            $this->report['reconciliation'] = $this->reconcile();

            if ($inTransaction) {
                DB::rollBack();
                $inTransaction = false;
            }

            if (! $this->dry) {
                $this->accessLog->log(AccessAction::IMPORT, $run, details: ['imported' => $this->imported, 'errors' => count($this->errors)]);
            }

            $run->forceFill([
                'status' => ImportStatus::DONE,
                'stage' => 'done',
                'progress_done' => $this->done,
                'counts_by_source' => $this->sourceCounts,
                'counts_imported' => $this->imported,
                'errors' => array_slice($this->errors, 0, self::MAX_ERRORS),
                'report' => $this->report + ['errorCount' => count($this->errors)],
                'finished_at' => now(),
            ])->save();
        } catch (Throwable $e) {
            if ($inTransaction) {
                DB::rollBack();
            }
            report($e);
            $run->forceFill(['status' => ImportStatus::FAILED, 'stage' => 'failed', 'finished_at' => now(),
                'errors' => [['entity' => '-', 'row' => 0, 'message' => 'The import stopped unexpectedly ('.class_basename($e).'). Nothing from this step was kept; see the application log.']]])->save();
        }
    }

    /** @return array<string, list<array<string, string>>> */
    private function load(): array
    {
        $files = [];
        foreach (ImportSchema::ORDER as $entity) {
            foreach (FileReader::EXTENSIONS as $ext) {
                $path = $this->dir.DIRECTORY_SEPARATOR.$entity.'.'.$ext;
                if (is_file($path)) {
                    $files[$entity] = $this->reader->read($path)['rows'];
                    break;
                }
            }
        }

        return $files;
    }

    /** @param  array<string, string>  $row */
    private function processRow(string $entity, int $line, array $row): void
    {
        try {
            $data = $this->map($entity, $row);
            $method = 'import'.Str::studly($entity);
            $this->{$method}($data, $line);
            $this->imported[$entity] = ($this->imported[$entity] ?? 0) + 1;
        } catch (RowError $e) {
            $this->errors[] = ['entity' => $entity, 'row' => $line, 'message' => $e->getMessage()];
            if ($e->orphan) {
                $this->report['orphans'][] = ['entity' => $entity, 'row' => $line, 'message' => $e->getMessage()];
            }
        } catch (Throwable $e) {
            report($e);
            $this->errors[] = ['entity' => $entity, 'row' => $line, 'message' => 'The row could not be saved ('.class_basename($e).').'];
        }
    }

    /**
     * @param  array<string, string>  $row
     * @return array<string, mixed>
     */
    private function map(string $entity, array $row): array
    {
        $columns = (array) ($this->profile['entities'][$entity]['columns'] ?? []);
        $data = [];
        foreach (ImportSchema::entities()[$entity]['fields'] as $field => $def) {
            $source = $columns[$field] ?? null;
            $raw = $source !== null && $source !== '' ? ($row[$source] ?? null) : null;
            $value = $this->transformer->convert($def['type'], $raw, $field);
            if (($def['required'] ?? false) && ($value === null || $value === '')) {
                throw new RowError("Missing {$field}.");
            }
            $data[$field] = $value;
            if ($def['type'] === 'phone' && $raw !== null && trim($raw) !== '' && $value === null) {
                $this->warn("Row {$entity}: a mobile number could not be read and was left empty.");
            }
        }

        return $data;
    }

    private function warn(string $message): void
    {
        if (! in_array($message, $this->report['warnings'], true) && count($this->report['warnings']) < 50) {
            $this->report['warnings'][] = $message;
        }
    }

    private const MODELS = ['owners' => Owner::class, 'pets' => Pet::class, 'visits' => Visit::class, 'invoices' => Invoice::class, 'labs' => LabPanel::class];

    private function find(string $entity, string $legacy): ?string
    {
        if (isset($this->ids[$entity][$legacy])) {
            return $this->ids[$entity][$legacy];
        }
        $id = self::MODELS[$entity]::query()->where('legacy_id', $legacy)->value('id');
        if ($id !== null) {
            $this->ids[$entity][$legacy] = (string) $id;
        }

        return $id === null ? null : (string) $id;
    }

    private function need(string $entity, ?string $legacy, string $what): string
    {
        return $this->find($entity, (string) $legacy) ?? throw new RowError("No {$what} with the source id given in this row was found.", orphan: true);
    }

    /**
     * @param  class-string<Model>  $class
     * @param  array<string, mixed>  $attrs
     * @return array{0: Model, 1: bool}
     */
    private function upsert(string $class, string $legacy, array $attrs): array
    {
        $existing = $class::query()->where('legacy_id', $legacy)->first();
        if ($existing) {
            $existing->forceFill($attrs)->save();

            return [$existing, false];
        }
        $model = new $class;
        $model->forceFill($attrs + ['legacy_id' => $legacy, 'import_run_id' => $this->run->id])->save();

        return [$model, true];
    }

    /** @param  array<string, mixed>  $d */
    private function importOwners(array $d, int $line): void
    {
        $legacy = (string) $d['legacy_id'];
        $known = $this->find('owners', $legacy);

        if ($known === null && ($d['mobile'] || $d['email'])) {
            $match = Owner::query()->where(fn ($q) => $q
                ->when($d['mobile'], fn ($w) => $w->orWhere('mobile', $d['mobile']))
                ->when($d['email'], fn ($w) => $w->orWhere('email', $d['email'])))->first();
            if ($match) {
                $this->report['duplicates'][] = ['entity' => 'owners', 'row' => $line, 'matched_by' => $d['mobile'] && $match->mobile === $d['mobile'] ? 'mobile' : 'email',
                    'action' => $this->run->duplicate_policy === 'LINK' ? 'linked to the existing owner' : 'created anyway'];
                if ($this->run->duplicate_policy === 'LINK') {
                    $this->ids['owners'][$legacy] = (string) $match->id;

                    return;
                }
            }
        }

        [$owner, $created] = $this->upsert(Owner::class, $legacy, array_filter([
            'full_name' => $d['full_name'], 'mobile' => $d['mobile'], 'email' => $d['email'], 'address' => $d['address'], 'notes' => $d['notes'],
            'preferred_channel' => $d['mobile'] ? 'SMS' : ($d['email'] ? 'EMAIL' : 'SMS'),
        ], fn ($v) => $v !== null));
        $this->ids['owners'][$legacy] = (string) $owner->getKey();

        if ($created) {
            foreach (['data_consent' => ConsentType::DATA_PROCESSING, 'reminder_consent' => ConsentType::REMINDERS] as $field => $type) {
                if ($d[$field] !== null) {
                    ConsentRecord::query()->create(['owner_id' => $owner->getKey(), 'type' => $type, 'given' => (bool) $d[$field], 'recorded_at' => now(),
                        'method' => ConsentMethod::IMPORTED, 'import_run_id' => $this->run->id, 'legacy_id' => $legacy.'#'.$type->value]);
                    $this->report['consents']++;
                }
            }
        }
    }

    /** @param  array<string, mixed>  $d */
    private function importPets(array $d, int $line): void
    {
        $owner = $this->need('owners', $d['owner_legacy_id'], 'owner');
        $legacy = (string) $d['legacy_id'];
        $species = $d['species'] ?? 'OTHER';

        $chip = $d['microchip_number'] ? preg_replace('/\s+/', '', (string) $d['microchip_number']) : null;
        if ($chip && $this->find('pets', $legacy) === null) {
            $match = Pet::query()->where('microchip_number', $chip)->first();
            if ($match) {
                $this->report['duplicates'][] = ['entity' => 'pets', 'row' => $line, 'matched_by' => 'microchip',
                    'action' => $this->run->duplicate_policy === 'LINK' ? 'linked to the existing pet' : 'imported without the microchip number'];
                if ($this->run->duplicate_policy === 'LINK') {
                    $this->ids['pets'][$legacy] = (string) $match->id;

                    return;
                }
                $chip = null;
            }
        }

        [$pet] = $this->upsert(Pet::class, $legacy, [
            'owner_id' => $owner, 'name' => $d['name'], 'species' => $species,
            'species_other' => $species === 'OTHER' ? null : null,
            'breed' => $d['breed'], 'sex' => $d['sex'] ?? 'UNKNOWN', 'neutered' => (bool) $d['neutered'],
            'date_of_birth' => $d['date_of_birth'], 'microchip_number' => $chip, 'colour_markings' => $d['colour_markings'],
            'status' => $d['status'] ?? 'ACTIVE', 'alerts' => $d['alerts'], 'allergies' => $d['allergies'],
        ]);
        $this->ids['pets'][$legacy] = (string) $pet->getKey();
    }

    /** @param  array<string, mixed>  $d */
    private function importWeights(array $d, int $line): void
    {
        $pet = $this->need('pets', $d['pet_legacy_id'], 'pet');
        $this->upsert(WeightRecord::class, (string) $d['legacy_id'], ['pet_id' => $pet, 'recorded_at' => $d['date'].' 12:00:00', 'weight_kg' => $d['weight_kg']]);
    }

    /** @param  array<string, mixed>  $d */
    private function importVisits(array $d, int $line): void
    {
        $pet = $this->need('pets', $d['pet_legacy_id'], 'pet');
        [$visit] = $this->upsert(Visit::class, (string) $d['legacy_id'], [
            'branch_id' => $this->clinic->branch()->id, 'pet_id' => $pet, 'started_at' => $d['date'].' 09:00:00',
            'reason' => $d['reason'], 'subjective' => $d['subjective'], 'objective' => $d['objective'], 'assessment' => $d['assessment'], 'plan' => $d['plan'],
            'weight_kg' => $d['weight_kg'], 'temperature_c' => $d['temperature_c'],
            'status' => 'SIGNED', 'signed_at' => $d['date'].' 09:00:00', 'imported' => true,
        ]);
        $this->ids['visits'][(string) $d['legacy_id']] = (string) $visit->getKey();

        foreach (array_values(array_filter(array_map('trim', preg_split('/[;|\n]/', (string) $d['diagnoses']) ?: []))) as $i => $text) {
            $this->upsert(Diagnosis::class, $d['legacy_id'].'#'.$i, ['visit_id' => $visit->getKey(), 'text' => mb_substr($text, 0, 500)]);
        }
    }

    /** @param  array<string, mixed>  $d */
    private function importCare(array $d, int $line): void
    {
        $pet = $this->need('pets', $d['pet_legacy_id'], 'pet');
        $kind = $d['kind'] ?? 'VACCINE';
        $product = null;
        if ($d['product']) {
            $product = VaccineProduct::query()->whereRaw('lower(name) = ?', [mb_strtolower((string) $d['product'])])->first();
            if (! $product) {
                $product = VaccineProduct::query()->create(['name' => mb_substr((string) $d['product'], 0, 255), 'kind' => $kind]);
                $this->report['newProducts']++;
            }
        }
        $this->upsert(CareRecord::class, (string) $d['legacy_id'], [
            'pet_id' => $pet, 'kind' => $kind, 'vaccine_product_id' => $product?->id, 'lot_number' => $d['lot_number'], 'expiry_date' => $d['expiry_date'],
            'given_at' => $d['given_at'], 'next_due_date' => $d['next_due_date'], 'no_follow_up' => $d['next_due_date'] === null,
        ]);
    }

    /** @param  array<string, mixed>  $d */
    private function importLabs(array $d, int $line): void
    {
        $pet = $this->need('pets', $d['pet_legacy_id'], 'pet');
        $panelLegacy = 'L'.substr(sha1($d['pet_legacy_id'].'|'.$d['date'].'|'.mb_strtolower((string) $d['panel'])), 0, 24);
        $template = LabPanelTemplate::query()->whereRaw('lower(name) = ?', [mb_strtolower((string) $d['panel'])])->first();
        [$panel] = $this->upsert(LabPanel::class, $panelLegacy, ['pet_id' => $pet, 'template_id' => $template?->id, 'result_date' => $d['date']]);

        $value = (string) $d['value'];
        $flag = null;
        if (is_numeric($value)) {
            $flag = match (true) {
                $d['reference_low'] !== null && (float) $value < (float) $d['reference_low'] => 'LOW',
                $d['reference_high'] !== null && (float) $value > (float) $d['reference_high'] => 'HIGH',
                $d['reference_low'] !== null || $d['reference_high'] !== null => 'NORMAL',
                default => null,
            };
        }
        $this->upsert(LabResult::class, (string) $d['legacy_id'], ['panel_id' => $panel->getKey(), 'test_name' => $d['test_name'], 'value' => mb_substr($value, 0, 50),
            'unit' => $d['unit'], 'reference_low' => $d['reference_low'], 'reference_high' => $d['reference_high'], 'abnormal' => $flag]);
    }

    /** @param  array<string, mixed>  $d */
    private function importAttachments(array $d, int $line): void
    {
        $pet = $d['pet_legacy_id'] ? $this->need('pets', $d['pet_legacy_id'], 'pet') : null;
        $ownerId = $d['owner_legacy_id'] ? $this->need('owners', $d['owner_legacy_id'], 'owner') : ($pet ? (string) Pet::query()->whereKey($pet)->value('owner_id') : null);
        if (! $ownerId) {
            throw new RowError('The row names neither an owner nor a pet.', orphan: true);
        }

        $path = $this->findFile((string) $d['file'], (string) $d['legacy_id']);
        if ($path === null) {
            throw new RowError('The file named in this row is not in the ZIP.', orphan: true);
        }
        if (Attachment::query()->where('legacy_id', $d['legacy_id'])->exists()) {
            return;
        }
        if ($this->dry) {
            return;
        }

        $file = new UploadedFile($path, basename($path), null, null, true);
        $attachment = $this->attachments->upload($file, Owner::query()->findOrFail($ownerId), $pet ? Pet::query()->findOrFail($pet) : null,
            AttachmentType::tryFrom((string) ($d['type'] ?? 'OTHER')) ?? AttachmentType::OTHER, (string) ($d['title'] ?? pathinfo($path, PATHINFO_FILENAME)),
            $d['date'] ? CarbonImmutable::parse($d['date']) : null);
        $attachment->forceFill(['legacy_id' => $d['legacy_id'], 'import_run_id' => $this->run->id])->save();
    }

    private function findFile(string $name, string $legacy): ?string
    {
        $base = $this->dir.DIRECTORY_SEPARATOR.'files';
        if (! is_dir($base)) {
            return null;
        }
        $wanted = mb_strtolower(basename(str_replace('\\', '/', $name)));
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $lower = mb_strtolower($f->getFilename());
            if ($lower === $wanted || pathinfo($lower, PATHINFO_FILENAME) === mb_strtolower($legacy)) {
                return $f->getPathname();
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $d */
    private function importInvoices(array $d, int $line): void
    {
        $owner = $this->need('owners', $d['owner_legacy_id'], 'owner');
        $pet = $d['pet_legacy_id'] ? $this->find('pets', (string) $d['pet_legacy_id']) : null;
        $branch = $this->clinic->branch()->id;
        $legacy = (string) $d['legacy_id'];

        $clash = Invoice::query()->where('branch_id', $branch)->where('number', $d['number'])->where(fn ($q) => $q->whereNull('legacy_id')->orWhere('legacy_id', '!=', $legacy))->exists();
        if ($clash) {
            throw new RowError('This invoice number already exists in the new system.');
        }

        $total = (int) $d['total'];
        $paid = max(0, (int) ($d['amount_paid'] ?? 0));
        $void = ($d['status'] ?? null) === 'VOID';
        $this->sourceTotals[$legacy] = $void ? 0 : $total;
        $this->sourcePaid[$legacy] = $void ? 0 : $paid;

        [$invoice] = $this->upsert(Invoice::class, $legacy, [
            'branch_id' => $branch, 'number' => $d['number'], 'issued_at' => $d['date'].' 12:00:00', 'owner_id' => $owner, 'pet_id' => $pet,
            'subtotal' => $total, 'total' => $total, 'amount_paid' => $paid, 'balance' => $void ? 0 : $total - $paid,
            'status' => $this->statusFor($void, $total, $paid), 'imported' => true,
        ]);
        $this->ids['invoices'][$legacy] = (string) $invoice->getKey();
    }

    private function statusFor(bool $void, int $total, int $paid): InvoiceStatus
    {
        return match (true) {
            $void => InvoiceStatus::VOID,
            $paid >= $total => InvoiceStatus::PAID,
            $paid > 0 => InvoiceStatus::PARTLY_PAID,
            default => InvoiceStatus::UNPAID,
        };
    }

    /** @param  array<string, mixed>  $d */
    private function importInvoiceLines(array $d, int $line): void
    {
        $invoice = $this->need('invoices', $d['invoice_legacy_id'], 'invoice');
        $qty = $d['quantity'] ?? '1';
        $price = (int) $d['unit_price'];
        $discount = (int) ($d['discount'] ?? 0);
        $legacy = $d['invoice_legacy_id'].'#'.$line;
        $this->upsert(InvoiceLine::class, $legacy, ['invoice_id' => $invoice, 'source_type' => 'MANUAL', 'description' => $d['description'], 'quantity' => $qty,
            'unit_price' => $price, 'discount' => $discount, 'line_total' => (int) round($price * (float) $qty) - $discount]);
    }

    /** @param  array<string, mixed>  $d */
    private function importPayments(array $d, int $line): void
    {
        $invoice = $this->need('invoices', $d['invoice_legacy_id'], 'invoice');
        $this->upsert(Payment::class, (string) $d['legacy_id'], ['invoice_id' => $invoice, 'paid_at' => $d['date'].' 12:00:00', 'amount' => (int) $d['amount'],
            'method' => $d['method'] ?? 'OTHER']);
        $this->invoicesWithPayments[$invoice] = true;
    }

    /** Invoices that have payment rows get their paid amount and status from those payments. */
    private function settleInvoices(): void
    {
        foreach (array_keys($this->invoicesWithPayments) as $invoiceId) {
            $invoice = Invoice::query()->findOrFail($invoiceId);
            if ($invoice->status === InvoiceStatus::VOID) {
                continue;
            }
            $paid = (int) Payment::query()->where('invoice_id', $invoiceId)->sum('amount');
            $invoice->forceFill(['amount_paid' => $paid, 'balance' => $invoice->total - $paid, 'status' => $this->statusFor(false, $invoice->total, $paid)])->save();
            $legacy = $invoice->legacy_id;
            if ($legacy !== null) {
                $this->sourcePaid[$legacy] = $paid;
            }
        }
    }

    /**
     * Source totals against what is now in the system, including outstanding balance (SPEC 6.9).
     *
     * @return array{outstandingSource: int, outstandingNew: int, matches: bool}
     */
    private function reconcile(): array
    {
        $source = 0;
        foreach ($this->sourceTotals as $legacy => $total) {
            $source += max(0, $total - ($this->sourcePaid[$legacy] ?? 0));
        }
        $new = (int) Invoice::query()->where('import_run_id', $this->run->id)->where('status', '!=', InvoiceStatus::VOID)->sum('balance');

        return ['outstandingSource' => $source, 'outstandingNew' => $new, 'matches' => $source === $new];
    }
}
