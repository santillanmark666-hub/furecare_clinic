<?php

namespace App\Services\Prescriptions;

use App\Enums\AccessAction;
use App\Enums\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\Prescription;
use App\Models\User;
use App\Models\Visit;
use App\Services\AccessLogger;
use App\Services\Billing\Invoices;
use App\Services\Inventory\Stock;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Prescribing (vets) and dispensing (front desk) (SPEC 4, 6.6). The dose is always
 * what the vet entered; the suggestion and the weight it used are stored next to it.
 * Dispensing deducts stock (soonest expiry first) and marks the prescription for the
 * invoice; invoice lines are created from dispensed prescriptions in Milestone 6.
 */
final class Prescriptions
{
    /** Common frequencies and how many doses a day they mean, for the suggested quantity. */
    public const FREQUENCIES = [
        'Once only' => 0,
        'Once a day (SID)' => 1,
        'Twice a day (BID)' => 2,
        'Three times a day (TID)' => 3,
        'Four times a day (QID)' => 4,
        'Every other day' => 0.5,
        'As needed' => 0,
    ];

    public const ROUTES = ['Oral', 'Topical', 'Eye', 'Ear', 'Subcutaneous', 'Intramuscular', 'Intravenous'];

    public function __construct(
        private readonly Stock $stock,
        private readonly AccessLogger $accessLog,
    ) {}

    /**
     * @param  array{item_id: string, dose: string, dose_unit: string, frequency: string, route?: string|null,
     *               duration_days?: int|string|null, quantity: string, instructions?: string|null}  $data
     */
    public function prescribe(Visit $visit, array $data, User $vet): Prescription
    {
        $item = InventoryItem::query()->where('active', true)->findOrFail($data['item_id']);
        if ($item->category !== InventoryCategory::DRUG) {
            throw new InvalidArgumentException(__('inventory.rx.only_drugs'));
        }

        $suggestion = DoseSuggestion::for($item, $visit->pet);

        $rx = Prescription::query()->create([
            'visit_id' => $visit->id,
            'pet_id' => $visit->pet_id,
            'vet_id' => $vet->id,
            'item_id' => $item->id,
            'weight_used_kg' => $suggestion->weightKg,
            'suggested_dose' => $suggestion->minMg,
            'dose' => $data['dose'],
            'dose_unit' => $data['dose_unit'],
            'frequency' => $data['frequency'],
            'route' => $data['route'] ?? null,
            'duration_days' => ($data['duration_days'] ?? '') !== '' ? (int) $data['duration_days'] : null,
            'quantity' => $data['quantity'],
            'instructions' => $data['instructions'] ?? null,
        ]);

        $this->accessLog->log(AccessAction::CREATE, $rx, ownerId: $visit->pet->owner_id, details: $visit->signed_at ? ['after_signing' => true] : []);

        return $rx;
    }

    /**
     * Change a prescription that has not been dispensed yet (wrong dose, drug or quantity).
     * Allowed on signed visits too: a prescription is its own record, the signed notes stay unchanged,
     * and the access log keeps which fields changed and who changed them.
     *
     * @param  array{item_id: string, dose: string, dose_unit: string, frequency: string, route?: string|null,
     *               duration_days?: int|string|null, quantity: string, instructions?: string|null}  $data
     */
    public function update(Prescription $rx, array $data, User $vet): Prescription
    {
        if ($rx->dispensed_at !== null) {
            throw new InvalidArgumentException(__('inventory.rx.already_dispensed'));
        }
        $item = InventoryItem::query()->where('active', true)->findOrFail($data['item_id']);
        if ($item->category !== InventoryCategory::DRUG) {
            throw new InvalidArgumentException(__('inventory.rx.only_drugs'));
        }

        $rx->fill([
            'item_id' => $item->id,
            'dose' => $data['dose'],
            'dose_unit' => $data['dose_unit'],
            'frequency' => $data['frequency'],
            'route' => $data['route'] ?? null,
            'duration_days' => ($data['duration_days'] ?? '') !== '' ? (int) $data['duration_days'] : null,
            'quantity' => $data['quantity'],
            'instructions' => $data['instructions'] ?? null,
        ]);
        if ($rx->isDirty('item_id')) {
            $suggestion = DoseSuggestion::for($item, $rx->pet);
            $rx->forceFill(['weight_used_kg' => $suggestion->weightKg, 'suggested_dose' => $suggestion->minMg]);
        }
        $changed = array_keys($rx->getDirty());
        if ($changed === []) {
            return $rx;
        }
        $rx->save();
        $this->accessLog->log(AccessAction::UPDATE, $rx, ownerId: $rx->pet->owner_id, details: ['fields' => $changed, 'by' => $vet->id]);

        return $rx;
    }

    public function dispense(Prescription $rx, User $actor): void
    {
        DB::transaction(function () use ($rx, $actor): void {
            $locked = Prescription::query()->lockForUpdate()->findOrFail($rx->id);
            if ($locked->dispensed_at !== null) {
                throw new InvalidArgumentException(__('inventory.rx.already_dispensed'));
            }

            $this->stock->dispense($locked->item, (string) $locked->quantity, $locked->pet, $locked->visit, $locked, $actor, __('inventory.rx.dispense_reason'));
            $locked->forceFill(['dispensed_at' => now(), 'dispensed_by_id' => $actor->id])->save();
            $this->accessLog->log(AccessAction::UPDATE, $locked, ownerId: $locked->pet->owner_id, details: ['change' => 'dispensed']);
        });

        $rx->refresh();

        // SPEC 6.7: dispensed items are added to the visit's draft invoice.
        if ($rx->visit_id !== null) {
            app(Invoices::class)->draftForVisit($rx->visit);
        }
    }

    /** Archive a prescription that was entered by mistake; only before dispensing. */
    public function cancel(Prescription $rx): void
    {
        if ($rx->dispensed_at !== null) {
            throw new InvalidArgumentException(__('inventory.rx.already_dispensed'));
        }
        $rx->delete();
        $this->accessLog->log(AccessAction::DELETE, $rx, ownerId: $rx->pet->owner_id);
    }

    /** Suggested quantity in item units for the whole course, or null if unknown. */
    public static function suggestedQuantity(?string $unitsPerDose, string $frequency, ?int $days): ?string
    {
        $perDay = self::FREQUENCIES[$frequency] ?? null;
        if ($unitsPerDose === null || $perDay === null) {
            return null;
        }
        if ($perDay == 0) {
            return $frequency === 'Once only' ? (string) ceil((float) $unitsPerDose) : null;
        }
        if (! $days) {
            return null;
        }

        return (string) ceil((float) $unitsPerDose * $perDay * $days);
    }
}
