<?php

namespace Database\Seeders;

use App\Support\CurrentClinic;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bulk fake data for the performance check (SPEC 8): about 20,000 owners, 50,000 pets, 50,000
 * visits and 50,000 vaccinations. Not part of the normal seed. Run on a throw-away database:
 *
 *   php artisan db:seed --class=PerformanceSeeder
 *
 * then `php artisan perf:check`, then `php artisan migrate:fresh --seed` to go back to the demo.
 * Names, numbers and addresses are made up and obviously fake.
 */
class PerformanceSeeder extends Seeder
{
    public const OWNERS = 20000;

    public const PETS = 50000;

    public function run(): void
    {
        if (app()->isProduction()) {
            return;
        }
        mt_srand(50000);
        $branch = app(CurrentClinic::class)->branch()->id;
        $now = now()->toDateTimeString();
        $species = ['DOG', 'CAT', 'DOG', 'CAT', 'BIRD', 'RABBIT'];
        $ulid = fn () => strtolower((string) Str::ulid());

        $ownerIds = [];
        foreach (array_chunk(range(1, self::OWNERS), 1000) as $chunk) {
            $rows = [];
            foreach ($chunk as $n) {
                $id = $ulid();
                $ownerIds[] = $id;
                $rows[] = ['id' => $id, 'full_name' => 'Perf Owner '.str_pad((string) $n, 6, '0', STR_PAD_LEFT), 'mobile' => '+63900'.str_pad((string) $n, 7, '0', STR_PAD_LEFT),
                    'email' => "perf$n@example.test", 'address' => $n.' Sample Street', 'preferred_channel' => 'SMS', 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('owners')->insert($rows);
        }

        $petIds = [];
        foreach (array_chunk(range(1, self::PETS), 1000) as $chunk) {
            $rows = [];
            foreach ($chunk as $n) {
                $id = $ulid();
                $petIds[] = $id;
                $rows[] = ['id' => $id, 'owner_id' => $ownerIds[($n - 1) % self::OWNERS], 'name' => 'PerfPet'.$n, 'species' => $species[$n % 6], 'sex' => 'UNKNOWN', 'status' => 'ACTIVE',
                    'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('pets')->insert($rows);
        }

        foreach (array_chunk($petIds, 1000) as $chunk) {
            $visits = [];
            $care = [];
            foreach ($chunk as $i => $petId) {
                $date = now()->subDays(mt_rand(1, 3650));
                $visits[] = ['id' => $ulid(), 'branch_id' => $branch, 'pet_id' => $petId, 'started_at' => $date, 'reason' => 'Perf visit', 'status' => 'SIGNED', 'signed_at' => $date,
                    'imported' => 0, 'created_at' => $now, 'updated_at' => $now];
                $care[] = ['id' => $ulid(), 'pet_id' => $petId, 'kind' => 'VACCINE', 'given_at' => $date->toDateString(), 'next_due_date' => $date->addYear()->toDateString(), 'no_follow_up' => 0,
                    'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('visits')->insert($visits);
            DB::table('care_records')->insert($care);
        }
    }
}
