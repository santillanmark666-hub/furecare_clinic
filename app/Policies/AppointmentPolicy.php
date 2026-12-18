<?php

namespace App\Policies;

use App\Models\Appointment;
use App\Models\User;

/** SPEC 6.8: front desk and admin manage all appointments; vets manage their own (or unassigned ones). */
class AppointmentPolicy
{
    public function view(User $user, Appointment $appointment): bool
    {
        return $user->can('appointments.view');
    }

    public function update(User $user, Appointment $appointment): bool
    {
        if ($user->can('appointments.manage-all')) {
            return true;
        }

        return $user->can('appointments.manage-own')
            && ($appointment->vet_id === null || $appointment->vet_id === $user->id);
    }
}
