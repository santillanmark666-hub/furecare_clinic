<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Models\ClinicSettings;
use App\Models\User;

class ClinicSettingsPolicy
{
    public function view(User $user, ClinicSettings $settings): bool
    {
        return Permissions::allows($user->role, 'settings.manage');
    }

    public function update(User $user, ClinicSettings $settings): bool
    {
        return Permissions::allows($user->role, 'settings.manage');
    }
}
