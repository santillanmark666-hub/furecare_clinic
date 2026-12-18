<?php

use App\Enums\Role;
use App\Models\Branch;
use App\Models\CareRecord;
use App\Models\InventoryItem;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\VaccineProduct;
use App\Services\Care\RecordCare;
use App\Services\Inventory\Stock;
use App\Support\CurrentClinic;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->item = InventoryItem::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'name' => 'Ketamine 100 mg/ml injection',
        'category' => 'DRUG', 'unit' => 'ml', 'is_controlled' => true]);
});

it('lets admins add items, receive and adjust stock', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::inventory.index')
        ->call('editItem')
        ->set('item.name', 'Syringe 3 ml')
        ->set('item.category', 'SUPPLY')
        ->set('item.unit', 'piece')
        ->set('item.selling_price', '15')
        ->call('saveItem')
        ->assertHasNoErrors()
        ->call('openReceive', $this->item->id)
        ->set('receiveQty', '20')
        ->set('receiveExpiry', today()->addYear()->toDateString())
        ->call('saveReceive')
        ->assertHasNoErrors();

    expect(InventoryItem::query()->where('name', 'Syringe 3 ml')->sole()->selling_price)->toBe(1500)
        ->and(Stock::onHand($this->item))->toBe('20');

    $batch = $this->item->batches()->sole();
    Livewire::test('pages::inventory.index')
        ->call('openAdjust', $batch->id)
        ->set('adjustQty', '-2')
        ->call('saveAdjust')
        ->assertHasErrors('adjustReason')
        ->set('adjustReason', 'Vial broken')
        ->call('saveAdjust')
        ->assertHasNoErrors();
    expect(Stock::onHand($this->item))->toBe('18');
});

it('shows stock to vets and front desk but only admins change it', function (Role $role) {
    $this->actingAs(staff($role));

    Livewire::test('pages::inventory.index')->assertSee('Ketamine')->call('openReceive', $this->item->id)->assertForbidden();
})->with([Role::VET, Role::FRONT_DESK]);

it('lets only admins see and export the controlled drug log', function () {
    app(Stock::class)->receive($this->item, '10', 'K1', today()->addYear()->toDateString(), 100);

    $this->actingAs(staff(Role::VET));
    $this->get(route('inventory.controlled'))->assertForbidden();
    $this->get(route('inventory.controlled.export'))->assertForbidden();

    $admin = staff(Role::ADMIN);
    $this->actingAs($admin);
    app(Stock::class)->dispense($this->item, '0.5', reason: 'Sedation');

    Livewire::test('pages::inventory.controlled')->assertSee('Sedation');
    $csv = $this->get(route('inventory.controlled.export'))->assertOk()->streamedContent();
    expect($csv)->toContain('Ketamine')->toContain('Sedation')->toContain('-0.500');
});

it('uses one unit of the linked stock item when a vaccine is recorded', function () {
    $this->actingAs(staff(Role::VET));
    $vaccine = InventoryItem::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'name' => 'Anti-rabies vaccine', 'category' => 'VACCINE', 'unit' => 'vial']);
    app(Stock::class)->receive($vaccine, '3', 'V1', today()->addYear()->toDateString(), 100);
    $product = VaccineProduct::query()->create(['name' => 'Anti-rabies', 'kind' => 'VACCINE', 'default_interval_days' => 365, 'inventory_item_id' => $vaccine->id]);
    $owner = Owner::query()->create(['full_name' => 'Ana Reyes', 'mobile' => '+639001234567']);
    $pet = Pet::query()->create(['owner_id' => $owner->id, 'name' => 'Muning', 'species' => 'CAT']);

    $care = app(RecordCare::class);
    $care->record($pet, ['kind' => 'VACCINE', 'vaccine_product_id' => $product->id, 'given_at' => today()->toDateString(), 'next_due_date' => today()->addYear()->toDateString()]);
    expect(Stock::onHand($vaccine))->toBe('2')->and($care->stockWarning)->toBeNull();

    // Out of stock: the dose is still recorded, with a warning.
    app(Stock::class)->dispense($vaccine, '2');
    $care->record($pet, ['kind' => 'VACCINE', 'vaccine_product_id' => $product->id, 'given_at' => today()->toDateString(), 'next_due_date' => today()->addYear()->toDateString()]);
    expect(CareRecord::query()->count())->toBe(2)->and($care->stockWarning)->toContain('Not enough');
});

it('sorts the list by a clicked column and filters with the advanced filters', function () {
    $this->actingAs(staff(Role::ADMIN));
    $branch = app(CurrentClinic::class)->branch()->id;
    $food = InventoryItem::query()->create(['branch_id' => $branch, 'name' => 'Adult kibble demo', 'category' => 'FOOD', 'unit' => 'bag',
        'selling_price' => 65000, 'reorder_level' => 5, 'supplier' => 'Demo Pet Supply']);
    $gauze = InventoryItem::query()->create(['branch_id' => $branch, 'name' => 'Zinc gauze demo', 'category' => 'SUPPLY', 'unit' => 'roll',
        'selling_price' => 5000, 'reorder_level' => 10]);
    app(Stock::class)->receive($food, '3', 'LOT-A', today()->addDays(20)->toDateString(), 0, staff(Role::ADMIN));
    app(Stock::class)->receive($gauze, '40', null, null, 0, staff(Role::ADMIN));

    $page = Livewire::test('pages::inventory.index')
        ->call('sortBy', 'category');
    expect($page->get('items')->pluck('name')->first())->toBe('Ketamine 100 mg/ml injection'); // DRUG < FOOD < SUPPLY

    $page->call('sortBy', 'category');
    expect($page->get('items')->pluck('name')->first())->toBe('Zinc gauze demo');

    $page->call('sortBy', 'price');
    expect($page->get('items')->pluck('name')->all())->toBe(['Ketamine 100 mg/ml injection', 'Zinc gauze demo', 'Adult kibble demo']);

    expect($page->set('stock', 'reorder')->get('items')->pluck('name')->all())->toBe(['Adult kibble demo'])
        ->and($page->set('stock', '')->set('expiry', '30')->get('items')->pluck('name')->all())->toBe(['Adult kibble demo'])
        ->and($page->set('expiry', '')->set('controlledOnly', true)->get('items')->pluck('name')->all())->toBe(['Ketamine 100 mg/ml injection'])
        ->and($page->set('controlledOnly', false)->set('priceMin', '100')->get('items')->pluck('name')->all())->toBe(['Adult kibble demo'])
        ->and($page->set('priceMin', '')->set('supplier', 'Demo Pet Supply')->get('items')->pluck('name')->all())->toBe(['Adult kibble demo']);

    $page->call('clearFilters');
    expect($page->get('items'))->toHaveCount(3);
});

it('shows needs-attention cards whose counts match the list they open', function () {
    $this->actingAs(staff(Role::ADMIN));
    $branch = app(CurrentClinic::class)->branch()->id;
    InventoryItem::query()->create(['branch_id' => $branch, 'name' => 'Empty gauze demo', 'category' => 'SUPPLY', 'unit' => 'roll', 'selling_price' => 100, 'reorder_level' => 5]);
    $soon = InventoryItem::query()->create(['branch_id' => $branch, 'name' => 'Soon syrup demo', 'category' => 'DRUG', 'unit' => 'ml', 'selling_price' => 100, 'reorder_level' => 0]);
    $old = InventoryItem::query()->create(['branch_id' => $branch, 'name' => 'Old tablet demo', 'category' => 'DRUG', 'unit' => 'tablet', 'selling_price' => 100, 'reorder_level' => 0]);
    app(Stock::class)->receive($soon, '10', 'S1', today()->addDays(10)->toDateString(), 0, staff(Role::ADMIN));
    app(Stock::class)->receive($old, '10', 'O1', today()->addDays(5)->toDateString(), 0, staff(Role::ADMIN));
    $this->travel(6)->days();

    $page = Livewire::test('pages::inventory.index');
    $counts = $page->get('attention');
    $names = fn (string $card) => $page->call('showAttention', $card)->get('items')->pluck('name')->all();

    expect($names('reorder'))->toContain('Empty gauze demo')->toHaveCount($counts['reorder'])
        ->and($names('soon'))->toContain('Soon syrup demo')->toHaveCount($counts['soon'])
        ->and($names('expired'))->toBe(['Old tablet demo'])->and($counts['expired'])->toBe(1);

    // A second click on the same card shows everything again.
    $page->call('showAttention', 'expired');
    expect($page->get('expiry'))->toBe('')->and($page->get('stock'))->toBe('');
});

it('shows which branch the stock belongs to and switches branch from the page', function () {
    $main = app(CurrentClinic::class)->branch();
    $north = Branch::query()->create(['name' => 'North demo branch', 'address' => 'Demo Street 9', 'active' => true]);
    InventoryItem::query()->create(['branch_id' => $north->id, 'name' => 'North only syringe', 'category' => 'SUPPLY', 'unit' => 'piece']);
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::inventory.index')
        ->assertSee($main->name)
        ->assertSee('Ketamine 100 mg/ml injection')
        ->assertDontSee('North only syringe')
        ->call('switchBranch', $north->id)
        ->assertRedirect(route('inventory.index'));

    expect(app(CurrentClinic::class)->branch()->id)->toBe($north->id);
    Livewire::test('pages::inventory.index')->assertSee('Demo Street 9')->assertSee('North only syringe')->assertDontSee('Ketamine 100 mg/ml injection');
});

it('does not switch to a branch the user may not work in', function () {
    $other = Branch::query()->create(['name' => 'Closed demo branch', 'active' => false]);
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::inventory.index')->call('switchBranch', $other->id)->assertForbidden();
});
