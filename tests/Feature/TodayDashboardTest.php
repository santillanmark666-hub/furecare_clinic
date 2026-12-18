<?php

use App\Enums\AppointmentStatus;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\ServiceType;
use App\Models\Visit;
use App\Services\Inventory\StockAlerts;
use App\Support\CurrentClinic;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->vet = staff(Role::VET);
    $this->otherVet = staff(Role::VET);
    $branch = app(CurrentClinic::class)->branch();
    $owner = Owner::query()->create(['full_name' => 'Rosa Reyes', 'mobile' => '+639001234567']);
    $pet = Pet::query()->create(['owner_id' => $owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $svc = ServiceType::query()->create(['name' => 'Consultation', 'category' => 'CONSULT', 'price' => 50000]);
    foreach ([$this->vet, $this->otherVet] as $i => $vet) {
        Appointment::query()->create(['branch_id' => $branch->id, 'owner_id' => $owner->id, 'pet_id' => $pet->id, 'vet_id' => $vet->id, 'service_type_id' => $svc->id,
            'starts_at' => today()->setTime(9 + $i, 0), 'duration_minutes' => 30, 'source' => 'PHONE', 'status' => AppointmentStatus::CHECKED_IN]);
    }
    Visit::query()->create(['branch_id' => $branch->id, 'pet_id' => $pet->id, 'vet_id' => $this->vet->id, 'started_at' => now(), 'reason' => 'Limping', 'status' => 'OPEN']);
});

it('shows a vet only their own appointments and open visits', function () {
    $this->actingAs($this->vet);
    $page = Livewire::test('pages::today');

    expect($page->get('appointments'))->toHaveCount(1)->and($page->get('openVisits'))->toHaveCount(1)
        ->and($page->get('stock'))->toBeNull()->and($page->get('sms'))->toBeNull();

    $this->actingAs($this->otherVet);
    expect(Livewire::test('pages::today')->get('openVisits'))->toHaveCount(0);
});

it('shows front desk everything booked today plus billing numbers', function () {
    $this->actingAs(staff(Role::FRONT_DESK));
    $page = Livewire::test('pages::today');

    expect($page->get('appointments'))->toHaveCount(2)->and($page->get('waiting'))->toBe(2)->and($page->get('billing'))->toHaveKeys(['drafts', 'unpaid', 'owed', 'collected'])
        ->and($page->get('stock'))->toBeNull();
    $this->get(route('dashboard'))->assertOk()->assertSee('Appointments today');
});

it('shows admins stock and SMS alerts too', function () {
    Cache::forever(StockAlerts::cacheKey(app(CurrentClinic::class)->branch()->id), ['low' => 2, 'expiring' => 1, 'expired' => 0, 'checked_at' => now()->toIso8601String()]);
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::today')->assertSee('2 below reorder level');
});

it('shows friendly error pages without personal data', function () {
    $this->get('/no-such-page')->assertNotFound()->assertSee('Page not found');

    $this->actingAs(staff(Role::VET))->get(route('admin.staff'))->assertForbidden()->assertSee('Not allowed');
});

it('has a skip link and a main landmark for keyboard users', function () {
    $this->actingAs(staff(Role::FRONT_DESK))->get(route('dashboard'))->assertSee('Skip to main content')->assertSee('id="main-content"', false);
});
