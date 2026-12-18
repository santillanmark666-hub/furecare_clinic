<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Models\Owner;
use App\Models\User;

class OwnerPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows($user->role, 'owners.view');
    }

    public function view(User $user, Owner $owner): bool
    {
        return Permissions::allows($user->role, 'owner-page.view');
    }

    public function create(User $user): bool
    {
        return Permissions::allows($user->role, 'owners.edit');
    }

    public function update(User $user, Owner $owner): bool
    {
        return Permissions::allows($user->role, 'owners.edit') && $owner->anonymised_at === null;
    }

    public function archive(User $user, Owner $owner): bool
    {
        return $user->isAdmin();
    }

    public function anonymise(User $user, Owner $owner): bool
    {
        return Permissions::allows($user->role, 'data-requests.manage');
    }

    public function viewRecentAccess(User $user, Owner $owner): bool
    {
        return Permissions::allows($user->role, 'owner-page.recent-access');
    }
}
