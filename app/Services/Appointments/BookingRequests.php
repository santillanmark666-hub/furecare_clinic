<?php

namespace App\Services\Appointments;

use App\Enums\AccessAction;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingRequestStatus;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\PetStatus;
use App\Enums\Species;
use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\User;
use App\Services\AccessLogger;
use App\Services\Owners\RecordConsents;
use App\Support\CurrentClinic;
use App\Support\PhoneNumber;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Public booking requests (SPEC 6.5): an owner submits the form without logging in,
 * front desk confirms it into an appointment (matching or creating the owner and
 * pet) or declines it, and the owner gets an SMS either way.
 */
final class BookingRequests
{
    public function __construct(
        private readonly AccessLogger $accessLog,
        private readonly CurrentClinic $clinic,
        private readonly AppointmentScheduler $scheduler,
        private readonly RecordConsents $consents,
        private readonly BookingNotifier $notifier,
    ) {}

    /**
     * @param  array{branch_id?: string|null, owner_name: string, mobile: string, email?: string|null, pet_name: string, species?: string|null,
     *               preferred_date?: string|null, preferred_time?: string|null, reason?: string|null,
     *               consent_data: bool, consent_reminders?: bool, reminder_id?: string|null}  $data
     */
    public function submit(array $data): BookingRequest
    {
        $request = BookingRequest::query()->create([
            'branch_id' => $data['branch_id'] ?? $this->clinic->branch()->id,
            'owner_name' => trim($data['owner_name']),
            'mobile' => PhoneNumber::normalize($data['mobile']) ?? $data['mobile'],
            'email' => $data['email'] ?? null,
            'pet_name' => trim($data['pet_name']),
            'species' => $data['species'] ?? null,
            'preferred_date' => $data['preferred_date'] ?? null,
            'preferred_time' => $data['preferred_time'] ?? null,
            'reason' => $data['reason'] ?? null,
            'reminder_id' => $data['reminder_id'] ?? null,
            'consent_data' => (bool) $data['consent_data'],
            'consent_reminders' => (bool) ($data['consent_reminders'] ?? false),
            'status' => BookingRequestStatus::NEW,
        ]);

        $this->accessLog->log(AccessAction::CREATE, $request, details: ['source' => 'public_booking_form']);

        return $request;
    }

    /**
     * Owners whose mobile or email matches the request, for front desk to pick from.
     *
     * @return Collection<int, Owner>
     */
    public function matchingOwners(BookingRequest $request): Collection
    {
        return Owner::query()
            ->whereNull('anonymised_at')
            ->where(fn ($q) => $q->where('mobile', $request->mobile)
                ->when($request->email, fn ($q) => $q->orWhere('email', $request->email)))
            ->with('pets')
            ->limit(5)
            ->get();
    }

    /**
     * Confirms the request into a CONFIRMED appointment. Without $ownerId a new owner is
     * created from the request (with the consent given on the form); without $petId a
     * new pet is added to that owner.
     */
    public function confirm(
        BookingRequest $request,
        CarbonInterface $startsAt,
        ?string $vetId,
        int $durationMinutes,
        ?string $ownerId = null,
        ?string $petId = null,
        ?string $serviceTypeId = null,
        bool $override = false,
        ?User $actor = null,
    ): Appointment {
        $this->assertNew($request);

        $appointment = DB::transaction(function () use ($request, $startsAt, $vetId, $durationMinutes, $ownerId, $petId, $serviceTypeId, $override, $actor): Appointment {
            $owner = $ownerId !== null
                ? Owner::query()->findOrFail($ownerId)
                : $this->createOwner($request);

            $pet = $petId !== null
                ? $owner->pets()->findOrFail($petId)
                : $this->createPet($owner, $request);

            $appointment = $this->scheduler->book([
                'owner_id' => $owner->id,
                'pet_id' => $pet->id,
                'vet_id' => $vetId,
                'service_type_id' => $serviceTypeId,
                'starts_at' => $startsAt,
                'duration_minutes' => $durationMinutes,
                'source' => $request->reminder_id ? AppointmentSource::REMINDER_LINK : AppointmentSource::ONLINE,
                'status' => AppointmentStatus::CONFIRMED,
                'notes' => $request->reason,
            ], $override, $actor);

            $request->forceFill([
                'status' => BookingRequestStatus::CONFIRMED,
                'appointment_id' => $appointment->id,
                'handled_by_id' => ($actor ?? auth()->user())?->getAuthIdentifier(),
                'handled_at' => now(),
            ])->save();

            $this->accessLog->log(AccessAction::UPDATE, $request, ownerId: $owner->id, details: [
                'change' => 'confirmed',
                'appointment_id' => $appointment->id,
            ]);

            return $appointment;
        });

        $this->notifier->confirmed($request, $appointment->load('pet'));

        return $appointment;
    }

    public function decline(BookingRequest $request, string $reason, ?User $actor = null): void
    {
        $this->assertNew($request);

        $request->forceFill([
            'status' => BookingRequestStatus::DECLINED,
            'decline_reason' => $reason,
            'handled_by_id' => ($actor ?? auth()->user())?->getAuthIdentifier(),
            'handled_at' => now(),
        ])->save();

        $this->accessLog->log(AccessAction::UPDATE, $request, details: ['change' => 'declined']);
        $this->notifier->declined($request);
    }

    private function createOwner(BookingRequest $request): Owner
    {
        if (! $request->consent_data) {
            throw new InvalidArgumentException(__('appointments.booking.no_consent'));
        }

        $owner = Owner::query()->create([
            'full_name' => $request->owner_name,
            'mobile' => $request->mobile,
            'email' => $request->email,
        ]);

        ($this->consents)($owner, [
            ConsentType::DATA_PROCESSING->value => true,
            ConsentType::REMINDERS->value => $request->consent_reminders,
        ], ConsentMethod::ONLINE, $request->created_at ?? now());

        $this->accessLog->log(AccessAction::CREATE, $owner, details: ['source' => 'booking_request']);

        return $owner;
    }

    private function createPet(Owner $owner, BookingRequest $request): Pet
    {
        $pet = $owner->pets()->create([
            'name' => $request->pet_name,
            'species' => $request->species ?? Species::OTHER,
            'status' => PetStatus::ACTIVE,
        ]);
        $this->accessLog->log(AccessAction::CREATE, $pet, ownerId: $owner->id, details: ['source' => 'booking_request']);

        return $pet;
    }

    private function assertNew(BookingRequest $request): void
    {
        if ($request->status !== BookingRequestStatus::NEW) {
            throw new InvalidArgumentException(__('appointments.booking.already_handled'));
        }
    }
}
