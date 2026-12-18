<?php

namespace App\Services\Appointments;

use App\Enums\AccessAction;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\PetStatus;
use App\Enums\Species;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Visit;
use App\Services\AccessLogger;
use App\Services\Owners\RecordConsents;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Walk-in queue and check-in (SPEC 6.5). Checking in gives the appointment the
 * day's next queue number, puts the pet straight into consultation (the clinic
 * has no separate waiting step) and opens a visit.
 */
final class CheckIn
{
    public function __construct(
        private readonly AccessLogger $accessLog,
        private readonly AppointmentScheduler $scheduler,
    ) {}

    public function checkIn(Appointment $appointment): Visit
    {
        if (! in_array($appointment->status, AppointmentScheduler::OPEN, true)) {
            throw new InvalidArgumentException(__('appointments.cannot_check_in'));
        }
        if ($appointment->pet_id === null) {
            throw new InvalidArgumentException(__('appointments.pet_needed'));
        }

        return DB::transaction(function () use ($appointment): Visit {
            $appointment->forceFill([
                // The clinic has no separate waiting step: arriving pets go straight into consultation.
                'status' => AppointmentStatus::IN_CONSULTATION,
                'queue_number' => $this->nextQueueNumber($appointment->branch_id),
            ])->save();

            $visit = Visit::query()->create([
                'branch_id' => $appointment->branch_id,
                'pet_id' => $appointment->pet_id,
                'appointment_id' => $appointment->id,
                'vet_id' => $appointment->vet_id,
                'started_at' => now(),
                'reason' => $appointment->notes ?? $appointment->serviceType?->name,
                'status' => VisitStatus::OPEN,
            ]);

            $this->accessLog->log(AccessAction::UPDATE, $appointment, ownerId: $appointment->owner_id, details: [
                'change' => 'checked_in',
                'queue_number' => $appointment->queue_number,
                'visit_id' => $visit->id,
            ]);

            return $visit;
        });
    }

    /**
     * Registers a walk-in client from the queue page (UAT feedback): the owner's
     * name, an optional mobile number and the pet. With $owner given, only the
     * new pet is added to that client. The data consent is given verbally at
     * the counter; the rest of the record can be filled in later.
     */
    public function registerClient(string $ownerName, ?string $mobile, string $petName, Species $species, ?Owner $owner = null): Pet
    {
        $clean = fn (string $v): string => trim(preg_replace('/\s+/', ' ', $v) ?? $v);

        return DB::transaction(function () use ($clean, $ownerName, $mobile, $petName, $species, $owner): Pet {
            if ($owner === null) {
                $owner = Owner::query()->create(['full_name' => $clean($ownerName), 'mobile' => PhoneNumber::normalize($mobile)]);
                $this->accessLog->log(AccessAction::CREATE, $owner, details: ['source' => 'walk_in']);
                app(RecordConsents::class)($owner, [
                    ConsentType::DATA_PROCESSING->value => true,
                    ConsentType::REMINDERS->value => false,
                ], ConsentMethod::VERBAL, now());
            }

            $pet = $owner->pets()->create(['name' => $clean($petName), 'species' => $species, 'status' => PetStatus::ACTIVE]);
            $this->accessLog->log(AccessAction::CREATE, $pet, ownerId: $owner->id, details: ['source' => 'walk_in']);

            return $pet;
        });
    }

    /** A walk-in: an appointment starting now, checked in straight away. */
    public function walkIn(Pet $pet, ?string $vetId, ?string $serviceTypeId, ?string $notes, int $durationMinutes = 30): Visit
    {
        return DB::transaction(function () use ($pet, $vetId, $serviceTypeId, $notes, $durationMinutes): Visit {
            $appointment = $this->scheduler->book([
                'owner_id' => $pet->owner_id,
                'pet_id' => $pet->id,
                'vet_id' => $vetId,
                'service_type_id' => $serviceTypeId,
                'starts_at' => now(),
                'duration_minutes' => $durationMinutes,
                'source' => AppointmentSource::WALK_IN,
                'notes' => $notes,
            ], queueOnly: true); // walk-ins join the queue; they do not take a calendar slot

            return $this->checkIn($appointment);
        });
    }

    private function nextQueueNumber(string $branchId): int
    {
        // Lock the branch row so two check-ins at once never get the same number.
        Branch::query()->whereKey($branchId)->lockForUpdate()->first();

        $max = Appointment::query()
            ->where('branch_id', $branchId)
            ->whereBetween('starts_at', [today()->startOfDay(), today()->endOfDay()])
            ->max('queue_number');

        return ((int) $max) + 1;
    }
}
