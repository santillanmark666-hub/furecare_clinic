<?php

namespace App\Jobs;

use App\Models\ImportRun;
use App\Services\Import\ImportRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Runs an import in the background so the browser does not wait (SPEC 6.9). */
class RunImport implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public string $runId) {}

    public function handle(ImportRunner $runner): void
    {
        $runner->execute(ImportRun::query()->findOrFail($this->runId));
    }
}
