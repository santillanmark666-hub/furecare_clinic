<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Models\User;

/** Staff accounts: ADMIN only (SPEC 4, 6.8). */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return Permissions::allows($actor->role, 'staff.manage');
    }

    public function create(User $actor): bool
    {
        return Permissions::allows($actor->role, 'staff.manage');
    }

    public function update(User $actor, User $target): bool
    {
        return Permissions::allows($actor->role, 'staff.manage');
    }

    /** An admin cannot deactivate their own account, so the clinic is never locked out. */
    public function deactivate(User $actor, User $target): bool
    {
        return Permissions::allows($actor->role, 'staff.manage') && $actor->id !== $target->id;
    }

    public function resetPassword(User $actor, User $target): bool
    {
        return Permissions::allows($actor->role, 'staff.manage');
    }
}
