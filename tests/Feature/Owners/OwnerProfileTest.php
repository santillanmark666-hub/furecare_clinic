<?php

use App\Enums\AccessAction;
use App\Enums\AppointmentStatus;
use App\Enums\CareKind;
use App\Enums\ConsentType;
use App\Enums\InvoiceStatus;
use App\Enums\PetStatus;
use App\Enums\ReminderStatus;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\Appointment;
use App\Models\CareRecord;
use App\Models\ConsentRecord;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Reminder;
use App\Models\WeightRecord;
use App\Services\Pets\PetPhotos;
use App\Support\CurrentClinic;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->owner = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567']);
    ConsentRecord::query()->create(['owner_id' => $this->owner->id, 'type' => ConsentType::DATA_PROCESSING, 'given' => true, 'recorded_at' => now()->subYear(), 'method' => 'PAPER_FORM']);
    ConsentRecord::query()->create(['owner_id' => $this->owner->id, 'type' => ConsentType::REMINDERS, 'given' => true, 'recorded_at' => now()->subYear(), 'method' => 'PAPER_FORM']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG', 'breed' => 'Aspin',
        'date_of_birth' => now()->subYears(3)->subMonths(2)->toDateString(), 'alerts' => 'Bites when nervous', 'allergies' => 'Penicillin']);
});

it('opens with one click and logs a VIEW', function () {
    $vet = staff(Role::VET);

    $this->actingAs($vet)->get(route('owners.show', $this->owner))
        ->assertOk()
        ->assertSee('Juan Dela Cruz')
        ->assertSee('+63 900 123 4567')
        ->assertSee('Bantay')
        ->assertSee('3 yrs 2 mos')
        ->assertSee('Bites when nervous')
        ->assertSee('Penicillin')
        ->assertSee(__('owners.consent.reminders_on'));

    $log = AccessLog::query()->where('action', AccessAction::VIEW)->where('entity_id', $this->owner->id)->first();
    expect($log)->not->toBeNull()
        ->and($log->owner_id)->toBe($this->owner->id)
        ->and($log->user_id)->toBe($vet->id);
});

it('shows the balance owed, highlighted when above zero', function () {
    Invoice::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'number' => 'INV-2026-000001', 'owner_id' => $this->owner->id,
        'issued_at' => now(), 'total' => 150000, 'amount_paid' => 50000, 'balance' => 100000, 'status' => InvoiceStatus::PARTLY_PAID]);

    $this->actingAs(staff(Role::FRONT_DESK))->get(route('owners.show', $this->owner))
        ->assertSee('₱1,000.00');
});

it('shows latest weight and vaccine status on the pet card', function () {
    WeightRecord::query()->create(['pet_id' => $this->pet->id, 'recorded_at' => now()->subMonths(3), 'weight_kg' => 10.5]);
    WeightRecord::query()->create(['pet_id' => $this->pet->id, 'recorded_at' => now()->subWeek(), 'weight_kg' => 12.25]);
    CareRecord::query()->create(['pet_id' => $this->pet->id, 'kind' => CareKind::VACCINE, 'given_at' => now()->subYear(), 'next_due_date' => now()->subDays(3)]);

    $this->actingAs(staff(Role::VET))->get(route('owners.show', $this->owner))
        ->assertSee('12.25 kg')
        ->assertSee(__('owners.vaccine.overdue'));
});

it('lets staff edit owner details and logs the change', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('editOwner')
        ->set('ownerForm.address', '12 Narra Rd., Demo City')
        ->call('saveOwner')
        ->assertHasNoErrors();

    expect($this->owner->fresh()->address)->toBe('12 Narra Rd., Demo City')
        ->and(AccessLog::query()->where('action', AccessAction::UPDATE)->where('entity_id', $this->owner->id)->exists())->toBeTrue();
});

it('keeps consent history and cancels reminders when reminder consent is withdrawn', function () {
    $this->actingAs(staff(Role::FRONT_DESK));
    $reminder = Reminder::query()->create(['owner_id' => $this->owner->id, 'pet_id' => $this->pet->id, 'kind' => 'CARE_DUE', 'channel' => 'SMS',
        'scheduled_for' => now()->addDays(5), 'status' => ReminderStatus::SCHEDULED, 'offset_days' => 7]);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('editConsent')
        ->set('consentReminders', false)
        ->call('saveConsent');

    $this->owner->unsetRelation('consents');
    expect($this->owner->canReceiveReminders())->toBeFalse()
        ->and(ConsentRecord::query()->where('owner_id', $this->owner->id)->where('type', 'REMINDERS')->count())->toBe(2)
        ->and($reminder->fresh()->status)->toBe(ReminderStatus::CANCELLED);
});

it('adds and edits pets', function () {
    $this->actingAs(staff(Role::VET));

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('addPet')
        ->set('petForm.name', 'Mingming')
        ->set('petForm.species', 'CAT')
        ->call('savePet')
        ->assertHasNoErrors()
        ->call('editPet', $this->pet->id)
        ->assertSet('petForm.name', 'Bantay')
        ->set('petForm.breed', 'Labrador')
        ->call('savePet')
        ->assertHasNoErrors();

    expect($this->owner->pets()->pluck('name')->sort()->values()->all())->toBe(['Bantay', 'Mingming'])
        ->and($this->pet->fresh()->breed)->toBe('Labrador');
});

it('stores pet photos encrypted and serves them only through a signed link', function () {
    Storage::fake('private');
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('editPet', $this->pet->id)
        ->set('petForm.photo', UploadedFile::fake()->image('bantay.jpg', 40, 40))
        ->call('savePet')
        ->assertHasNoErrors();

    $parts = PetPhotos::parse($this->pet->fresh()->photo_path);
    expect($parts)->not->toBeNull()->and($parts['encrypted'])->toBeTrue()->and($parts['mime'])->toBe('image/jpeg');
    expect(Storage::disk('private')->get($parts['path']))->not->toContain('JFIF');

    $this->get(route('pets.photo', $this->pet))->assertForbidden(); // unsigned
    $this->get(app(PetPhotos::class)->url($this->pet->fresh()))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
});

it('marks a pet deceased and cancels its future reminders and appointments', function () {
    $this->actingAs(staff(Role::VET));
    $reminder = Reminder::query()->create(['owner_id' => $this->owner->id, 'pet_id' => $this->pet->id, 'kind' => 'CARE_DUE', 'channel' => 'SMS',
        'scheduled_for' => now()->addDays(5), 'status' => ReminderStatus::SCHEDULED, 'offset_days' => 7]);
    $sent = Reminder::query()->create(['owner_id' => $this->owner->id, 'pet_id' => $this->pet->id, 'kind' => 'CARE_DUE', 'channel' => 'SMS',
        'scheduled_for' => now()->subDays(5), 'status' => ReminderStatus::SENT, 'offset_days' => 7]);
    $appointment = Appointment::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'owner_id' => $this->owner->id, 'pet_id' => $this->pet->id,
        'starts_at' => now()->addDays(2), 'duration_minutes' => 30, 'source' => 'PHONE', 'status' => AppointmentStatus::BOOKED]);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('openStatus', $this->pet->id)
        ->assertSet('newStatus', 'DECEASED')
        ->call('saveStatus')
        ->assertHasNoErrors();

    expect($this->pet->fresh()->status)->toBe(PetStatus::DECEASED)
        ->and($reminder->fresh()->status)->toBe(ReminderStatus::CANCELLED)
        ->and($sent->fresh()->status)->toBe(ReminderStatus::SENT)
        ->and($appointment->fresh()->status)->toBe(AppointmentStatus::CANCELLED);
});

it('lists deceased pets after active ones', function () {
    Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Aardvark', 'species' => 'OTHER', 'species_other' => 'Hamster', 'status' => PetStatus::DECEASED]);
    Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Zeus', 'species' => 'DOG']);

    $this->actingAs(staff(Role::VET))->get(route('owners.show', $this->owner))
        ->assertSeeInOrder(['Bantay', 'Zeus', 'Aardvark']);
});

it('records weights and shows the history with a chart', function () {
    $this->actingAs(staff(Role::VET));
    WeightRecord::query()->create(['pet_id' => $this->pet->id, 'recorded_at' => now()->subMonth(), 'weight_kg' => 11]);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('openWeights', $this->pet->id)
        ->set('weightKg', '11.8')
        ->call('addWeight')
        ->assertHasNoErrors()
        ->assertSee('11.8')
        ->assertSeeHtml('<polyline');

    expect($this->pet->weights()->count())->toBe(2)
        ->and((float) $this->pet->latestWeight()->first()->weight_kg)->toBe(11.8);
});

it('rejects impossible weights', function () {
    $this->actingAs(staff(Role::VET));

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('openWeights', $this->pet->id)
        ->set('weightKg', '-2')
        ->call('addWeight')
        ->assertHasErrors('weightKg');
});

it('refuses owner pages to signed-out users and pets of other owners', function () {
    $this->get(route('owners.show', $this->owner))->assertRedirect(route('login'));

    $other = Owner::query()->create(['full_name' => 'Other', 'mobile' => '+639000000009']);
    $otherPet = Pet::query()->create(['owner_id' => $other->id, 'name' => 'Rex', 'species' => 'DOG']);

    $this->actingAs(staff(Role::VET));
    Livewire::test('pages::owners.show', ['owner' => $this->owner])->call('editPet', $otherPet->id)->assertNotFound();
});
