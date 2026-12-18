<?php

namespace App\Services\Appointments;

use App\Models\Appointment;
use RuntimeException;

/** The vet already has an appointment that overlaps the requested time (SPEC 6.5). */
final class SlotTaken extends RuntimeException
{
    public function __construct(public readonly Appointment $conflict)
    {
        parent::__construct(__('appointments.overlap', [
            'time' => $conflict->starts_at->format('H:i'),
            'pet' => $conflict->pet->name ?? $conflict->owner->full_name ?? '',
        ]));
    }
}
