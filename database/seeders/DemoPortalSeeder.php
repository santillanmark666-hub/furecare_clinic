<?php

namespace Database\Seeders;

use App\Models\Owner;
use Illuminate\Database\Seeder;

/**
 * Switches the owner portal on for two demo owners so it can be tried straight away. Sign in at
 * /portal/login with 0900 000 1002 (two pets) or 0900 000 1004; the code is shown on the page
 * while the site is not in production.
 */
class DemoPortalSeeder extends Seeder
{
    public function run(): void
    {
        Owner::query()->whereIn('mobile', ['+639000001002', '+639000001004'])->update(['portal_enabled_at' => now()]);
    }
}
