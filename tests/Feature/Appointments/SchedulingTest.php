<?php

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Visit;
use App\Services\Appointments\AppointmentScheduler;
use App\Services\Appointments\CheckIn;
use App\Services\Appointments\SlotTaken;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->vet = staff(Role::VET);
    $this->owner = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->at = CarbonImmutable::tomorrow()->setTime(10, 0);
    $this->book = fn (array $extra = [], bool $override = false) => app(AppointmentScheduler::class)->book([
        'owner_id' => $this->owner->id,
        'pet_id' => $this->pet->id,
        'vet_id' => $this->vet->id,
        'starts_at' => $this->at,
        'duration_minutes' => 30,
        'source' => AppointmentSource::PHONE,
        ...$extra,
    ], $override);
});

it('blocks an overlapping booking for the same vet', function () {
    $this->actingAs(staff());
    ($this->book)();

    expect(fn () => ($this->book)(['starts_at' => $this->at->addMinutes(15)]))->toThrow(SlotTaken::class);
    expect(Appointment::query()->count())->toBe(1);
});

it('allows back-to-back bookings and a different vet at the same time', function () {
    $this->actingAs(staff());
    ($this->book)();
    ($this->book)(['starts_at' => $this->at->addMinutes(30)]);
    ($this->book)(['vet_id' => staff(Role::VET)->id]);

    expect(Appointment::query()->count())->toBe(3);
});

it('ignores cancelled and no-show appointments when checking overlap', function () {
    $this->actingAs(staff());
    $first = ($this->book)();
    app(AppointmentScheduler::class)->cancel($first, 'Owner called');

    expect(($this->book)()->exists)->toBeTrue();
});

it('lets the front desk or an admin override an overlap, but not a vet', function () {
    $this->actingAs(staff(Role::VET));
    ($this->book)();
    expect(fn () => ($this->book)([], true))->toThrow(InvalidArgumentException::class);

    $this->actingAs(staff(Role::FRONT_DESK));
    ($this->book)([], true);
    $this->actingAs(staff(Role::ADMIN));
    ($this->book)([], true);
    expect(Appointment::query()->count())->toBe(3);
});

it('moves an appointment and refuses to move onto another one', function () {
    $this->actingAs(staff());
    $a = ($this->book)();
    $b = ($this->book)(['starts_at' => $this->at->addHour()]);

    app(AppointmentScheduler::class)->move($a, $this->at->addHours(2), $this->vet->id);
    expect($a->refresh()->starts_at->format('H:i'))->toBe('12:00');

    expect(fn () => app(AppointmentScheduler::class)->move($a, $b->starts_at, $this->vet->id))->toThrow(SlotTaken::class);
});

it('requires a reason to cancel from the calendar', function () {
    $this->actingAs(staff());
    $a = ($this->book)();

    Livewire::test('pages::appointments.calendar')
        ->call('open', $a->id)
        ->set('cancelReason', '')
        ->call('cancel')
        ->assertHasErrors('cancelReason')
        ->set('cancelReason', 'Owner is travelling')
        ->call('cancel');

    expect($a->refresh())
        ->status->toBe(AppointmentStatus::CANCELLED)
        ->cancel_reason->toBe('Owner is travelling');
});

it('checks in with the next queue number and opens a visit', function () {
    $this->actingAs(staff());
    $first = ($this->book)(['starts_at' => now()->setTime(9, 0)]);
    $second = ($this->book)(['starts_at' => now()->setTime(9, 30)]);

    $visit = app(CheckIn::class)->checkIn($second);
    app(CheckIn::class)->checkIn($first);

    expect($second->refresh())->status->toBe(AppointmentStatus::IN_CONSULTATION)->queue_number->toBe(1)
        ->and($first->refresh()->queue_number)->toBe(2)
        ->and($visit)->status->toBe(VisitStatus::OPEN)->vet_id->toBe($this->vet->id)->appointment_id->toBe($second->id);
});

it('adds walk-ins to the queue without blocking on the calendar', function () {
    $this->actingAs(staff());
    ($this->book)(['starts_at' => now()->subMinutes(5)]);

    $visit = app(CheckIn::class)->walkIn($this->pet, $this->vet->id, null, 'Limping');

    expect($visit->appointment)
        ->source->toBe(AppointmentSource::WALK_IN)
        ->status->toBe(AppointmentStatus::IN_CONSULTATION)
        ->queue_number->toBe(1)
        ->and(Visit::query()->count())->toBe(1);
});

it('adds a walk-in from the queue page', function () {
    $this->actingAs(staff());

    Livewire::test('pages::appointments.queue')
        ->call('openWalkIn')
        ->set('ownerName', $this->pet->owner->full_name)
        ->set('petName', 'Bant')
        ->assertSee('Bantay')
        ->set('petId', $this->pet->id)
        ->call('addWalkIn')
        ->assertHasNoErrors()
        ->assertSee('Bantay');

    expect(Appointment::query()->first()->queue_number)->toBe(1);
});

it('registers a new owner first when the walk-in is not found, then starts the consultation', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::appointments.queue')
        ->call('openWalkIn')
        ->set('ownerName', 'Rosa Demo Santos')
        ->assertSee('Register new owner')
        ->call('addWalkIn')
        ->assertHasErrors(['petId'])
        ->call('startRegister')
        ->set('petName', 'Mingming')
        ->set('species', 'CAT')
        ->set('mobile', '0917 000 0001')
        ->set('consent', true)
        ->call('register')
        ->assertHasNoErrors()
        ->assertSet('registering', false)
        ->assertSee('Mingming')
        ->call('addWalkIn')
        ->assertHasNoErrors();

    $owner = Owner::query()->where('full_name', 'Rosa Demo Santos')->firstOrFail();
    expect($owner->mobile)->toBe('+639170000001')
        ->and($owner->pets()->sole()->species->value)->toBe('CAT')
        ->and($owner->consents()->count())->toBeGreaterThan(0)
        ->and(Appointment::query()->where('owner_id', $owner->id)->first()->status)->toBe(AppointmentStatus::IN_CONSULTATION);
});

it('adds a new pet to a known walk-in client without a second owner record', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::appointments.queue')
        ->call('openWalkIn')
        ->set('ownerName', 'Juan Dela')
        ->assertSee('Bantay')
        ->call('startRegister', $this->owner->id)
        ->set('petName', 'Muning')
        ->call('register')
        ->assertHasNoErrors()
        ->call('addWalkIn');

    expect(Owner::query()->count())->toBe(1)->and($this->owner->pets()->count())->toBe(2);
});

it('asks for the owner consent before registering a new walk-in', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::appointments.queue')
        ->set('ownerName', 'New Demo Owner')
        ->call('startRegister')
        ->set('petName', 'Kiko')
        ->call('register')
        ->assertHasErrors(['consent']);

    expect(Owner::query()->where('full_name', 'New Demo Owner')->exists())->toBeFalse();
});

it('books from the calendar and shows the overlap warning', function () {
    $this->actingAs(staff());
    ($this->book)();

    Livewire::test('pages::appointments.calendar', ['date' => $this->at->toDateString()])
        ->call('newAppointment', $this->vet->id, 10 * 60 + 15)
        ->call('pickOwner', $this->owner->id)
        ->call('save')
        ->assertSet('overlapMessage', fn ($m) => str_contains((string) $m, '10:00'))
        ->set('formTime', '11:00')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Bantay');

    expect(Appointment::query()->count())->toBe(2);
});

it('moves by drag and drop in the day view', function () {
    $this->actingAs(staff());
    $a = ($this->book)();
    $other = staff(Role::VET);

    Livewire::test('pages::appointments.calendar', ['date' => $this->at->toDateString()])
        ->call('moveTo', $a->id, $other->id, 14 * 60 + 7);

    expect($a->refresh())->vet_id->toBe($other->id)
        ->and($a->starts_at->format('H:i'))->toBe('14:00');
});

it('lets a vet move only their own appointments', function () {
    $mine = ($this->book)();
    $theirs = ($this->book)(['vet_id' => staff(Role::VET)->id]);
    $this->actingAs($this->vet);

    Livewire::test('pages::appointments.calendar', ['date' => $this->at->toDateString()])
        ->call('moveTo', $theirs->id, $this->vet->id, 15 * 60)
        ->assertForbidden();

    Livewire::test('pages::appointments.calendar', ['date' => $this->at->toDateString()])
        ->call('moveTo', $mine->id, $this->vet->id, 15 * 60);
    expect($mine->refresh()->starts_at->format('H:i'))->toBe('15:00');
});

it('opens the calendar from the owner page with the owner chosen', function () {
    $this->actingAs(staff());

    $this->get(route('calendar', ['owner' => $this->owner->id]))->assertOk()->assertSee('Juan Dela Cruz');
});

it('shows the calendar, queue and requests pages to the right roles', function () {
    foreach ([Role::ADMIN, Role::VET, Role::FRONT_DESK] as $role) {
        $this->actingAs(staff($role))->get(route('calendar'))->assertOk();
        $this->actingAs(staff($role))->get(route('appointments.queue'))->assertOk();
    }
    $this->actingAs(staff(Role::VET))->get(route('appointments.requests'))->assertForbidden();
    $this->actingAs(staff(Role::FRONT_DESK))->get(route('appointments.requests'))->assertOk();
});

it('jumps to a date, counts the week and shows each status colour once', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::appointments.calendar', ['view' => 'week'])
        ->set('date', '2027-03-10')
        ->assertSet('date', '2027-03-10')
        ->assertSee('8 Mar – 14 Mar 2027')
        ->assertSee('No appointments')
        ->assertSee(__('appointments.week_hint'))
        ->assertSeeInOrder([__('appointments.legend'), 'In consultation', 'Done']);

    expect(substr_count(Livewire::test('pages::appointments.calendar')->html(), '>In consultation</span>'))->toBe(1);
});

it('stays on the chosen day while booking, and only moves to the day an appointment was booked for', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::appointments.calendar', ['date' => '2027-03-10'])
        ->call('go', 'prev')->call('go', 'prev')
        ->assertSet('date', '2027-03-08')
        ->call('newAppointment', null, null)
        ->assertSet('formDate', '2027-03-08')
        ->assertSet('date', '2027-03-08')
        ->set('date', '')
        ->assertSet('date', today()->toDateString());
});

it('says how far the shown day is from today and offers a way back only when away', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::appointments.calendar')
        ->assertSee(__('appointments.today'))
        ->assertDontSee(__('appointments.back_today'))
        ->call('go', 'next')->call('go', 'next')
        ->assertSee(__('appointments.days_ahead', ['n' => 2]))
        ->assertSee(__('appointments.back_today'))
        ->call('go', 'today')
        ->assertSet('date', today()->toDateString());
});
