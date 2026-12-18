<?php

namespace App\Services\Appointments;

use App\Enums\AccessAction;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AccessLogger;
use App\Support\CurrentClinic;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Books, moves and cancels appointments (SPEC 6.5). Overlapping bookings for the
 * same vet are refused unless an admin or the front desk overrides. The vet's appointments for that
 * day are row-locked while checking, so two people cannot book the same slot at once.
 */
final class AppointmentScheduler
{
    /** Statuses that occupy the vet's time. */
    public const OCCUPYING = [
        AppointmentStatus::REQUESTED,
        AppointmentStatus::BOOKED,
        AppointmentStatus::CONFIRMED,
        AppointmentStatus::CHECKED_IN,
        AppointmentStatus::IN_CONSULTATION,
        AppointmentStatus::DONE,
    ];

    /** Statuses that can still be moved or cancelled. */
    public const OPEN = [AppointmentStatus::REQUESTED, AppointmentStatus::BOOKED, AppointmentStatus::CONFIRMED];

    public function __construct(
        private readonly AccessLogger $accessLog,
        private readonly CurrentClinic $clinic,
    ) {}

    /**
     * $queueOnly is for walk-ins: they join the queue without taking a calendar slot, so no overlap check.
     *
     * @param  array{owner_id: string, pet_id?: string|null, vet_id?: string|null, service_type_id?: string|null,
     *               starts_at: CarbonInterface, duration_minutes: int, source: AppointmentSource,
     *               status?: AppointmentStatus, room?: string|null, notes?: string|null}  $data
     */
    public function book(array $data, bool $override = false, ?User $actor = null, bool $queueOnly = false): Appointment
    {
        if (! $queueOnly) {
            $this->guardOverride($override, $actor);
        }

        return DB::transaction(function () use ($data, $override, $queueOnly): Appointment {
            $start = CarbonImmutable::instance($data['starts_at'])->seconds(0);
            $queueOnly || $this->assertFree($data['vet_id'] ?? null, $start, (int) $data['duration_minutes'], null, $override);

            $appointment = Appointment::query()->create([
                'branch_id' => $this->clinic->branch()->id,
                'owner_id' => $data['owner_id'],
                'pet_id' => $data['pet_id'] ?? null,
                'vet_id' => $data['vet_id'] ?? null,
                'service_type_id' => $data['service_type_id'] ?? null,
                'starts_at' => $start,
                'duration_minutes' => (int) $data['duration_minutes'],
                'source' => $data['source'],
                'status' => $data['status'] ?? AppointmentStatus::BOOKED,
                'room' => $data['room'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->accessLog->log(AccessAction::CREATE, $appointment, ownerId: $appointment->owner_id, details: array_filter([
                'starts_at' => $start->toDateTimeString(),
                'vet_id' => $appointment->vet_id,
                'overlap_override' => $override ?: null,
            ]));

            return $appointment;
        });
    }

    public function move(Appointment $appointment, CarbonInterface $startsAt, ?string $vetId, bool $override = false, ?User $actor = null): Appointment
    {
        $this->guardOverride($override, $actor);

        if (! in_array($appointment->status, self::OPEN, true)) {
            throw new InvalidArgumentException(__('appointments.cannot_move'));
        }

        return DB::transaction(function () use ($appointment, $startsAt, $vetId, $override): Appointment {
            $start = CarbonImmutable::instance($startsAt)->seconds(0);
            $this->assertFree($vetId, $start, $appointment->duration_minutes, $appointment->id, $override);

            $from = $appointment->starts_at->toDateTimeString();
            $fromVet = $appointment->vet_id;
            $appointment->forceFill(['starts_at' => $start, 'vet_id' => $vetId])->save();

            $this->accessLog->log(AccessAction::UPDATE, $appointment, ownerId: $appointment->owner_id, details: array_filter([
                'change' => 'moved',
                'from' => $from,
                'to' => $start->toDateTimeString(),
                'from_vet' => $fromVet !== $vetId ? $fromVet : null,
                'to_vet' => $fromVet !== $vetId ? $vetId : null,
                'overlap_override' => $override ?: null,
            ]));

            return $appointment;
        });
    }

    public function cancel(Appointment $appointment, string $reason): void
    {
        if (! in_array($appointment->status, self::OPEN, true)) {
            throw new InvalidArgumentException(__('appointments.cannot_cancel'));
        }

        $appointment->forceFill(['status' => AppointmentStatus::CANCELLED, 'cancel_reason' => $reason])->save();
        $this->accessLog->log(AccessAction::UPDATE, $appointment, ownerId: $appointment->owner_id, details: ['change' => 'cancelled']);
    }

    public function setStatus(Appointment $appointment, AppointmentStatus $status): void
    {
        $allowed = match ($status) {
            AppointmentStatus::CONFIRMED => [AppointmentStatus::REQUESTED, AppointmentStatus::BOOKED],
            AppointmentStatus::NO_SHOW => self::OPEN,
            AppointmentStatus::IN_CONSULTATION => [AppointmentStatus::CHECKED_IN],
            AppointmentStatus::DONE => [AppointmentStatus::CHECKED_IN, AppointmentStatus::IN_CONSULTATION],
            default => [],
        };

        if (! in_array($appointment->status, $allowed, true)) {
            throw new InvalidArgumentException(__('appointments.bad_transition'));
        }

        $appointment->forceFill(['status' => $status])->save();
        $this->accessLog->log(AccessAction::UPDATE, $appointment, ownerId: $appointment->owner_id, details: ['change' => 'status', 'status' => $status->value]);
    }

    /** The first appointment that overlaps the given time for this vet, if any. */
    public function conflictFor(?string $vetId, CarbonInterface $start, int $minutes, ?string $ignoreId = null, bool $lock = false): ?Appointment
    {
        if ($vetId === null) {
            return null;
        }

        $start = CarbonImmutable::instance($start);
        $end = $start->addMinutes(max($minutes, 1));

        $query = Appointment::query()
            ->with(['pet', 'owner'])
            ->where('vet_id', $vetId)
            ->whereIn('status', self::OCCUPYING)
            ->whereBetween('starts_at', [$start->startOfDay(), $start->endOfDay()])
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->orderBy('starts_at');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get()->first(function (Appointment $a) use ($start, $end): bool {
            $aEnd = $a->starts_at->addMinutes(max($a->duration_minutes, 1));

            return $a->starts_at->lt($end) && $aEnd->gt($start);
        });
    }

    private function assertFree(?string $vetId, CarbonImmutable $start, int $minutes, ?string $ignoreId, bool $override): void
    {
        $conflict = $this->conflictFor($vetId, $start, $minutes, $ignoreId, lock: true);
        if ($conflict !== null && ! $override) {
            throw new SlotTaken($conflict);
        }
    }

    private function guardOverride(bool $override, ?User $actor): void
    {
        $actor ??= auth()->user();
        if ($override && ! ($actor instanceof User && $actor->can('appointments.override-overlap'))) {
            throw new InvalidArgumentException(__('appointments.override_admin_only'));
        }
    }
}
