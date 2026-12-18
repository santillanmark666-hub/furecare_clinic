<?php

use App\Enums\ImportMode;
use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\ConsentRecord;
use App\Models\ImportProfile;
use App\Models\ImportRun;
use App\Services\Import\FileReader;
use App\Services\Import\ImportRollback;
use App\Services\Import\ImportRunner;
use App\Services\Import\ImportSchema;
use App\Services\Import\Transformer;
use Flux\Flux;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;

/*
 * Import tool (SPEC 6.9): upload the export files, map columns, check with a dry run,
 * import for real as a background job, review the reconciliation, roll back if needed.
 * Export files hold personal data: they live in storage/app/private/imports only and can be
 * deleted here once the import is done.
 */
new #[Title('Import old data')] class extends Component {
    use WithFileUploads;

    #[Locked]
    public string $filesDir = '';

    /** @var array<string, mixed> entity => uploaded file */
    public array $uploads = [];

    public $zip = null;

    /** @var array<string, list<string>> */
    public array $headers = [];

    /** @var array<string, array<string, string>> entity => field => source column */
    public array $columns = [];

    /** @var array<string, array<string, string>> code type => lowercase source value => our value */
    public array $codes = [];

    public string $dates = 'auto';

    public string $money = 'pesos';

    public string $policy = 'LINK';

    public string $profileName = '';

    public ?string $profileId = null;

    #[Locked]
    public ?string $runId = null;

    public function mount(): void
    {
        $this->authorize('import.run');
        $this->filesDir = (string) (ImportRun::query()->latest('created_at')->value('files_dir') ?? '');
        if ($this->filesDir !== '' && is_dir(ImportRunner::directory($this->filesDir))) {
            $this->readHeaders();
            $last = ImportRun::query()->where('files_dir', $this->filesDir)->latest('created_at')->first();
            if ($last) {
                $this->applyProfile((array) $last->mapping_profile);
                $this->runId = $last->id;
            }
        } else {
            $this->filesDir = '';
        }
    }

    #[Computed]
    public function run(): ?ImportRun
    {
        return $this->runId ? ImportRun::query()->find($this->runId) : null;
    }

    #[Computed]
    public function runs(): \Illuminate\Support\Collection
    {
        return ImportRun::query()->latest('created_at')->limit(10)->get()->toBase();
    }

    #[Computed]
    public function profiles(): \Illuminate\Support\Collection
    {
        return ImportProfile::query()->orderBy('name')->get()->toBase();
    }

    #[Computed]
    public function lastDry(): ?ImportRun
    {
        return $this->filesDir === '' ? null : ImportRun::query()->where('files_dir', $this->filesDir)->where('mode', ImportMode::DRY_RUN)->where('status', ImportStatus::DONE)->latest('created_at')->first();
    }

    #[Computed]
    public function pendingConsents(): int
    {
        return ConsentRecord::query()->where('method', 'IMPORTED')->count();
    }

    public function upload(): void
    {
        $this->authorize('import.run');
        $this->validate([
            'uploads.*' => ['nullable', 'file', 'max:51200', 'extensions:csv,txt,xlsx,json'],
            'zip' => ['nullable', 'file', 'max:512000', 'extensions:zip'],
        ]);
        if (collect($this->uploads)->filter()->isEmpty()) {
            $this->addError('uploads', __('import.need_file'));

            return;
        }

        $this->filesDir = $this->filesDir ?: (string) Str::ulid();
        $dir = 'imports/'.$this->filesDir;
        foreach ($this->uploads as $entity => $file) {
            if (! $file || ! isset(ImportSchema::entities()[$entity])) {
                continue;
            }
            $ext = strtolower($file->getClientOriginalExtension());
            $ext = $ext === 'txt' ? 'csv' : $ext;
            foreach (FileReader::EXTENSIONS as $old) {
                Storage::disk('local')->delete("$dir/$entity.$old");
            }
            $file->storeAs($dir, "$entity.$ext", 'local');
        }
        if ($this->zip) {
            $this->extractZip($this->zip->getRealPath(), ImportRunner::directory($this->filesDir).DIRECTORY_SEPARATOR.'files');
        }
        $this->reset('uploads', 'zip');
        $this->readHeaders(guess: true);
        $this->runId = null;
    }

    private function extractZip(string $zipPath, string $target): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            $this->addError('zip', __('import.bad_zip'));

            return;
        }
        @mkdir($target, 0775, true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            // Never write outside the target folder (zip-slip) and skip folders.
            if (str_ends_with($name, '/') || str_contains($name, '..') || str_starts_with($name, '/') || preg_match('/^[a-z]:/i', $name)) {
                continue;
            }
            $dest = $target.DIRECTORY_SEPARATOR.basename($name);
            file_put_contents($dest, (string) $zip->getFromIndex($i));
        }
        $zip->close();
    }

    private function readHeaders(bool $guess = false): void
    {
        $reader = app(FileReader::class);
        $this->headers = [];
        foreach (ImportSchema::ORDER as $entity) {
            foreach (FileReader::EXTENSIONS as $ext) {
                $path = ImportRunner::directory($this->filesDir).DIRECTORY_SEPARATOR."$entity.$ext";
                if (is_file($path)) {
                    $this->headers[$entity] = $reader->read($path)['headers'];
                    if ($guess || ! isset($this->columns[$entity])) {
                        $this->columns[$entity] = ImportSchema::guessColumns($entity, $this->headers[$entity]);
                    }
                    break;
                }
            }
        }
        $this->guessCodes();
    }

    /** Distinct source values of each code column, with our best guess for each. */
    #[Computed]
    public function codeValues(): array
    {
        $reader = app(FileReader::class);
        $out = [];
        foreach ($this->headers as $entity => $_) {
            foreach (ImportSchema::entities()[$entity]['fields'] as $field => $def) {
                $col = $this->columns[$entity][$field] ?? null;
                if (! $col || ImportSchema::codeTargets($def['type']) === null) {
                    continue;
                }
                foreach (FileReader::EXTENSIONS as $ext) {
                    $path = ImportRunner::directory($this->filesDir).DIRECTORY_SEPARATOR."$entity.$ext";
                    if (is_file($path)) {
                        $values = collect($reader->read($path)['rows'])->pluck($col)->map(fn ($v) => trim((string) $v))->filter()->unique()->take(30)->all();
                        foreach ($values as $v) {
                            $out[$def['type']][mb_strtolower($v)] = $v;
                        }
                    }
                }
            }
        }

        return $out;
    }

    private function guessCodes(): void
    {
        unset($this->codeValues);
        foreach ($this->codeValues as $type => $values) {
            foreach ($values as $lower => $_) {
                $this->codes[$type][$lower] ??= Transformer::defaultCode($type, $lower);
            }
        }
    }

    /** @return array<string, mixed> */
    private function profileArray(): array
    {
        return ['options' => ['dates' => $this->dates, 'money' => $this->money], 'entities' => collect($this->columns)->map(fn ($c) => ['columns' => array_filter($c)])->all(), 'codes' => $this->codes];
    }

    /** @param  array<string, mixed>  $p */
    private function applyProfile(array $p): void
    {
        $this->dates = (string) ($p['options']['dates'] ?? 'auto');
        $this->money = (string) ($p['options']['money'] ?? 'pesos');
        foreach ((array) ($p['entities'] ?? []) as $entity => $def) {
            if (isset($this->headers[$entity])) {
                $this->columns[$entity] = array_filter((array) ($def['columns'] ?? []), fn ($c) => in_array($c, $this->headers[$entity], true));
            }
        }
        $this->codes = (array) ($p['codes'] ?? []);
        $this->guessCodes();
    }

    public function saveProfile(): void
    {
        $this->authorize('import.run');
        $this->validate(['profileName' => ['required', 'string', 'max:100']]);
        ImportProfile::query()->updateOrCreate(['name' => $this->profileName], ['mapping' => $this->profileArray()]);
        unset($this->profiles);
        Flux::toast(__('import.profile_saved'), variant: 'success');
    }

    public function loadProfile(): void
    {
        $this->authorize('import.run');
        $profile = ImportProfile::query()->findOrFail($this->profileId);
        $this->applyProfile($profile->mapping);
        $this->profileName = $profile->name;
    }

    private function start(ImportMode $mode): void
    {
        $this->authorize('import.run');
        abort_if($this->filesDir === '', 422);
        $run = ImportRun::query()->create([
            'source' => 'files', 'started_by_id' => auth()->id(), 'mapping_profile' => $this->profileArray(), 'mode' => $mode,
            'status' => ImportStatus::QUEUED, 'files_dir' => $this->filesDir, 'duplicate_policy' => $this->policy, 'stage' => 'queued',
        ]);
        $this->runId = $run->id;
        unset($this->run, $this->runs, $this->lastDry);
        RunImport::dispatch($run->id);
    }

    public function dryRun(): void
    {
        $this->start(ImportMode::DRY_RUN);
    }

    public function liveRun(): void
    {
        abort_unless($this->lastDry, 422);
        $this->start(ImportMode::LIVE);
    }

    public function select(string $id): void
    {
        $this->runId = ImportRun::query()->findOrFail($id)->id;
        unset($this->run);
    }

    public function rollback(): void
    {
        $this->authorize('import.rollback');
        $run = ImportRun::query()->where('mode', ImportMode::LIVE)->where('status', ImportStatus::DONE)->findOrFail($this->runId);
        app(ImportRollback::class)($run);
        unset($this->run, $this->runs);
        Flux::modal('rollback')->close();
        Flux::toast(__('import.rolled_back'), variant: 'success');
    }

    public function purgeFiles(): void
    {
        $this->authorize('import.run');
        if ($this->filesDir !== '') {
            Storage::disk('local')->deleteDirectory('imports/'.$this->filesDir);
        }
        $this->reset('filesDir', 'headers', 'columns', 'codes', 'runId');
        unset($this->run, $this->lastDry);
        Flux::toast(__('import.files_deleted'), variant: 'success');
    }
}; ?>

@php
    $run = $this->run;
    $active = $run && in_array($run->status, [ImportStatus::QUEUED, ImportStatus::RUNNING], true);
    $report = (array) ($run?->report ?? []);
    $rec = (array) ($report['reconciliation'] ?? []);
    $entities = ImportSchema::entities();
@endphp

<section class="w-full max-w-5xl space-y-6" @if ($active) wire:poll.2s @endif>
    <div>
        <flux:heading size="xl">{{ __('import.title') }}</flux:heading>
        <flux:text>{{ __('import.intro') }}</flux:text>
    </div>

    <flux:callout variant="warning" icon="exclamation-triangle">{{ __('import.privacy') }}</flux:callout>

    {{-- 1. Upload --}}
    <form wire:submit="upload" class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
        <flux:heading>{{ __('import.step_upload') }}</flux:heading>
        <flux:text size="sm">{{ __('import.upload_hint') }}</flux:text>
        <div class="grid gap-3 md:grid-cols-2">
            @foreach ($entities as $key => $e)
                <flux:input type="file" wire:model="uploads.{{ $key }}" :label="$e['label']" accept=".csv,.xlsx,.json,.txt" />
            @endforeach
            <flux:input type="file" wire:model="zip" :label="__('import.zip')" accept=".zip" />
        </div>
        @error('uploads') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
        @error('uploads.*') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
        @error('zip') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
        <flux:button type="submit" variant="primary" icon="arrow-up-tray">{{ __('import.read_files') }}</flux:button>
    </form>

    {{-- 2. Mapping --}}
    @if ($headers)
        <div class="space-y-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-test="mapping">
            <flux:heading>{{ __('import.step_map') }}</flux:heading>
            <div class="flex flex-wrap items-end gap-3">
                <div class="w-44">
                    <flux:select wire:model="dates" size="sm" :label="__('import.date_format')">
                        <flux:select.option value="auto">{{ __('import.auto') }}</flux:select.option>
                        @foreach (['Y-m-d' => '2026-03-31', 'd/m/Y' => '31/03/2026', 'm/d/Y' => '03/31/2026', 'd-m-Y' => '31-03-2026', 'm-d-Y' => '03-31-2026'] as $f => $ex)
                            <flux:select.option :value="$f">{{ $ex }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <div class="w-44">
                    <flux:select wire:model="money" size="sm" :label="__('import.money_format')">
                        <flux:select.option value="pesos">{{ __('import.pesos') }}</flux:select.option>
                        <flux:select.option value="centavos">{{ __('import.centavos') }}</flux:select.option>
                    </flux:select>
                </div>
                <div class="w-56">
                    <flux:select wire:model="policy" size="sm" :label="__('import.duplicates')">
                        <flux:select.option value="LINK">{{ __('import.dup_link') }}</flux:select.option>
                        <flux:select.option value="CREATE">{{ __('import.dup_create') }}</flux:select.option>
                    </flux:select>
                </div>
                @if ($this->profiles->isNotEmpty())
                    <div class="flex items-end gap-1">
                        <div class="w-44">
                            <flux:select wire:model="profileId" size="sm" :label="__('import.profile')">
                                <flux:select.option value="">—</flux:select.option>
                                @foreach ($this->profiles as $p)<flux:select.option :value="$p->id">{{ $p->name }}</flux:select.option>@endforeach
                            </flux:select>
                        </div>
                        <flux:button size="sm" wire:click="loadProfile">{{ __('import.load') }}</flux:button>
                    </div>
                @endif
            </div>

            @foreach ($headers as $entity => $cols)
                <details class="rounded-lg border border-zinc-100 p-3 dark:border-zinc-800" @if ($loop->first) open @endif>
                    <summary class="cursor-pointer font-medium">{{ $entities[$entity]['label'] }} <span class="text-sm font-normal text-zinc-500">({{ count($cols) }} {{ __('import.columns') }})</span></summary>
                    <div class="mt-3 grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($entities[$entity]['fields'] as $field => $def)
                            <flux:select wire:model="columns.{{ $entity }}.{{ $field }}" size="sm" :label="__('import.fields.'.$field).(($def['required'] ?? false) ? ' *' : '')">
                                <flux:select.option value="">—</flux:select.option>
                                @foreach ($cols as $c)<flux:select.option :value="$c">{{ $c }}</flux:select.option>@endforeach
                            </flux:select>
                        @endforeach
                    </div>
                </details>
            @endforeach

            @if ($this->codeValues)
                <flux:heading size="sm">{{ __('import.codes') }}</flux:heading>
                <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($this->codeValues as $type => $values)
                        @foreach ($values as $lower => $shown)
                            <flux:select wire:model="codes.{{ $type }}.{{ $lower }}" size="sm" :label="__('import.code_for', ['type' => __('import.types.'.$type), 'value' => $shown])">
                                @foreach (ImportSchema::CODES[$type] as $target)<flux:select.option :value="$target">{{ $target }}</flux:select.option>@endforeach
                            </flux:select>
                        @endforeach
                    @endforeach
                </div>
            @endif

            <div class="flex flex-wrap items-end gap-2">
                <div class="w-56"><flux:input wire:model="profileName" size="sm" :label="__('import.profile_name')" /></div>
                <flux:button size="sm" wire:click="saveProfile">{{ __('import.save_profile') }}</flux:button>
            </div>
        </div>

        {{-- 3. Run --}}
        <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:heading>{{ __('import.step_run') }}</flux:heading>
            <div class="flex flex-wrap gap-2">
                <flux:button wire:click="dryRun" icon="beaker" :disabled="$active">{{ __('import.dry_run') }}</flux:button>
                <flux:button wire:click="liveRun" variant="primary" icon="arrow-down-tray" :disabled="$active || ! $this->lastDry" wire:confirm="{{ __('import.live_confirm') }}">{{ __('import.live_run') }}</flux:button>
                <flux:button wire:click="purgeFiles" variant="ghost" icon="trash" wire:confirm="{{ __('import.purge_confirm') }}">{{ __('import.purge') }}</flux:button>
            </div>
            <flux:text size="sm">{{ __('import.worker_hint') }}</flux:text>
        </div>
    @endif

    {{-- Result --}}
    @if ($run)
        <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-test="import-result">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <flux:heading>{{ $run->mode === ImportMode::LIVE ? __('import.live_result') : __('import.dry_result') }}
                    <flux:badge size="sm" :color="match ($run->status) { ImportStatus::DONE => 'green', ImportStatus::FAILED => 'red', ImportStatus::ROLLED_BACK => 'zinc', default => 'amber' }">{{ $run->status->value }}</flux:badge></flux:heading>
                @if ($run->status === ImportStatus::DONE)
                    <div class="flex gap-2">
                        <flux:button size="xs" icon="arrow-down-tray" :href="route('admin.import.report', [$run, 'csv'])">CSV</flux:button>
                        <flux:button size="xs" icon="arrow-down-tray" :href="route('admin.import.report', [$run, 'pdf'])">PDF</flux:button>
                        @if ($run->mode === ImportMode::LIVE)
                            @can('import.rollback')<flux:modal.trigger name="rollback"><flux:button size="xs" variant="danger" icon="arrow-uturn-left">{{ __('import.rollback') }}</flux:button></flux:modal.trigger>@endcan
                        @endif
                    </div>
                @endif
            </div>

            @if ($active)
                <div>
                    <div class="h-2 w-full overflow-hidden rounded bg-zinc-100 dark:bg-zinc-800"><div class="h-2 bg-teal-600" style="width: {{ $run->progress_total ? min(100, round($run->progress_done / $run->progress_total * 100)) : 0 }}%"></div></div>
                    <flux:text size="sm">{{ $run->stage }} · {{ $run->progress_done }} / {{ $run->progress_total }}</flux:text>
                </div>
            @endif

            @if ($run->status === ImportStatus::DONE || $run->status === ImportStatus::ROLLED_BACK)
                <table class="w-full text-sm">
                    <thead class="text-xs text-zinc-500"><tr><th class="text-start">{{ __('import.record_type') }}</th><th class="text-end">{{ __('import.in_source') }}</th><th class="text-end">{{ __('import.imported') }}</th></tr></thead>
                    <tbody>
                        @foreach ((array) $run->counts_by_source as $entity => $n)
                            <tr><td>{{ $entities[$entity]['label'] }}</td><td class="text-end tabular-nums">{{ $n }}</td><td class="text-end tabular-nums {{ ($run->counts_imported[$entity] ?? 0) < $n ? 'text-amber-600' : '' }}">{{ $run->counts_imported[$entity] ?? 0 }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($rec)
                    <flux:callout :variant="$rec['matches'] ? 'success' : 'danger'" :icon="$rec['matches'] ? 'check-circle' : 'exclamation-triangle'">
                        {{ __('import.outstanding', ['source' => \App\Services\Billing\Money::format($rec['outstandingSource']), 'new' => \App\Services\Billing\Money::format($rec['outstandingNew'])]) }}
                        — {{ $rec['matches'] ? __('import.matches') : __('import.no_match') }}
                    </flux:callout>
                @endif
                <flux:text>{{ __('import.summary', ['errors' => $report['errorCount'] ?? 0, 'duplicates' => count($report['duplicates'] ?? []), 'orphans' => count($report['orphans'] ?? []), 'consents' => $report['consents'] ?? 0]) }}</flux:text>
            @endif

            @if ($run->errors)
                <details><summary class="cursor-pointer text-sm font-medium">{{ __('import.errors') }} ({{ $report['errorCount'] ?? count($run->errors) }})</summary>
                    <ul class="mt-2 max-h-64 overflow-y-auto text-xs" data-test="import-errors">
                        @foreach ($run->errors as $e)<li>{{ $e['entity'] }} · {{ __('import.row') }} {{ $e['row'] }}: {{ $e['message'] }}</li>@endforeach
                    </ul>
                </details>
            @endif
            @if (! empty($report['duplicates']))
                <details><summary class="cursor-pointer text-sm font-medium">{{ __('import.duplicate_list') }} ({{ count($report['duplicates']) }})</summary>
                    <ul class="mt-2 max-h-48 overflow-y-auto text-xs">
                        @foreach ($report['duplicates'] as $d)<li>{{ $d['entity'] }} · {{ __('import.row') }} {{ $d['row'] }}: {{ __('import.same_'.$d['matched_by']) }} → {{ $d['action'] }}</li>@endforeach
                    </ul>
                </details>
            @endif
            @if (! empty($report['warnings']))
                <details><summary class="cursor-pointer text-sm font-medium">{{ __('import.warnings') }}</summary>
                    <ul class="mt-2 text-xs">@foreach ($report['warnings'] as $w)<li>{{ $w }}</li>@endforeach</ul>
                </details>
            @endif
        </div>
    @endif

    @if ($this->pendingConsents > 0)
        <flux:callout icon="information-circle">{{ __('import.consents_note', ['count' => $this->pendingConsents]) }}</flux:callout>
    @endif

    @if ($this->runs->isNotEmpty())
        <div class="rounded-xl border border-zinc-200 dark:border-zinc-700">
            <div class="border-b border-zinc-200 px-4 py-2 font-medium dark:border-zinc-700">{{ __('import.history') }}</div>
            <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                @foreach ($this->runs as $r)
                    <li class="flex items-center justify-between px-4 py-2" wire:key="run-{{ $r->id }}">
                        <span>{{ $r->created_at->format('j M Y H:i') }} · {{ $r->mode->value }} · {{ $r->status->value }}</span>
                        <flux:button size="xs" variant="ghost" wire:click="select('{{ $r->id }}')">{{ __('import.open') }}</flux:button>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <flux:modal name="rollback" class="w-full max-w-md">
        <div class="space-y-4">
            <flux:heading size="lg">{{ __('import.rollback') }}</flux:heading>
            <flux:text>{{ __('import.rollback_confirm') }}</flux:text>
            <flux:button variant="danger" wire:click="rollback">{{ __('import.rollback') }}</flux:button>
        </div>
    </flux:modal>
</section>
