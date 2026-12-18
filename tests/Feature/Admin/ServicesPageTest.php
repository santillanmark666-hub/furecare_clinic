<?php

use App\Enums\Role;
use App\Models\ServiceType;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
});

it('lets an admin add a service that can then be booked', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::admin.services')
        ->call('edit')
        ->set('name', 'Dental cleaning')
        ->set('category', 'OTHER')
        ->set('price', '1200')
        ->set('duration', '45')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Dental cleaning')
        ->assertSee('₱1,200.00');

    $service = ServiceType::query()->where('name', 'Dental cleaning')->sole();
    expect($service->price)->toBe(120000)->and($service->default_duration_minutes)->toBe(45)->and($service->active)->toBeTrue();

    Livewire::test('pages::appointments.calendar')->assertSee('Dental cleaning');
});

it('switches a service off so it can no longer be booked, and back on', function () {
    $this->actingAs(staff(Role::ADMIN));
    $service = ServiceType::query()->create(['name' => 'Ear cleaning', 'category' => 'OTHER', 'default_duration_minutes' => 15, 'price' => 30000, 'active' => true]);

    Livewire::test('pages::admin.services')->call('toggle', $service->id)->assertSee(__('services.inactive'));
    expect($service->fresh()->active)->toBeFalse();
    Livewire::test('pages::appointments.calendar')->assertDontSee('Ear cleaning');

    Livewire::test('pages::admin.services')->call('toggle', $service->id);
    expect($service->fresh()->active)->toBeTrue();
});

it('does not allow two services with the same name or a missing price', function () {
    $this->actingAs(staff(Role::ADMIN));
    ServiceType::query()->create(['name' => 'Ear cleaning', 'category' => 'OTHER', 'default_duration_minutes' => 15, 'price' => 30000, 'active' => true]);

    Livewire::test('pages::admin.services')
        ->call('edit')->set('name', 'Ear cleaning')->set('price', '')
        ->call('save')
        ->assertHasErrors(['name', 'price']);
});

it('is only for staff who manage settings', function () {
    $this->actingAs(staff(Role::FRONT_DESK));
    $this->get(route('admin.services'))->assertForbidden();
    $this->actingAs(staff(Role::VET));
    $this->get(route('admin.services'))->assertForbidden();
});
