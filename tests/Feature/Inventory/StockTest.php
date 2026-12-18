<?php

use App\Enums\Role;
use App\Enums\StockMovementType;
use App\Exceptions\AppendOnlyViolation;
use App\Models\ControlledDrugLog;
use App\Models\InventoryItem;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Services\Inventory\InsufficientStock;
use App\Services\Inventory\Stock;
use App\Services\Inventory\StockAlerts;
use App\Support\CurrentClinic;

beforeEach(function () {
    seedClinic();
    $this->actingAs(staff(Role::ADMIN));
    $this->stock = app(Stock::class);
    $this->item = InventoryItem::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'name' => 'Amoxicillin 250 mg tablet',
        'category' => 'DRUG', 'unit' => 'tablet', 'strength_value' => 250, 'strength_unit' => 'mg/tablet', 'reorder_level' => 10]);
});

it('dispenses from the batch expiring soonest and skips expired batches', function () {
    $late = $this->stock->receive($this->item, '50', 'LATE', today()->addYear()->toDateString(), 100);
    $soon = $this->stock->receive($this->item, '5', 'SOON', today()->addMonth()->toDateString(), 100);
    $expired = $this->stock->receive($this->item, '30', 'OLD', today()->subDay()->toDateString(), 100);

    $taken = $this->stock->dispense($this->item, '8');

    expect(collect($taken)->map(fn ($t) => [$t['batch']->lot_number, $t['quantity']])->all())->toBe([['SOON', '5.000'], ['LATE', '3.000']]);
    expect($soon->refresh()->quantity_on_hand)->toEqual('0.000')
        ->and($late->refresh()->quantity_on_hand)->toEqual('47.000')
        ->and($expired->refresh()->quantity_on_hand)->toEqual('30.000')
        ->and(Stock::usable($this->item))->toBe('47')
        ->and(StockMovement::query()->where('type', StockMovementType::DISPENSE)->count())->toBe(2);
});

it('refuses to dispense more than usable stock and changes nothing', function () {
    $this->stock->receive($this->item, '5', 'A', today()->addYear()->toDateString(), 100);

    expect(fn () => $this->stock->dispense($this->item, '6'))->toThrow(InsufficientStock::class);
    expect(Stock::onHand($this->item))->toBe('5')
        ->and(StockMovement::query()->where('type', StockMovementType::DISPENSE)->count())->toBe(0);
});

it('handles part units such as ml', function () {
    $this->stock->receive($this->item, '10', 'A', null, 100);
    $this->stock->dispense($this->item, '2.5');

    expect(Stock::onHand($this->item))->toBe('7.5');
});

it('needs a reason for adjustments and cannot go below zero', function () {
    $batch = $this->stock->receive($this->item, '5', 'A', null, 100);

    expect(fn () => $this->stock->adjust($batch, '-1', ' '))->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->stock->adjust($batch, '-6', 'Broken'))->toThrow(InsufficientStock::class);

    $this->stock->adjust($batch, '-2', 'Dropped on the floor');
    expect(Stock::onHand($this->item))->toBe('3')
        ->and(StockMovement::query()->where('type', StockMovementType::ADJUST)->sole()->reason)->toBe('Dropped on the floor');
});

it('writes off expired batches', function () {
    $batch = $this->stock->receive($this->item, '7', 'OLD', today()->subDay()->toDateString(), 100);
    $this->stock->expire($batch);

    expect(Stock::onHand($this->item))->toBe('0')
        ->and(StockMovement::query()->where('type', StockMovementType::EXPIRED)->sole()->quantity)->toEqual('-7.000');
});

it('logs every use of a controlled item with the balance after', function () {
    $this->item->forceFill(['is_controlled' => true])->save();
    $owner = Owner::query()->create(['full_name' => 'Ana Reyes', 'mobile' => '+639001234567']);
    $pet = Pet::query()->create(['owner_id' => $owner->id, 'name' => 'Muning', 'species' => 'CAT']);
    $this->stock->receive($this->item, '3', 'A', today()->addMonth()->toDateString(), 100);
    $this->stock->receive($this->item, '10', 'B', today()->addYear()->toDateString(), 100);

    $this->stock->dispense($this->item, '5', $pet, reason: 'Pain');

    $rows = ControlledDrugLog::query()->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('quantity')->map(fn ($q) => (string) $q)->all())->toBe(['-3.000', '-2.000'])
        ->and((string) $rows->last()->balance_after)->toBe('8.000')
        ->and($rows->first()->pet_id)->toBe($pet->id);

    expect(fn () => $rows->first()->update(['reason' => 'changed']))->toThrow(AppendOnlyViolation::class);
});

it('flags low stock and batches expiring within 60 days', function () {
    $this->stock->receive($this->item, '4', 'A', today()->addDays(30)->toDateString(), 100);
    $alerts = app(StockAlerts::class);

    expect($alerts->lowStock()->pluck('id')->all())->toBe([$this->item->id])
        ->and($alerts->expiringSoon())->toHaveCount(1);

    $this->artisan('inventory:check-stock')->expectsOutputToContain('Below reorder level: 1')->assertSuccessful();
});

it('never runs two dispenses into the same units', function () {
    $this->stock->receive($this->item, '1', 'A', null, 100);
    $this->stock->dispense($this->item, '1');

    expect(fn () => $this->stock->dispense($this->item, '1'))->toThrow(InsufficientStock::class);
    expect(StockBatch::query()->sole()->quantity_on_hand)->toEqual('0.000');
});
