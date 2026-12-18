<?php

use App\Enums\AccessAction;
use App\Enums\ConsentType;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\Owner;
use Livewire\Livewire;

beforeEach(fn () => seedClinic());

function fillRegistration($component): mixed
{
    return $component
        ->set('ownerForm.full_name', 'Ana Reyes')
        ->set('ownerForm.mobile', '0900 111 2222')
        ->set('ownerForm.email', 'Ana@Example.test')
        ->set('petForm.name', 'Choco')
        ->set('petForm.species', 'DOG')
        ->set('petForm.sex', 'FEMALE');
}

it('registers an owner with consents and a first pet', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    fillRegistration(Livewire::test('pages::owners.create'))
        ->set('consentDataProcessing', true)
        ->set('consentReminders', true)
        ->set('consentMethod', 'VERBAL')
        ->assertSee('Data Privacy Act')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $owner = Owner::query()->with(['pets', 'consents'])->where('full_name', 'Ana Reyes')->firstOrFail();
    expect($owner->mobile)->toBe('+639001112222')
        ->and($owner->email)->toBe('ana@example.test')
        ->and($owner->pets->pluck('name')->all())->toBe(['Choco'])
        ->and($owner->hasConsent(ConsentType::DATA_PROCESSING))->toBeTrue()
        ->and($owner->hasConsent(ConsentType::REMINDERS))->toBeTrue()
        ->and($owner->consentFor(ConsentType::REMINDERS)->method->value)->toBe('VERBAL');

    expect(AccessLog::query()->where('action', AccessAction::CREATE)->where('entity_type', 'Owner')->where('entity_id', $owner->id)->exists())->toBeTrue();
});

it('records a refused reminder consent so reminders are never sent', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    fillRegistration(Livewire::test('pages::owners.create'))
        ->set('consentDataProcessing', true)
        ->set('consentReminders', false)
        ->call('save')
        ->assertHasNoErrors();

    $owner = Owner::query()->where('full_name', 'Ana Reyes')->firstOrFail();
    expect($owner->consentFor(ConsentType::REMINDERS)?->given)->toBeFalse()
        ->and($owner->canReceiveReminders())->toBeFalse();
});

it('requires data processing consent', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    fillRegistration(Livewire::test('pages::owners.create'))
        ->call('save')
        ->assertHasErrors('consentDataProcessing');

    expect(Owner::query()->count())->toBe(0);
});

it('validates the mobile number and the reminder channel', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    fillRegistration(Livewire::test('pages::owners.create'))
        ->set('consentDataProcessing', true)
        ->set('ownerForm.mobile', '12345')
        ->call('save')
        ->assertHasErrors('ownerForm.mobile');

    fillRegistration(Livewire::test('pages::owners.create'))
        ->set('consentDataProcessing', true)
        ->set('ownerForm.email', '')
        ->set('ownerForm.preferred_channel', 'EMAIL')
        ->call('save')
        ->assertHasErrors('ownerForm.email');
});

it('rejects a microchip number that belongs to another pet', function () {
    $this->actingAs(staff(Role::FRONT_DESK));
    $other = Owner::query()->create(['full_name' => 'Other Owner', 'mobile' => '+639000000001']);
    $other->pets()->create(['name' => 'Rex', 'species' => 'DOG', 'microchip_number' => '000000000000001']);

    fillRegistration(Livewire::test('pages::owners.create'))
        ->set('consentDataProcessing', true)
        ->set('petForm.microchip_number', '000000000000001')
        ->call('save')
        ->assertHasErrors('petForm.microchip_number');
});

it('can register an owner without a pet', function () {
    $this->actingAs(staff(Role::VET));

    fillRegistration(Livewire::test('pages::owners.create'))
        ->set('addPet', false)
        ->set('petForm.name', '')
        ->set('consentDataProcessing', true)
        ->call('save')
        ->assertHasNoErrors();

    expect(Owner::query()->firstOrFail()->pets()->count())->toBe(0);
});
