<?php

use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\InventoryItem;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Prescription;
use App\Models\WeightRecord;
use App\Services\Inventory\Stock;
use App\Services\Prescriptions\DoseSuggestion;
use App\Services\Prescriptions\Prescriptions;
use App\Services\Visits\VisitRecorder;
use App\Support\CurrentClinic;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->vet = staff(Role::VET);
    $this->actingAs($this->vet);
    $this->owner = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->item = InventoryItem::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'name' => 'Amoxicillin 250 mg tablet',
        'category' => 'DRUG', 'unit' => 'tablet', 'strength_value' => 250, 'strength_unit' => 'mg/tablet',
        'dose_mg_per_kg_min' => 10, 'dose_mg_per_kg_max' => 20, 'selling_price' => 2500]);
    app(Stock::class)->receive($this->item, '100', 'A', today()->addYear()->toDateString(), 800);
    $this->visit = app(VisitRecorder::class)->start($this->pet, $this->vet, 'Skin infection');
});

it('suggests a dose from the latest weight and shows its date', function () {
    WeightRecord::query()->create(['pet_id' => $this->pet->id, 'weight_kg' => '25', 'recorded_at' => now()->subDays(3)]);

    $s = DoseSuggestion::for($this->item, $this->pet);

    expect($s->weightKg)->toEqual('25.000')
        ->and($s->stale)->toBeFalse()
        ->and($s->minMg)->toBe('250')->and($s->maxMg)->toBe('500')
        ->and($s->minUnits)->toBe('1')->and($s->maxUnits)->toBe('2');
});

it('warns when the latest weight is older than 30 days or missing', function () {
    expect(DoseSuggestion::for($this->item, $this->pet))->weightKg->toBeNull()->stale->toBeTrue();

    WeightRecord::query()->create(['pet_id' => $this->pet->id, 'weight_kg' => '10', 'recorded_at' => now()->subDays(45)]);
    expect(DoseSuggestion::for($this->item, $this->pet)->stale)->toBeTrue();
});

it('never fills in the dose and needs the vet to confirm it', function () {
    WeightRecord::query()->create(['pet_id' => $this->pet->id, 'weight_kg' => '25', 'recorded_at' => now()]);

    $page = Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newRx')
        ->set('rxItemId', $this->item->id)
        ->assertSet('rxDose', '')
        ->assertSee('25 kg')
        ->set('rxQty', '10')
        ->call('saveRx')
        ->assertHasErrors(['rxDose', 'rxConfirmed']);

    $page->call('useSuggested', '250')
        ->assertSet('rxDose', '250')
        ->set('rxDays', '5')
        ->set('rxConfirmed', true)
        ->call('saveRx')
        ->assertHasNoErrors();

    expect(Prescription::query()->sole())
        ->dose->toEqual('250.0000')
        ->weight_used_kg->toEqual('25.000')
        ->suggested_dose->toEqual('250.0000')
        ->dispensed_at->toBeNull();
});

it('lets front desk dispense, deducting stock once', function () {
    $rx = app(Prescriptions::class)->prescribe($this->visit, ['item_id' => $this->item->id, 'dose' => '250', 'dose_unit' => 'mg',
        'frequency' => 'Twice a day (BID)', 'quantity' => '10'], $this->vet);

    // Vets prescribe but do not dispense (SPEC 4).
    Livewire::test('pages::visits.show', ['visit' => $this->visit])->call('dispenseRx', $rx->id)->assertForbidden();

    $this->actingAs(staff(Role::FRONT_DESK));
    Livewire::test('pages::visits.show', ['visit' => $this->visit])->call('dispenseRx', $rx->id)->assertHasNoErrors();
    Livewire::test('pages::visits.show', ['visit' => $this->visit])->call('dispenseRx', $rx->id);

    expect(Stock::onHand($this->item))->toBe('90')
        ->and($rx->refresh()->dispensed_at)->not->toBeNull();
});

it('suggests a course quantity from dose, frequency and days', function () {
    expect(Prescriptions::suggestedQuantity('1', 'Twice a day (BID)', 7))->toBe('14')
        ->and(Prescriptions::suggestedQuantity('0.5', 'Once a day (SID)', 5))->toBe('3')
        ->and(Prescriptions::suggestedQuantity('1', 'As needed', 5))->toBeNull();
});

it('prints a prescription and logs it', function () {
    $rx = app(Prescriptions::class)->prescribe($this->visit, ['item_id' => $this->item->id, 'dose' => '250', 'dose_unit' => 'mg',
        'frequency' => 'Twice a day (BID)', 'quantity' => '10', 'instructions' => 'With food'], $this->vet);

    $res = $this->get(route('prescriptions.print', $rx))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr($res->getContent(), 0, 4))->toBe('%PDF')
        ->and(AccessLog::query()->where('entity_id', $rx->id)->where('action', 'PRINT')->exists())->toBeTrue();
});

it('lets the vet add and change prescriptions after the visit is signed, until dispensed', function () {
    app(VisitRecorder::class)->sign($this->visit, $this->vet);
    $this->visit->refresh();
    $notesBefore = $this->visit->only(['subjective', 'objective', 'assessment', 'plan', 'status']);

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newRx')
        ->set('rxItemId', $this->item->id)
        ->set('rxDose', '250')->set('rxQty', '10')->set('rxConfirmed', true)
        ->call('saveRx')
        ->assertHasNoErrors();
    $rx = Prescription::query()->sole();

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('editRx', $rx->id)
        ->assertSet('rxEditingId', $rx->id)
        ->assertSet('rxDose', '250')
        ->set('rxDose', '200')->set('rxQty', '14')->set('rxConfirmed', true)
        ->call('saveRx')
        ->assertHasNoErrors();

    expect($rx->refresh())->dose->toEqual('200.0000')->quantity->toEqual('14.000')
        ->and(Prescription::query()->count())->toBe(1)
        ->and($this->visit->refresh()->only(['subjective', 'objective', 'assessment', 'plan', 'status']))->toBe($notesBefore)
        ->and(AccessLog::query()->where('entity_id', $rx->id)->where('action', 'UPDATE')->exists())->toBeTrue();

    // Once dispensed, the prescription can no longer be changed.
    app(Prescriptions::class)->dispense($rx, staff(Role::FRONT_DESK));
    expect(fn () => app(Prescriptions::class)->update($rx->refresh(), ['item_id' => $this->item->id, 'dose' => '100', 'dose_unit' => 'mg',
        'frequency' => 'Twice a day (BID)', 'quantity' => '5'], $this->vet))->toThrow(InvalidArgumentException::class);
});

it('does not let front desk prescribe', function () {
    $this->actingAs(staff(Role::FRONT_DESK));
    Livewire::test('pages::visits.show', ['visit' => $this->visit])->call('newRx')->assertForbidden();
});

it('prints the whole visit, leaving out the notes for front desk', function () {
    $this->visit->forceFill(['subjective' => 'Itchy skin for two weeks demo'])->save();
    app(Prescriptions::class)->prescribe($this->visit, ['item_id' => $this->item->id, 'dose' => '250', 'dose_unit' => 'mg',
        'frequency' => 'Twice a day (BID)', 'quantity' => '10'], $this->vet);

    $res = $this->get(route('visits.print', $this->visit))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr($res->getContent(), 0, 4))->toBe('%PDF');

    $this->actingAs(staff(Role::FRONT_DESK));
    $this->get(route('visits.print', $this->visit))->assertOk();
    $printed = AccessLog::query()->where('entity_id', $this->visit->id)->where('action', 'PRINT')->get()->map(fn ($l) => $l->details['notes'] ?? null);
    expect($printed->sort()->values()->all())->toBe([false, true]); // vet printout with notes, front desk without
});
