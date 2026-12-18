<?php

use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Enums\InvoiceStatus;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\ConsentRecord;
use App\Models\ImportRun;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Visit;
use App\Services\Import\ImportRollback;
use App\Services\Import\ImportRunner;
use App\Services\Import\RowError;
use App\Services\Import\SampleExport;
use App\Services\Import\Transformer;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    Storage::fake('private');
    $this->admin = staff(Role::ADMIN);
    $this->actingAs($this->admin);
    $this->dir = 'test-'.uniqid();
    $path = ImportRunner::directory($this->dir);
    SampleExport::write($path);
    $zip = new ZipArchive;
    $zip->open($path.'/attachments.zip');
    $zip->extractTo($path.'/files');
    $zip->close();
});

afterEach(function () {
    Storage::disk('local')->deleteDirectory('imports/'.$this->dir);
});

function runImport(string $dir, ImportMode $mode, string $policy = 'LINK'): ImportRun
{
    $run = ImportRun::query()->create(['source' => 'files', 'mode' => $mode, 'status' => ImportStatus::QUEUED, 'mapping_profile' => SampleExport::profile(), 'files_dir' => $dir, 'duplicate_policy' => $policy]);
    app(ImportRunner::class)->execute($run);

    return $run->refresh();
}

it('does a dry run that reports problems and writes nothing', function () {
    $run = runImport($this->dir, ImportMode::DRY_RUN);

    expect($run->status)->toBe(ImportStatus::DONE)
        ->and(Owner::query()->count())->toBe(0)->and(Pet::query()->count())->toBe(0)->and(Invoice::query()->count())->toBe(0)
        ->and($run->counts_by_source['owners'])->toBe(13)
        ->and($run->counts_imported['owners'])->toBe(13)
        ->and($run->counts_imported['pets'])->toBe(18)
        ->and($run->counts_imported['visits'])->toBe(18)
        ->and($run->counts_imported['attachments'])->toBe(1)
        ->and($run->report['errorCount'])->toBe(4)
        ->and($run->report['orphans'])->toHaveCount(3)
        ->and($run->report['duplicates'])->toHaveCount(1)
        ->and(collect($run->errors)->pluck('message')->implode(' '))->not->toContain('Sample');
});

it('imports for real, keeping source ids, original invoice numbers and balances', function () {
    $run = runImport($this->dir, ImportMode::LIVE);

    expect(Owner::query()->count())->toBe(12)             // the duplicate was linked, not created
        ->and(Pet::query()->count())->toBe(18)
        ->and(Owner::query()->where('legacy_id', 'C1')->exists())->toBeTrue()
        ->and(Visit::query()->where('legacy_id', 'V1')->sole())->imported->toBeTrue()->status->value->toBe('SIGNED')
        ->and(Invoice::query()->where('number', 'OLD-1005')->sole())->status->toBe(InvoiceStatus::PARTLY_PAID)->balance->toBe(100000)
        ->and(Invoice::query()->where('number', 'OLD-1008')->sole()->status)->toBe(InvoiceStatus::VOID)
        ->and(Attachment::query()->count())->toBe(1)
        ->and(Pet::query()->where('legacy_id', 'P18')->sole()->status->value)->toBe('DECEASED')
        ->and(Pet::query()->where('legacy_id', 'P4')->sole()->species->value)->toBe('DOG')
        ->and($run->report['reconciliation'])->toBe(['outstandingSource' => 400000, 'outstandingNew' => 400000, 'matches' => true])
        ->and(ConsentRecord::query()->where('method', 'IMPORTED')->count())->toBeGreaterThan(0);
});

it('updates instead of duplicating when the same import runs again', function () {
    runImport($this->dir, ImportMode::LIVE);
    runImport($this->dir, ImportMode::LIVE);

    expect(Owner::query()->count())->toBe(12)->and(Pet::query()->count())->toBe(18)->and(Invoice::query()->count())->toBe(8)
        ->and(Attachment::query()->count())->toBe(1);
});

it('rolls a whole import back', function () {
    $run = runImport($this->dir, ImportMode::LIVE);
    app(ImportRollback::class)($run);

    expect(Owner::query()->count())->toBe(0)->and(Pet::query()->count())->toBe(0)->and(Invoice::query()->count())->toBe(0)
        ->and(Attachment::query()->count())->toBe(0)
        ->and($run->refresh()->status)->toBe(ImportStatus::ROLLED_BACK);

    // And it can be imported again afterwards.
    runImport($this->dir, ImportMode::LIVE);
    expect(Owner::query()->count())->toBe(12);
});

it('can create duplicates anyway when asked', function () {
    runImport($this->dir, ImportMode::LIVE, 'CREATE');
    expect(Owner::query()->count())->toBe(13);
});

it('converts dates, amounts and codes', function () {
    $t = new Transformer(['dates' => 'd/m/Y', 'money' => 'pesos'], ['species' => ['aso' => 'DOG']]);

    expect($t->date('31/03/2026'))->toBe('2026-03-31')
        ->and($t->convert('money', '₱1,250.50', 'total'))->toBe(125050)
        ->and((new Transformer(['money' => 'centavos']))->convert('money', '125050', 'total'))->toBe(125050)
        ->and($t->convert('species', 'Aso', 'species'))->toBe('DOG')
        ->and($t->convert('payment_method', 'G-Cash', 'method'))->toBe('GCASH')
        ->and($t->convert('bool', 'Y', 'x'))->toBeTrue();
    expect(fn () => $t->date('31/02/2026'))->toThrow(RowError::class);
});

it('is for admins only and shows the result page', function () {
    $this->actingAs(staff(Role::VET));
    $this->get(route('admin.import'))->assertForbidden();

    $this->actingAs($this->admin);
    $this->get(route('admin.import'))->assertOk();
    Livewire::test('pages::admin.import')->assertSee('Import old data');
});

it('downloads the reconciliation report as CSV', function () {
    $run = runImport($this->dir, ImportMode::LIVE);
    $csv = $this->get(route('admin.import.report', [$run, 'csv']))->assertOk()->getContent();

    expect($csv)->toContain('Owners,13,13')->toContain('Outstanding balance');
});
