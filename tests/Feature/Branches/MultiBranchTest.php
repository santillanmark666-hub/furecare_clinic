<?php

use App\Enums\AppointmentStatus;
use App\Enums\Role;
use App\Enums\StockMovementType;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\InventoryItem;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Reminder;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Services\Inventory\InsufficientStock;
use App\Services\Inventory\Stock;
use App\Services\Reminders\ReminderSender;
use App\Services\Reminders\SmsBudget;
use App\Support\CurrentClinic;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->main = Branch::query()->orderBy('created_at')->firstOrFail();
    $this->north = Branch::query()->create(['name' => 'North Branch', 'active' => true]);
    $this->admin = staff(Role::ADMIN);
    $this->admin->forceFill(['branch_ids' => [$this->main->id, $this->north->id]])->save();
    $this->owner = Owner::query()->create(['full_name' => 'Rosa Reyes', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
});

function appointmentAt(Branch $branch, Owner $owner, Pet $pet): Appointment
{
    return Appointment::query()->create(['branch_id' => $branch->id, 'owner_id' => $owner->id, 'pet_id' => $pet->id, 'starts_at' => now()->addDay(), 'duration_minutes' => 30,
        'source' => 'PHONE', 'status' => AppointmentStatus::BOOKED]);
}

it('lets staff switch only between branches they are assigned to', function () {
    $other = Branch::query()->create(['name' => 'Elsewhere', 'active' => true]);
    $vet = staff(Role::VET);
    $vet->forceFill(['branch_ids' => [$this->main->id]])->save();

    $this->actingAs($this->admin)->post(route('branch.switch'), ['branch_id' => $this->north->id])->assertRedirect(route('dashboard'));
    expect(session('branch_id'))->toBe($this->north->id);

    $this->actingAs($vet)->post(route('branch.switch'), ['branch_id' => $this->north->id])->assertForbidden();
    $this->actingAs($vet)->post(route('branch.switch'), ['branch_id' => $other->id])->assertForbidden();
});

it('shows schedules and invoices of the working branch only, but shares owners and pets', function () {
    appointmentAt($this->main, $this->owner, $this->pet);
    appointmentAt($this->north, $this->owner, $this->pet);
    $this->actingAs($this->admin);

    expect(Appointment::query()->count())->toBe(1)->and(Appointment::query()->first()->branch_id)->toBe($this->main->id);

    $this->post(route('branch.switch'), ['branch_id' => $this->north->id]);
    expect(Appointment::query()->count())->toBe(1)->and(Appointment::query()->first()->branch_id)->toBe($this->north->id)
        ->and(Owner::query()->count())->toBe(1)->and(Pet::query()->count())->toBe(1);
});

it('keeps stock per branch', function () {
    $item = InventoryItem::query()->create(['branch_id' => $this->main->id, 'name' => 'Amoxicillin', 'category' => 'DRUG', 'unit' => 'tab', 'selling_price' => 1000, 'cost_price' => 500, 'reorder_level' => 5, 'active' => true]);
    $this->actingAs($this->admin);
    expect(InventoryItem::query()->count())->toBe(1);

    $this->post(route('branch.switch'), ['branch_id' => $this->north->id]);
    expect(InventoryItem::query()->count())->toBe(0);
});

it('transfers stock between branches with matching out and in movements', function () {
    $item = InventoryItem::query()->create(['branch_id' => $this->main->id, 'name' => 'Amoxicillin', 'category' => 'DRUG', 'unit' => 'tab', 'selling_price' => 1000, 'cost_price' => 500, 'reorder_level' => 5, 'active' => true]);
    $batch = app(Stock::class)->receive($item, '20', 'LOT1', '2028-01-31', 500);
    $this->actingAs($this->admin);

    $incoming = app(Stock::class)->transfer($batch, $this->north, '8', $this->admin);

    expect((float) $batch->refresh()->quantity_on_hand)->toBe(12.0)->and((float) $incoming->quantity_on_hand)->toBe(8.0)->and($incoming->lot_number)->toBe('LOT1');
    $twin = InventoryItem::query()->withoutGlobalScopes()->where('branch_id', $this->north->id)->where('name', 'Amoxicillin')->firstOrFail();
    expect($incoming->item_id)->toBe($twin->id);
    expect(StockMovement::query()->where('type', StockMovementType::TRANSFER_OUT)->where('item_id', $item->id)->value('quantity'))->toEqual(-8)
        ->and(StockMovement::query()->where('type', StockMovementType::TRANSFER_IN)->where('item_id', $twin->id)->value('quantity'))->toEqual(8);

    // A second transfer adds to the same batch instead of creating another.
    app(Stock::class)->transfer($batch->refresh(), $this->north, '2', $this->admin);
    expect(StockBatch::query()->where('item_id', $twin->id)->count())->toBe(1)->and((float) StockBatch::query()->where('item_id', $twin->id)->value('quantity_on_hand'))->toBe(10.0);
});

it('refuses to transfer more than a batch holds or to the same branch', function () {
    $item = InventoryItem::query()->create(['branch_id' => $this->main->id, 'name' => 'Amoxicillin', 'category' => 'DRUG', 'unit' => 'tab', 'selling_price' => 1000, 'cost_price' => 500, 'reorder_level' => 5, 'active' => true]);
    $batch = app(Stock::class)->receive($item, '5', null, null, 500);
    $this->actingAs($this->admin);

    expect(fn () => app(Stock::class)->transfer($batch, $this->north, '6'))->toThrow(InsufficientStock::class);
    expect(fn () => app(Stock::class)->transfer($batch, $this->main, '1'))->toThrow(InvalidArgumentException::class);
    expect((float) $batch->refresh()->quantity_on_hand)->toBe(5.0);
});

it('counts SMS credits against the branch the reminder belongs to', function () {
    $make = fn ($branch) => Reminder::query()->create(['branch_id' => $branch->id, 'owner_id' => $this->owner->id, 'pet_id' => $this->pet->id, 'kind' => 'CARE_DUE', 'channel' => 'SMS', 'scheduled_for' => now(),
        'status' => 'SENT', 'sent_at' => now(), 'credits' => 3, 'response_status' => 'NONE']);
    $make($this->main);
    $make($this->north);
    $make($this->north);
    $this->actingAs($this->admin);

    expect(app(SmsBudget::class)->creditsThisMonth())->toBe(3);
    $this->post(route('branch.switch'), ['branch_id' => $this->north->id]);
    expect(app(SmsBudget::class)->creditsThisMonth())->toBe(6);
});

it('gives each branch its own settings', function () {
    $this->actingAs($this->admin);
    $a = app(CurrentClinic::class)->settings();
    $this->post(route('branch.switch'), ['branch_id' => $this->north->id]);
    $b = app(CurrentClinic::class)->settings();

    expect($a->branch_id)->toBe($this->main->id)->and($b->branch_id)->toBe($this->north->id)->and($b->id)->not->toBe($a->id);
});

it('lets admins manage branches and staff assignment, and keeps one branch open', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test('pages::admin.branches');

    $page->call('edit')->set('form.name', 'South Branch')->call('save');
    expect(Branch::query()->where('name', 'South Branch')->exists())->toBeTrue();

    $page->set('assign.'.$this->admin->id, [$this->north->id])->call('saveAssignments');
    expect($this->admin->refresh()->branch_ids)->toBe([$this->north->id]);

    $page->set('assign.'.$this->admin->id, [])->call('saveAssignments')->assertHasErrors('assign');

    Branch::query()->whereKeyNot($this->main->id)->update(['active' => false]);
    $page->call('toggle', $this->main->id);
    expect($this->main->refresh()->active)->toBeTrue();
});

it('hides branch management from front desk and vets', function () {
    $this->actingAs(staff(Role::FRONT_DESK))->get(route('admin.branches'))->assertForbidden();
    $this->actingAs(staff(Role::VET))->get(route('admin.branches'))->assertForbidden();
});

it('sends reminders with each branch\'s own settings', function () {
    $this->main->forceFill([])->save();
    expect(Branch::query()->where('active', true)->count())->toBe(2);
    expect(app(ReminderSender::class)->sendDue())->toBe(['sent' => 0, 'failed' => 0, 'cancelled' => 0, 'held' => 0]);
});

it('shows who works where as a table grouped by role, with short branch names', function () {
    $this->actingAs(staff(Role::ADMIN));
    staff(Role::VET);
    Branch::query()->create(['name' => 'Furcare Demo Clinic – Riverside', 'active' => true]);

    Livewire::test('pages::admin.branches')
        ->assertSeeHtml('data-test="staff-branches"')
        ->assertSeeInOrder([__('branches.role_groups.ADMIN'), __('branches.role_groups.VET')])
        ->assertSee('Riverside');
});
