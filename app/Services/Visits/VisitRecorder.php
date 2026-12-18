<?php

namespace App\Services\Visits;

use App\Enums\AccessAction;
use App\Enums\AppointmentStatus;
use App\Enums\VisitStatus;
use App\Models\Diagnosis;
use App\Models\Pet;
use App\Models\ProcedureDone;
use App\Models\User;
use App\Models\Visit;
use App\Models\VisitAddendum;
use App\Models\WeightRecord;
use App\Services\AccessLogger;
use App\Services\Billing\Invoices;
use App\Support\CurrentClinic;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Visit notes (SPEC 6.3): vitals, SOAP, diagnoses, procedures and follow-up while
 * OPEN; signing makes the visit read only, and later corrections are addenda.
 */
final class VisitRecorder
{
    /** Fields the visit form may change. */
    public const FIELDS = ['reason', 'weight_kg', 'temperature_c', 'heart_rate', 'respiratory_rate', 'subjective', 'objective', 'assessment', 'plan', 'follow_up_date'];

    public function __construct(
        private readonly AccessLogger $accessLog,
        private readonly CurrentClinic $clinic,
    ) {}

    public function start(Pet $pet, ?User $vet, ?string $reason = null): Visit
    {
        $visit = Visit::query()->create([
            'branch_id' => $this->clinic->branch()->id,
            'pet_id' => $pet->id,
            'vet_id' => $vet?->id,
            'started_at' => now(),
            'reason' => $reason,
            'status' => VisitStatus::OPEN,
        ]);
        $this->accessLog->log(AccessAction::CREATE, $visit, ownerId: $pet->owner_id);

        return $visit;
    }

    /**
     * Saves the form. Returns false when nothing changed (autosave every 10 seconds
     * calls this, and unchanged saves are not written or logged).
     *
     * @param  array<string, mixed>  $data
     */
    public function save(Visit $visit, array $data): bool
    {
        $this->assertOpen($visit);

        $visit->fill(array_intersect_key($data, array_flip(self::FIELDS)));
        if (! $visit->isDirty()) {
            return false;
        }

        $changed = array_keys($visit->getDirty());

        DB::transaction(function () use ($visit): void {
            $visit->save();
            $this->syncWeight($visit);
        });

        $this->accessLog->log(AccessAction::UPDATE, $visit, ownerId: $visit->pet->owner_id, details: ['fields' => $changed]);

        return true;
    }

    public function addDiagnosis(Visit $visit, string $text): Diagnosis
    {
        $this->assertOpen($visit);

        return $visit->diagnoses()->create(['text' => mb_substr(trim($text), 0, 500)]);
    }

    public function removeDiagnosis(Visit $visit, string $diagnosisId): void
    {
        $this->assertOpen($visit);
        $visit->diagnoses()->whereKey($diagnosisId)->firstOrFail()->delete();
    }

    public function addProcedure(Visit $visit, string $serviceTypeId, int $quantity, ?string $notes): ProcedureDone
    {
        $this->assertOpen($visit);

        return $visit->procedures()->create([
            'service_type_id' => $serviceTypeId,
            'quantity' => max(1, $quantity),
            'notes' => $notes,
        ]);
    }

    public function removeProcedure(Visit $visit, string $procedureId): void
    {
        $this->assertOpen($visit);
        $visit->procedures()->whereKey($procedureId)->firstOrFail()->delete();
    }

    public function sign(Visit $visit, User $vet): void
    {
        $this->assertOpen($visit);

        // SPEC 6.4: every care item needs a next due date or "no follow-up" with a reason.
        $missing = $visit->careRecords()->whereNull('next_due_date')->where('no_follow_up', false)->count();
        if ($missing > 0) {
            throw new InvalidArgumentException(trans_choice('care.sign_blocked', $missing, ['count' => $missing]));
        }

        DB::transaction(function () use ($visit, $vet): void {
            $visit->forceFill([
                'status' => VisitStatus::SIGNED,
                'signed_at' => now(),
                'signed_by_id' => $vet->id,
                'vet_id' => $visit->vet_id ?? $vet->id,
            ])->save();

            $appointment = $visit->appointment;
            if ($appointment && in_array($appointment->status, [AppointmentStatus::CHECKED_IN, AppointmentStatus::IN_CONSULTATION], true)) {
                $appointment->forceFill(['status' => AppointmentStatus::DONE])->save();
            }
        });

        $this->accessLog->log(AccessAction::UPDATE, $visit, ownerId: $visit->pet->owner_id, details: ['change' => 'signed']);

        // SPEC 6.7: the visit's billable items flow into a draft invoice for front desk.
        app(Invoices::class)->draftForVisit($visit);
    }

    public function addAddendum(Visit $visit, User $author, string $text): VisitAddendum
    {
        if ($visit->status !== VisitStatus::SIGNED && ! $visit->imported) {
            throw new InvalidArgumentException(__('records.addendum_only_signed'));
        }

        $addendum = $visit->addenda()->create(['author_id' => $author->id, 'text' => trim($text)]);
        $this->accessLog->log(AccessAction::CREATE, $addendum, ownerId: $visit->pet->owner_id, details: ['visit_id' => $visit->id]);

        return $addendum;
    }

    private function syncWeight(Visit $visit): void
    {
        $record = WeightRecord::withTrashed()->where('visit_id', $visit->id)->first();

        if ($visit->weight_kg === null || (float) $visit->weight_kg <= 0) {
            if ($record !== null && ! $record->trashed()) {
                $record->delete();
            }

            return;
        }

        $record ??= new WeightRecord(['visit_id' => $visit->id]);
        $record->forceFill([
            'pet_id' => $visit->pet_id,
            'recorded_at' => $visit->started_at,
            'weight_kg' => $visit->weight_kg,
            'recorded_by_id' => auth()->id(),
            'archived_at' => null,
        ])->save();
    }

    private function assertOpen(Visit $visit): void
    {
        if ($visit->status !== VisitStatus::OPEN || $visit->imported) {
            throw new InvalidArgumentException(__('records.visit_signed'));
        }
    }
}
