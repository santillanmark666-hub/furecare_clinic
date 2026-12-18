<?php

namespace App\Services\Pets;

use App\Enums\AccessAction;
use App\Enums\AppointmentStatus;
use App\Enums\PetStatus;
use App\Enums\ReminderStatus;
use App\Models\Appointment;
use App\Models\Pet;
use App\Models\Reminder;
use App\Services\AccessLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Marks a pet deceased or transferred (SPEC 6.1): cancels its future reminders
 * and appointments. The screen asks for confirmation before calling this.
 */
final class ChangePetStatus
{
    public function __construct(private readonly AccessLogger $accessLog) {}

    /** @return array{reminders: int, appointments: int} */
    public function __invoke(Pet $pet, PetStatus $status, CarbonInterface $date): array
    {
        return DB::transaction(function () use ($pet, $status, $date): array {
            $pet->forceFill(['status' => $status, 'status_date' => $date->toDateString()])->save();

            $cancelled = ['reminders' => 0, 'appointments' => 0];

            if ($status !== PetStatus::ACTIVE) {
                $reason = __('owners.pet_status.cancel_reason', ['status' => __('owners.pet_statuses.'.$status->value)]);

                $cancelled['reminders'] = Reminder::query()
                    ->where('pet_id', $pet->id)
                    ->whereIn('status', [ReminderStatus::SCHEDULED, ReminderStatus::QUEUED])
                    ->update(['status' => ReminderStatus::CANCELLED, 'error' => $reason, 'updated_at' => now()]);

                $cancelled['appointments'] = Appointment::query()
                    ->where('pet_id', $pet->id)
                    ->where('starts_at', '>=', now())
                    ->whereIn('status', [AppointmentStatus::REQUESTED, AppointmentStatus::BOOKED, AppointmentStatus::CONFIRMED])
                    ->update(['status' => AppointmentStatus::CANCELLED, 'cancel_reason' => $reason, 'updated_at' => now()]);
            }

            $this->accessLog->log(AccessAction::UPDATE, $pet, ownerId: $pet->owner_id, details: [
                'change' => 'status',
                'status' => $status->value,
                'cancelled_reminders' => $cancelled['reminders'],
                'cancelled_appointments' => $cancelled['appointments'],
            ]);

            return $cancelled;
        });
    }
}
