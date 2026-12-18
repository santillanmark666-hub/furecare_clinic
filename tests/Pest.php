<?php

use App\Enums\Role;
use App\Models\User;
use App\Support\CurrentClinic;
use Database\Seeders\ClinicSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
| Feature tests run against the MySQL/MariaDB test database (vetrecords_test),
| not SQLite, so triggers and JSON behave as in production (SPEC 2).
*/
pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/** A demo branch with default settings. */
function seedClinic(): void
{
    (new ClinicSeeder)->run();
    app(CurrentClinic::class)->forget();
}

/** A signed-in-ready staff member of the given role (admins come with two-step login set up). */
function staff(Role $role = Role::FRONT_DESK, array $attributes = []): User
{
    return User::factory()->role($role)->create($attributes);
}
