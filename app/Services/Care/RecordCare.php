<?php

namespace App\Services\Care;

use App\Enums\AccessAction;
use App\Enums\CareKind;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Models\CareRecord;
use App\Models\InventoryItem;
use App\Models\Pet;
use App\Models\Reminder;
use App\Models\VaccineProduct;
use App\Models\Visit;
use App\Services\AccessLogger;
use App\Services\Inventory\InsufficientStock;
use App\Services\Inventory\Stock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Vaccines, deworming and flea and tick treatments (SPEC 6.4). Every item needs a
 * next due date or "no follow-up" with a reason before the visit can be signed.
 * Recording a dose stops the reminders for the earlier dose it replaces.
 */
final class RecordCare
{
    /** Set when the dose was recorded but its stock could not be deducted. */
    public ?string $stockWarning = null;

    public function __construct(
        private readonly AccessLogger $accessLog,
        private readonly Stock $stock,
    ) {}

    /**
     * @param  array{kind: CareKind|string, vaccine_product_id?: string|null, lot_number?: string|null, expiry_date?: string|null,
     *               given_at: string, next_due_date?: string|null, no_follow_up?: bool, follow_up_reason?: string|null}  $data
     */
    public function record(Pet $pet, array $data, ?Visit $visit = null): CareRecord
    {
        if ($visit !== null && $visit->pet_id !== $pet->id) {
            throw new InvalidArgumentException('The visit belongs to another pet.');
        }

        $product = ! empty($data['vaccine_product_id']) ? VaccineProduct::query()->findOrFail($data['vaccine_product_id']) : null;
        $kind = $product->kind ?? ($data['kind'] instanceof CareKind ? $data['kind'] : CareKind::from((string) $data['kind']));

        return DB::transaction(function () use ($pet, $data, $visit, $product, $kind): CareRecord {
            $care = CareRecord::query()->create([
                'pet_id' => $pet->id,
                'visit_id' => $visit?->id,
                'vaccine_product_id' => $product?->id,
                'kind' => $kind,
                'lot_number' => $data['lot_number'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
                'given_at' => $data['given_at'],
                'given_by_id' => auth()->id(),
                'next_due_date' => ! empty($data['no_follow_up']) ? null : ($data['next_due_date'] ?? null),
                'no_follow_up' => (bool) ($data['no_follow_up'] ?? false),
                'follow_up_reason' => ! empty($data['no_follow_up']) ? ($data['follow_up_reason'] ?? null) : null,
            ]);

            $this->stopEarlierReminders($care);
            $this->deductStock($care, $product, $pet, $visit);
            $this->accessLog->log(AccessAction::CREATE, $care, ownerId: $pet->owner_id, details: ['kind' => $kind->value]);

            return $care;
        });
    }

    /**
     * A product linked to an inventory item uses one unit (SPEC 6.4, 6.6). A missing
     * stock count never blocks recording a dose that was given; it is flagged instead.
     */
    private function deductStock(CareRecord $care, ?VaccineProduct $product, Pet $pet, ?Visit $visit): void
    {
        $this->stockWarning = null;
        $item = $product?->inventory_item_id ? InventoryItem::query()->find($product->inventory_item_id) : null;
        if ($item === null) {
            return;
        }

        try {
            $this->stock->dispense($item, '1', $pet, $visit, reason: __('inventory.care_reason', ['id' => $care->id]));
        } catch (InsufficientStock $e) {
            $this->stockWarning = $e->getMessage();
        }
    }

    /** Front desk or vet sets or changes the next dose (SPEC 4: care.set-next-dose). */
    public function setNextDose(CareRecord $care, ?string $nextDueDate, bool $noFollowUp, ?string $reason): void
    {
        if ($noFollowUp && blank($reason)) {
            throw new InvalidArgumentException(__('care.reason_needed'));
        }
        if (! $noFollowUp && blank($nextDueDate)) {
            throw new InvalidArgumentException(__('care.next_needed'));
        }

        $care->forceFill([
            'next_due_date' => $noFollowUp ? null : $nextDueDate,
            'no_follow_up' => $noFollowUp,
            'follow_up_reason' => $noFollowUp ? $reason : null,
        ])->save();

        // Reminders already planned for the old date no longer apply.
        Reminder::query()
            ->where('related_id', $care->id)
            ->whereIn('kind', [ReminderKind::CARE_DUE, ReminderKind::CARE_MISSED])
            ->whereIn('status', [ReminderStatus::SCHEDULED, ReminderStatus::QUEUED])
            ->update(['status' => ReminderStatus::CANCELLED]);

        $this->accessLog->log(AccessAction::UPDATE, $care, ownerId: $care->pet->owner_id, details: ['change' => 'next_dose']);
    }

    /** Next due date from the product's interval, counted from the date given. */
    public static function suggestedNextDue(?VaccineProduct $product, string $givenAt): ?string
    {
        if ($product === null || ! $product->default_interval_days) {
            return null;
        }

        return CarbonImmutable::parse($givenAt)->addDays((int) $product->default_interval_days)->toDateString();
    }

    private function stopEarlierReminders(CareRecord $care): void
    {
        $earlier = CareRecord::query()
            ->where('pet_id', $care->pet_id)
            ->whereKeyNot($care->id)
            ->when($care->vaccine_product_id,
                fn ($q) => $q->where('vaccine_product_id', $care->vaccine_product_id),
                fn ($q) => $q->where('kind', $care->kind))
            ->where('given_at', '<=', $care->given_at)
            ->pluck('id');

        if ($earlier->isNotEmpty()) {
            Reminder::query()
                ->whereIn('related_id', $earlier)
                ->whereIn('kind', [ReminderKind::CARE_DUE, ReminderKind::CARE_MISSED])
                ->whereIn('status', [ReminderStatus::SCHEDULED, ReminderStatus::QUEUED])
                ->update(['status' => ReminderStatus::CANCELLED]);
        }
    }
}
