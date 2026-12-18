<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Models\User;

class AccessLogPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows($user->role, 'access-log.view');
    }

    public function export(User $user): bool
    {
        return Permissions::allows($user->role, 'access-log.export');
    }
}
