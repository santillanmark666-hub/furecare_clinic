<?php

namespace App\Console\Commands;

use App\Models\Owner;
use App\Models\User;
use App\Services\Owners\OwnerSearch;
use App\Services\Pets\PetTimeline;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Times the main screens against the current database (SPEC 8: under 2 seconds, owner page under
 * 1.5 seconds). Use with `php artisan db:seed --class=PerformanceSeeder` (50,000 pets).
 */
class PerformanceCheck extends Command
{
    protected $signature = 'perf:check';

    protected $description = 'Time the main screens against the current database';

    public function handle(): int
    {
        $user = User::query()->where('role', 'FRONT_DESK')->first() ?? User::query()->first();
        if (! $user) {
            $this->error('No user found; run the seeders first.');

            return self::FAILURE;
        }
        Auth::guard('web')->setUser($user);

        $this->line('Database holds '.DB::table('pets')->count().' pets, '.DB::table('owners')->count().' owners, '.DB::table('visits')->count().' visits.');

        $owner = Owner::query()->has('pets')->orderBy('id')->skip(1000)->firstOrFail();
        $pet = $owner->pets()->firstOrFail();
        $kernel = app(Kernel::class);
        $page = function (string $uri) use ($kernel): Closure {
            return function () use ($kernel, $uri): void {
                $response = $kernel->handle(Request::create($uri));
                if ($response->getStatusCode() !== 200) {
                    throw new RuntimeException("{$uri} answered {$response->getStatusCode()}");
                }
            };
        };

        $slow = 0;
        foreach ([
            'Owner search by name' => [fn () => app(OwnerSearch::class)->search('Perf Owner 0123'), 2000],
            'Owner search by pet name' => [fn () => app(OwnerSearch::class)->search('PerfPet4999'), 2000],
            'Owner search by mobile' => [fn () => app(OwnerSearch::class)->search('0900 0001234'), 2000],
            'Owners page with a search' => [$page('/owners?search='.urlencode('Perf Owner 0123')), 2000],
            'Owner page' => [$page('/owners/'.$owner->id), 1500],
            'Pet timeline (all types)' => [fn () => app(PetTimeline::class)->for($pet, $user), 1500],
            'Today dashboard' => [$page('/today'), 2000],
            'Billing list' => [$page('/billing'), 2000],
            'Reminders board' => [$page('/reminders'), 2000],
        ] as $label => [$run, $limit]) {
            $run(); // warm up (compiles views)
            $start = microtime(true);
            $run();
            $ms = (int) round((microtime(true) - $start) * 1000);
            $ok = $ms <= $limit;
            $slow += $ok ? 0 : 1;
            $this->line(sprintf('%-30s %5d ms  %s', $label, $ms, $ok ? 'ok' : "SLOW (limit {$limit} ms)"));
        }

        return $slow === 0 ? self::SUCCESS : self::FAILURE;
    }
}
