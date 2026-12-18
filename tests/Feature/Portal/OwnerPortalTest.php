<?php

use App\Enums\AppointmentStatus;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\Appointment;
use App\Models\BookingRequest;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\ServiceType;
use App\Models\Visit;
use App\Services\Owners\RecordConsents;
use App\Services\Payments\OnlinePaymentGateway;
use App\Support\CurrentClinic;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->owner = Owner::query()->create(['full_name' => 'Rosa Reyes', 'mobile' => '+639000001002', 'email' => 'rosa@example.test', 'portal_enabled_at' => now()]);
    app(RecordConsents::class)($this->owner, ['DATA_PROCESSING' => true, 'REMINDERS' => true], ConsentMethod::VERBAL, now());
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->other = Owner::query()->create(['full_name' => 'Ben Santos', 'mobile' => '+639000001003', 'portal_enabled_at' => now()]);
    $this->otherPet = Pet::query()->create(['owner_id' => $this->other->id, 'name' => 'Muning', 'species' => 'CAT']);
});

function portalSignIn(string $identifier = '0900 000 1002'): void
{
    test()->post(route('portal.request'), ['identifier' => $identifier])->assertRedirect(route('portal.login'));
    $code = session('demo_code');
    test()->post(route('portal.verify'), ['identifier' => $identifier, 'code' => $code])->assertRedirect(route('portal.home'));
}

it('signs an enabled owner in with a one-time code', function () {
    portalSignIn();
    $this->get(route('portal.home'))->assertOk()->assertSee('Hello, Rosa Reyes')->assertSee('Bantay')->assertDontSee('Muning');
});

it('rejects wrong codes, locks after five tries and answers the same for unknown numbers', function () {
    $this->post(route('portal.request'), ['identifier' => '0911 111 1111'])->assertSessionHas('sent')->assertSessionMissing('demo_code', fn ($v) => $v !== null);

    $this->post(route('portal.request'), ['identifier' => '0900 000 1002']);
    $code = session('demo_code');
    foreach (range(1, 5) as $i) {
        $this->post(route('portal.verify'), ['identifier' => '0900 000 1002', 'code' => '000000'])->assertSessionHasErrors('code');
    }
    $this->post(route('portal.verify'), ['identifier' => '0900 000 1002', 'code' => $code])->assertSessionHasErrors('code');
    $this->get(route('portal.home'))->assertRedirect(route('portal.login'));
});

it('does not let an owner without portal access sign in', function () {
    $this->owner->forceFill(['portal_enabled_at' => null])->save();
    $this->post(route('portal.request'), ['identifier' => '0900 000 1002']);
    expect(session('demo_code'))->toBeNull();
});

it('keeps owners out of each other\'s records', function () {
    portalSignIn();
    $this->get(route('portal.pet', $this->pet->id))->assertOk()->assertSee('Bantay');
    $this->get(route('portal.pet', $this->otherPet->id))->assertNotFound();
    $this->get(route('portal.certificate', $this->otherPet->id))->assertNotFound();
});

it('shows visit summaries without the SOAP notes', function () {
    $vet = staff(Role::VET);
    Visit::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'pet_id' => $this->pet->id, 'vet_id' => $vet->id, 'started_at' => now()->subDay(),
        'reason' => 'Itchy skin', 'status' => 'SIGNED', 'signed_at' => now(), 'subjective' => 'SECRET-SUBJECTIVE-NOTE', 'assessment' => 'SECRET-ASSESSMENT']);
    portalSignIn();

    $this->get(route('portal.pet', $this->pet->id))->assertOk()->assertSee('Itchy skin')->assertDontSee('SECRET-SUBJECTIVE-NOTE')->assertDontSee('SECRET-ASSESSMENT');
});

it('downloads the vaccination certificate and logs it', function () {
    portalSignIn();
    $this->get(route('portal.certificate', $this->pet->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(AccessLog::query()->where('owner_id', $this->owner->id)->where('action', 'PRINT')->exists())->toBeTrue();
});

it('lets an owner cancel an appointment only more than 24 hours ahead', function () {
    $branch = app(CurrentClinic::class)->branch();
    $svc = ServiceType::query()->create(['name' => 'Consultation', 'category' => 'CONSULT', 'price' => 50000]);
    $make = fn ($at) => Appointment::query()->create(['branch_id' => $branch->id, 'owner_id' => $this->owner->id, 'pet_id' => $this->pet->id, 'service_type_id' => $svc->id,
        'vet_id' => staff(Role::VET)->id, 'starts_at' => $at, 'duration_minutes' => 30, 'source' => 'PHONE', 'status' => AppointmentStatus::BOOKED]);
    $far = $make(now()->addDays(3));
    $near = $make(now()->addHours(5));
    portalSignIn();

    $this->post(route('portal.cancel', $near->id))->assertSessionHasErrors('appointment');
    expect($near->refresh()->status)->toBe(AppointmentStatus::BOOKED);
    $this->post(route('portal.cancel', $far->id))->assertSessionHas('status');
    expect($far->refresh()->status)->toBe(AppointmentStatus::CANCELLED);
});

it('turns an appointment ask into a booking request for front desk', function () {
    portalSignIn();
    $this->post(route('portal.request-appointment'), ['pet_id' => $this->pet->id, 'preferred_date' => today()->addDays(4)->toDateString(), 'preferred_time' => 'MORNING', 'reason' => 'Check-up'])
        ->assertSessionHas('status');
    $req = BookingRequest::query()->firstOrFail();
    expect($req->owner_name)->toBe('Rosa Reyes')->and($req->pet_name)->toBe('Bantay')->and($req->status->value)->toBe('NEW');
});

it('updates contact details and reminder preferences but not the mobile number', function () {
    portalSignIn();
    $this->post(route('portal.profile'), ['email' => 'new@example.test', 'address' => '1 Demo Street', 'preferred_channel' => 'BOTH', 'mobile' => '+639999999999'])->assertSessionHas('status');
    $this->owner->refresh();
    expect($this->owner->email)->toBe('new@example.test')->and($this->owner->mobile)->toBe('+639000001002')->and($this->owner->hasConsent(ConsentType::REMINDERS))->toBeFalse();
});

it('signs the owner out when portal access is switched off', function () {
    portalSignIn();
    $this->owner->forceFill(['portal_enabled_at' => null])->save();
    $this->get(route('portal.home'))->assertRedirect(route('portal.login'));
});

it('lets front desk switch the portal on and off from the owner page', function () {
    $this->actingAs(staff(Role::FRONT_DESK));
    $this->owner->forceFill(['portal_enabled_at' => null])->save();

    Livewire::test('pages::owners.show', ['owner' => $this->owner])->call('togglePortal');
    expect($this->owner->refresh()->portal_enabled_at)->not->toBeNull();
});

it('keeps online payment as an interface only', function () {
    expect(app(OnlinePaymentGateway::class)->isEnabled())->toBeFalse();
});

it('hides the owner portal completely while it is switched off', function () {
    config(['vet.owner_portal' => false]);
    $owner = Owner::query()->create(['full_name' => 'Portal Off Demo', 'mobile' => '+639000009999']);

    $this->get('/portal/login')->assertNotFound();

    $this->actingAs(staff(Role::FRONT_DESK));
    Livewire::test('pages::owners.show', ['owner' => $owner])
        ->assertDontSee(__('portal.staff.enable'))
        ->call('togglePortal')
        ->assertStatus(404);
});
