<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Models\Pet;
use App\Models\User;

class PetPolicy
{
    public function view(User $user, Pet $pet): bool
    {
        return Permissions::allows($user->role, 'pets.view');
    }

    public function create(User $user): bool
    {
        return Permissions::allows($user->role, 'pets.edit');
    }

    public function update(User $user, Pet $pet): bool
    {
        return Permissions::allows($user->role, 'pets.edit');
    }
}
