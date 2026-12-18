<?php

namespace App\Services\Inventory;

use App\Enums\AccessAction;
use App\Enums\StockMovementType;
use App\Models\Branch;
use App\Models\ControlledDrugLog;
use App\Models\InventoryItem;
use App\Models\Pet;
use App\Models\Prescription;
use App\Models\Scopes\BranchScope;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Visit;
use App\Services\AccessLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * All stock changes (SPEC 6.6). Every change is a StockMovement inside a database
 * transaction with the batch rows locked, so two people dispensing at once cannot
 * take the same units. Dispensing takes from the unexpired batch expiring soonest.
 * Controlled items also write an append-only ControlledDrugLog row per batch used.
 * Quantities are decimals with 3 places (tablets, ml); arithmetic uses bcmath strings.
 */
final class Stock
{
    public function __construct(private readonly AccessLogger $accessLog) {}

    public static function onHand(InventoryItem $item): string
    {
        return self::fmt((string) StockBatch::query()->where('item_id', $item->id)->sum('quantity_on_hand'));
    }

    /** Units in batches that are not expired. */
    public static function usable(InventoryItem $item): string
    {
        return self::fmt((string) StockBatch::query()->where('item_id', $item->id)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', today()))
            ->sum('quantity_on_hand'));
    }

    public function receive(InventoryItem $item, string $quantity, ?string $lot, ?string $expiry, int $costCentavos, ?User $actor = null): StockBatch
    {
        $this->assertPositive($quantity);

        return DB::transaction(function () use ($item, $quantity, $lot, $expiry, $costCentavos, $actor): StockBatch {
            $batch = StockBatch::query()->create([
                'item_id' => $item->id,
                'lot_number' => $lot ?: null,
                'expiry_date' => $expiry ?: null,
                'quantity_on_hand' => $quantity,
                'received_at' => now(),
                'cost_price' => $costCentavos,
            ]);
            $this->movement($item, $batch, StockMovementType::RECEIVE, $quantity, null, $actor);
            $this->accessLog->log(AccessAction::CREATE, $batch, details: ['type' => 'receive', 'quantity' => $quantity]);

            return $batch;
        });
    }

    /** Manual correction with a reason; $quantity is signed (+ found, - lost or broken). */
    public function adjust(StockBatch $batch, string $quantity, string $reason, ?User $actor = null): void
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException(__('inventory.reason_needed'));
        }
        if (bccomp($quantity, '0', 3) === 0) {
            throw new InvalidArgumentException(__('inventory.quantity_nonzero'));
        }

        DB::transaction(function () use ($batch, $quantity, $reason, $actor): void {
            $locked = StockBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $after = bcadd((string) $locked->quantity_on_hand, $quantity, 3);
            if (bccomp($after, '0', 3) < 0) {
                throw new InsufficientStock($locked->item->name, ltrim($quantity, '-'), self::fmt((string) $locked->quantity_on_hand));
            }
            $locked->forceFill(['quantity_on_hand' => $after])->save();
            $this->movement($locked->item, $locked, StockMovementType::ADJUST, $quantity, $reason, $actor);
            if ($locked->item->is_controlled) {
                $this->controlled($locked->item, $locked, $quantity, null, null, $actor, $reason);
            }
            $this->accessLog->log(AccessAction::UPDATE, $locked, details: ['type' => 'adjust', 'quantity' => $quantity]);
        });
    }

    /**
     * Moves stock to another branch (SPEC 6.11): TRANSFER_OUT here, TRANSFER_IN there. The other branch gets
     * (or already has) the same item and a batch with the same lot and expiry. Controlled drugs are logged on both sides.
     */
    public function transfer(StockBatch $batch, Branch $to, string $quantity, ?User $actor = null): StockBatch
    {
        $this->assertPositive($quantity);

        return DB::transaction(function () use ($batch, $to, $quantity, $actor): StockBatch {
            $locked = StockBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $source = InventoryItem::query()->withoutGlobalScope(BranchScope::class)->findOrFail($locked->item_id);
            if ($source->branch_id === $to->id) {
                throw new InvalidArgumentException(__('inventory.transfer_same_branch'));
            }
            if (bccomp($quantity, (string) $locked->quantity_on_hand, 3) > 0) {
                throw new InsufficientStock($source->name, $quantity, self::fmt((string) $locked->quantity_on_hand));
            }

            $target = InventoryItem::query()->withoutGlobalScope(BranchScope::class)
                ->where('branch_id', $to->id)->where('name', $source->name)->where('unit', $source->unit)->where('category', $source->category)->first();
            if ($target === null) {
                $target = $source->replicate();
                $target->forceFill(['branch_id' => $to->id, 'reorder_level' => 0, 'active' => true])->save();
            }

            $locked->forceFill(['quantity_on_hand' => bcsub((string) $locked->quantity_on_hand, $quantity, 3)])->save();
            $reason = __('inventory.transfer_reason_out', ['branch' => $to->name]);
            $this->movement($source, $locked, StockMovementType::TRANSFER_OUT, '-'.$quantity, $reason, $actor);

            $incoming = StockBatch::query()->lockForUpdate()->where('item_id', $target->id)->where('lot_number', $locked->lot_number)->where('expiry_date', $locked->expiry_date)->first();
            if ($incoming === null) {
                $incoming = StockBatch::query()->create([
                    'item_id' => $target->id, 'lot_number' => $locked->lot_number, 'expiry_date' => $locked->expiry_date,
                    'quantity_on_hand' => $quantity, 'received_at' => now(), 'cost_price' => $locked->cost_price,
                ]);
            } else {
                $incoming->forceFill(['quantity_on_hand' => bcadd((string) $incoming->quantity_on_hand, $quantity, 3)])->save();
            }
            $this->movement($target, $incoming, StockMovementType::TRANSFER_IN, $quantity, __('inventory.transfer_reason_in', ['branch' => Branch::query()->findOrFail($source->branch_id)->name]), $actor);

            if ($source->is_controlled) {
                $this->controlled($source, $locked, '-'.$quantity, null, null, $actor, $reason);
                $this->controlled($target, $incoming, $quantity, null, null, $actor, __('inventory.transfer_reason_in', ['branch' => '']));
            }
            $this->accessLog->log(AccessAction::UPDATE, $locked, details: ['type' => 'transfer', 'quantity' => $quantity, 'to_branch' => $to->id]);

            return $incoming;
        });
    }

    /** Writes off what is left of an expired batch. */
    public function expire(StockBatch $batch, ?User $actor = null): void
    {
        DB::transaction(function () use ($batch, $actor): void {
            $locked = StockBatch::query()->lockForUpdate()->findOrFail($batch->id);
            $qty = (string) $locked->quantity_on_hand;
            if (bccomp($qty, '0', 3) <= 0) {
                return;
            }
            $locked->forceFill(['quantity_on_hand' => '0'])->save();
            $this->movement($locked->item, $locked, StockMovementType::EXPIRED, '-'.$qty, __('inventory.expired_reason'), $actor);
            if ($locked->item->is_controlled) {
                $this->controlled($locked->item, $locked, '-'.$qty, null, null, $actor, __('inventory.expired_reason'));
            }
        });
    }

    /**
     * Takes $quantity units, first from the unexpired batch expiring soonest.
     *
     * @return list<array{batch: StockBatch, quantity: string}>
     */
    public function dispense(InventoryItem $item, string $quantity, ?Pet $pet = null, ?Visit $visit = null, ?Prescription $prescription = null, ?User $actor = null, ?string $reason = null): array
    {
        $this->assertPositive($quantity);

        return DB::transaction(function () use ($item, $quantity, $pet, $visit, $prescription, $actor, $reason): array {
            $batches = StockBatch::query()
                ->where('item_id', $item->id)
                ->where('quantity_on_hand', '>', 0)
                ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', today()))
                ->orderByRaw('expiry_date IS NULL')   // batches without expiry last
                ->orderBy('expiry_date')
                ->orderBy('received_at')
                ->lockForUpdate()
                ->get();

            $available = self::fmt((string) $batches->sum('quantity_on_hand'));
            if (bccomp($available, $quantity, 3) < 0) {
                throw new InsufficientStock($item->name, self::fmt($quantity), $available);
            }

            $left = $quantity;
            $taken = [];
            foreach ($batches as $batch) {
                if (bccomp($left, '0', 3) <= 0) {
                    break;
                }
                $onHand = (string) $batch->quantity_on_hand;
                $take = bccomp($onHand, $left, 3) >= 0 ? $left : $onHand;
                $batch->forceFill(['quantity_on_hand' => bcsub($onHand, $take, 3)])->save();
                $left = bcsub($left, $take, 3);

                StockMovement::query()->create([
                    'item_id' => $item->id, 'batch_id' => $batch->id, 'type' => StockMovementType::DISPENSE,
                    'quantity' => '-'.$take, 'reason' => $reason, 'visit_id' => $visit?->id,
                    'prescription_id' => $prescription?->id, 'user_id' => $actor->id ?? auth()->id(),
                ]);
                if ($item->is_controlled) {
                    $this->controlled($item, $batch, '-'.$take, $pet, $visit, $actor, $reason);
                }
                $taken[] = ['batch' => $batch, 'quantity' => $take];
            }

            return $taken;
        });
    }

    private function controlled(InventoryItem $item, StockBatch $batch, string $quantity, ?Pet $pet, ?Visit $visit, ?User $actor, ?string $reason): void
    {
        ControlledDrugLog::query()->create([
            'item_id' => $item->id,
            'batch_id' => $batch->id,
            'quantity' => $quantity,
            'pet_id' => $pet->id ?? $visit?->pet_id,
            'visit_id' => $visit?->id,
            'used_by_id' => $actor->id ?? auth()->id(),
            'reason' => $reason,
            'balance_after' => self::onHand($item),
        ]);
    }

    private function movement(InventoryItem $item, StockBatch $batch, StockMovementType $type, string $quantity, ?string $reason, ?User $actor): void
    {
        StockMovement::query()->create([
            'item_id' => $item->id, 'batch_id' => $batch->id, 'type' => $type, 'quantity' => $quantity,
            'reason' => $reason, 'user_id' => $actor->id ?? auth()->id(),
        ]);
    }

    private function assertPositive(string $quantity): void
    {
        if (! is_numeric($quantity) || bccomp($quantity, '0', 3) <= 0) {
            throw new InvalidArgumentException(__('inventory.quantity_positive'));
        }
    }

    /** "12.500" → "12.5", "3.000" → "3". */
    public static function fmt(string $qty): string
    {
        $qty = bcadd($qty === '' ? '0' : $qty, '0', 3);

        return str_contains($qty, '.') ? rtrim(rtrim($qty, '0'), '.') : $qty;
    }
}
