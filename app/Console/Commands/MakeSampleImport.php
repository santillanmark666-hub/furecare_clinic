<?php

namespace App\Console\Commands;

use App\Services\Import\SampleExport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class MakeSampleImport extends Command
{
    protected $signature = 'import:sample';

    protected $description = 'Write a fake export from an imaginary old system to try the import tool (fake data only)';

    public function handle(): int
    {
        $dir = Storage::disk('local')->path('sample-export');
        SampleExport::write($dir);
        $this->info('Fake export written to '.$dir);
        $this->line('Upload the .csv files and attachments.zip on Admin → Import old data. Dates are d/m/Y and amounts are in pesos.');

        return self::SUCCESS;
    }
}
