<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * One fake account per role. All share the development password below, which is
 * also listed in README.md. These accounts exist only in development databases.
 *
 * The admin must set up two-step login (an authenticator app) at first sign-in.
 */
class StaffSeeder extends Seeder
{
    public const DEV_PASSWORD = 'FurCareDemo!2026';

    public function run(): void
    {
        $branchId = Branch::query()->orderBy('created_at')->value('id');

        $accounts = [
            ['Ana Admin (demo)', 'admin@example.test', Role::ADMIN],
            ['Dr. Victor Vet (demo)', 'vet@example.test', Role::VET],
            ['Dr. Vera Vet (demo)', 'vet2@example.test', Role::VET],
            ['Fiona Frontdesk (demo)', 'frontdesk@example.test', Role::FRONT_DESK],
        ];

        foreach ($accounts as [$name, $email, $role]) {
            $user = User::query()->firstOrNew(['email' => $email]);
            $user->fill([
                'name' => $name,
                'role' => $role,
                'password' => self::DEV_PASSWORD,
                'branch_ids' => $branchId ? [$branchId] : [],
                'active' => true,
                'must_change_password' => false,
            ]);
            $user->email_verified_at ??= now();
            $user->save();
        }
    }
}
