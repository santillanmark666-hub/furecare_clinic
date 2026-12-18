<?php

namespace App\Console\Commands;

use App\Services\AccessLogVerifier;
use Illuminate\Console\Command;

class VerifyAccessLog extends Command
{
    protected $signature = 'accesslog:verify';

    protected $description = 'Check the access log hash chain for edited, removed or inserted rows';

    public function handle(AccessLogVerifier $verifier): int
    {
        $result = $verifier->verify();

        if ($result['problems'] === []) {
            $this->info("Access log OK: {$result['rows']} rows, chain unbroken.");

            return self::SUCCESS;
        }

        $this->error('Access log chain is BROKEN. Someone changed the log outside the app.');
        foreach ($result['problems'] as $problem) {
            $this->line(' - '.$problem);
        }
        $this->line('See SECURITY.md for the breach response steps.');

        return self::FAILURE;
    }
}
