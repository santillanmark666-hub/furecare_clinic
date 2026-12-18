<?php

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\BookingRequestStatus;
use App\Enums\ConsentType;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Enums\Role;
use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\Branch;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Reminder;
use App\Services\Appointments\BookingRequests;
use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\SmsProvider;
use App\Support\CurrentClinic;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    RateLimiter::clear('booking');
    $this->sms = new LogSmsProvider;
    app()->instance(SmsProvider::class, $this->sms);
    $this->form = [
        'branch_id' => app(CurrentClinic::class)->branch()->id,
        'owner_name' => 'Liza Manalo',
        'mobile' => '0900 000 9001',
        'pet_name' => 'Mingming',
        'species' => 'CAT',
        'preferred_date' => today()->addDays(2)->toDateString(),
        'preferred_time' => 'MORNING',
        'reason' => 'First vaccine',
        'consent_data' => '1',
        'consent_reminders' => '1',
    ];
});

it('shows the public booking page without login, with the privacy notice', function () {
    $this->get(route('booking.create'))
        ->assertOk()
        ->assertSee(__('appointments.booking.title'))
        ->assertSee(__('appointments.booking.privacy'))
        ->assertSee('name="website"', false);
});

it('saves a request from the public form', function () {
    $this->post(route('booking.store'), $this->form)->assertRedirect(route('booking.thanks'));

    expect(BookingRequest::query()->sole())
        ->status->toBe(BookingRequestStatus::NEW)
        ->mobile->toBe('+639000009001')
        ->consent_data->toBeTrue()
        ->consent_reminders->toBeTrue();
});

it('requires consent and a valid mobile', function () {
    $this->post(route('booking.store'), [...$this->form, 'consent_data' => null, 'mobile' => '12345'])
        ->assertSessionHasErrors(['consent_data', 'mobile']);

    expect(BookingRequest::query()->count())->toBe(0);
});

it('silently drops requests that fill the honeypot', function () {
    $this->post(route('booking.store'), [...$this->form, 'website' => 'http://spam.example'])
        ->assertRedirect(route('booking.thanks'));

    expect(BookingRequest::query()->count())->toBe(0);
});

it('rate limits the public form', function () {
    foreach (range(1, 5) as $i) {
        $this->post(route('booking.store'), $this->form)->assertRedirect();
    }

    $this->post(route('booking.store'), $this->form)->assertStatus(429);
});

it('confirms a request into a new owner, pet and appointment and texts the owner', function () {
    $this->post(route('booking.store'), $this->form);
    $request = BookingRequest::query()->sole();
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::appointments.requests')
        ->call('select', $request->id)
        ->assertSet('ownerChoice', 'new')
        ->set('formTime', '10:30')
        ->call('confirm')
        ->assertHasNoErrors();

    $owner = Owner::query()->sole();
    $appointment = Appointment::query()->sole();
    expect($owner)->full_name->toBe('Liza Manalo')->mobile->toBe('+639000009001')
        ->and($owner->hasConsent(ConsentType::DATA_PROCESSING))->toBeTrue()
        ->and($owner->hasConsent(ConsentType::REMINDERS))->toBeTrue()
        ->and(Pet::query()->sole()->name)->toBe('Mingming')
        ->and($appointment)->status->toBe(AppointmentStatus::CONFIRMED)->source->toBe(AppointmentSource::ONLINE)
        ->and($appointment->starts_at->format('H:i'))->toBe('10:30')
        ->and($request->refresh())->status->toBe(BookingRequestStatus::CONFIRMED)->appointment_id->toBe($appointment->id);

    expect($this->sms->sent())->toHaveCount(1)
        ->and($this->sms->sent()[0]->to)->toBe('+639000009001')
        ->and($this->sms->sent()[0]->body)->toContain('10:30 AM');
    expect(Reminder::query()->sole())->kind->toBe(ReminderKind::BOOKING_CONFIRMATION)->status->toBe(ReminderStatus::SENT);
});

it('links a request to an existing owner and pet with the same mobile', function () {
    $owner = Owner::query()->create(['full_name' => 'Liza Manalo', 'mobile' => '+639000009001']);
    $pet = Pet::query()->create(['owner_id' => $owner->id, 'name' => 'Mingming', 'species' => 'CAT']);
    $this->post(route('booking.store'), $this->form);
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::appointments.requests')
        ->call('select', BookingRequest::query()->sole()->id)
        ->assertSet('ownerChoice', $owner->id)
        ->assertSet('petChoice', $pet->id)
        ->call('confirm');

    expect(Owner::query()->count())->toBe(1)
        ->and(Pet::query()->count())->toBe(1)
        ->and(Appointment::query()->sole()->pet_id)->toBe($pet->id);
});

it('declines with a reason and texts the owner', function () {
    $this->post(route('booking.store'), $this->form);
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::appointments.requests')
        ->call('select', BookingRequest::query()->sole()->id)
        ->call('decline')
        ->assertHasErrors('declineReason')
        ->set('declineReason', 'Fully booked that day')
        ->call('decline');

    expect(BookingRequest::query()->sole())->status->toBe(BookingRequestStatus::DECLINED)->decline_reason->toBe('Fully booked that day')
        ->and($this->sms->sent())->toHaveCount(1)
        ->and(Owner::query()->count())->toBe(0);
});

it('does not handle the same request twice', function () {
    $this->post(route('booking.store'), $this->form);
    $request = BookingRequest::query()->sole();
    $this->actingAs(staff(Role::FRONT_DESK));
    app(BookingRequests::class)->decline($request, 'Closed');

    expect(fn () => app(BookingRequests::class)->decline($request->refresh(), 'Again'))
        ->toThrow(InvalidArgumentException::class);
});

it('lets the client choose the branch, and files the request under that branch', function () {
    $other = Branch::query()->create(['name' => 'Demo Branch Two', 'address' => 'Demo Street 2', 'active' => true]);

    $this->get(route('booking.create', ['branch' => $other->id]))
        ->assertOk()
        ->assertSee('Demo Street 2')
        ->assertSee('value="'.$other->id.'" selected', false);

    $this->post(route('booking.store'), [...$this->form, 'branch_id' => ''])->assertSessionHasErrors('branch_id');

    $this->post(route('booking.store'), [...$this->form, 'branch_id' => $other->id])->assertRedirect(route('booking.thanks'));
    expect(BookingRequest::query()->withoutGlobalScopes()->sole()->branch_id)->toBe($other->id);
});

it('shows a clear thank-you page with next steps', function () {
    $this->get(route('booking.thanks'))->assertOk()
        ->assertSee('data-test="booking-thanks"', false)
        ->assertSee(__('appointments.booking.thanks_steps')[1])
        ->assertSee(__('appointments.booking.back_home'));
});
