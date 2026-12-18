<?php

namespace App\Policies;

use App\Auth\Permissions;
use App\Enums\VisitStatus;
use App\Models\User;
use App\Models\Visit;

/** Visit notes: vets write and sign; signed visits only take addenda (SPEC 4, 6.3). */
class VisitPolicy
{
    /** Full SOAP notes and diagnoses. Front desk sees the visit reason only. */
    public function viewNotes(User $user, Visit $visit): bool
    {
        return Permissions::allows($user->role, 'visits.view-notes');
    }

    public function viewReason(User $user, Visit $visit): bool
    {
        return Permissions::allows($user->role, 'visits.view-reason');
    }

    public function create(User $user): bool
    {
        return Permissions::allows($user->role, 'visits.create');
    }

    public function update(User $user, Visit $visit): bool
    {
        return Permissions::allows($user->role, 'visits.edit')
            && $visit->status === VisitStatus::OPEN
            && ! $visit->imported;
    }

    public function sign(User $user, Visit $visit): bool
    {
        return Permissions::allows($user->role, 'visits.sign') && $visit->status === VisitStatus::OPEN;
    }

    public function addAddendum(User $user, Visit $visit): bool
    {
        return Permissions::allows($user->role, 'visits.add-addendum')
            && ($visit->status === VisitStatus::SIGNED || $visit->imported);
    }
}
