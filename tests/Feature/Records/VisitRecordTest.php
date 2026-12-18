<?php

use App\Enums\AccessAction;
use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Models\AccessLog;
use App\Models\Appointment;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\ServiceType;
use App\Models\Visit;
use App\Models\VisitAddendum;
use App\Models\WeightRecord;
use App\Services\Visits\VisitRecorder;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->vet = staff(Role::VET);
    $this->owner = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->actingAs($this->vet);
    $this->visit = app(VisitRecorder::class)->start($this->pet, $this->vet, 'Vomiting');
});

it('adds one weight record per visit and updates it on later saves', function () {
    $recorder = app(VisitRecorder::class);
    $recorder->save($this->visit, ['weight_kg' => '12.5']);
    $recorder->save($this->visit->refresh(), ['weight_kg' => '12.8']);

    expect(WeightRecord::query()->where('pet_id', $this->pet->id)->sole())
        ->weight_kg->toEqual('12.800')
        ->visit_id->toBe($this->visit->id);
});

it('does not write or log unchanged autosaves', function () {
    $recorder = app(VisitRecorder::class);
    expect($recorder->save($this->visit, ['subjective' => 'Vomited twice']))->toBeTrue();
    $logs = AccessLog::query()->count();

    expect($recorder->save($this->visit->refresh(), ['subjective' => 'Vomited twice']))->toBeFalse()
        ->and(AccessLog::query()->count())->toBe($logs);
});

it('autosaves from the visit page and saves SOAP notes', function () {
    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->set('form.subjective', 'Vomited twice since last night')
        ->set('form.temperature_c', '39.1')
        ->call('autosave')
        ->assertSet('savedAt', fn ($v) => $v !== null);

    expect($this->visit->refresh())
        ->subjective->toBe('Vomited twice since last night')
        ->temperature_c->toEqual('39.1');
});

it('signs the visit, makes it read only and finishes the appointment', function () {
    $appointment = Appointment::query()->create([
        'branch_id' => $this->visit->branch_id, 'owner_id' => $this->owner->id, 'pet_id' => $this->pet->id, 'vet_id' => $this->vet->id,
        'starts_at' => now(), 'duration_minutes' => 30, 'source' => AppointmentSource::WALK_IN, 'status' => AppointmentStatus::IN_CONSULTATION,
    ]);
    $this->visit->forceFill(['appointment_id' => $appointment->id])->save();

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->set('form.assessment', 'Acute gastritis')
        ->call('sign')
        ->assertHasNoErrors();

    $visit = $this->visit->refresh();
    expect($visit)->status->toBe(VisitStatus::SIGNED)->signed_by_id->toBe($this->vet->id)->assessment->toBe('Acute gastritis')
        ->and($appointment->refresh()->status)->toBe(AppointmentStatus::DONE);

    expect(fn () => app(VisitRecorder::class)->save($visit, ['plan' => 'changed']))->toThrow(InvalidArgumentException::class);
    Livewire::test('pages::visits.show', ['visit' => $visit])->call('save')->assertForbidden();
    Livewire::test('pages::visits.show', ['visit' => $visit])->set('newDiagnosis', 'x')->call('addDiagnosis')->assertForbidden();
});

it('takes addenda only on signed visits, and addenda cannot be changed', function () {
    expect(fn () => app(VisitRecorder::class)->addAddendum($this->visit, $this->vet, 'Too early'))->toThrow(InvalidArgumentException::class);

    app(VisitRecorder::class)->sign($this->visit, $this->vet);
    Livewire::test('pages::visits.show', ['visit' => $this->visit->refresh()])
        ->set('addendum', 'Owner called: eating again.')
        ->call('addAddendum')
        ->assertSee('Owner called: eating again.');

    $addendum = VisitAddendum::query()->sole();
    expect($addendum->author_id)->toBe($this->vet->id);
    expect(fn () => DB::table('visit_addenda')->where('id', $addendum->id)->update(['text' => 'edited']))->toThrow(QueryException::class);
    expect(fn () => DB::table('visit_addenda')->where('id', $addendum->id)->delete())->toThrow(QueryException::class);
});

it('adds and removes diagnoses and procedures while open', function () {
    $service = ServiceType::query()->create(['name' => 'Ear cleaning', 'category' => 'CONSULT', 'default_duration_minutes' => 15, 'active' => true]);

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->set('newDiagnosis', 'Ear mites')
        ->call('addDiagnosis')
        ->set('procedureServiceId', $service->id)
        ->set('procedureQty', 2)
        ->call('addProcedure')
        ->assertSee('Ear mites')
        ->assertSee($service->name.' × 2');

    $dx = $this->visit->diagnoses()->sole();
    Livewire::test('pages::visits.show', ['visit' => $this->visit])->call('removeDiagnosis', $dx->id)->assertDontSee('Ear mites');
    expect($this->visit->diagnoses()->count())->toBe(0)
        ->and($this->visit->diagnoses()->withTrashed()->count())->toBe(1);
});

it('shows front desk the reason only, never the notes', function () {
    app(VisitRecorder::class)->save($this->visit, ['subjective' => 'Secret clinical history', 'assessment' => 'Private assessment']);
    $this->visit->diagnoses()->create(['text' => 'Hidden diagnosis']);

    $this->actingAs(staff(Role::FRONT_DESK))
        ->get(route('visits.show', $this->visit))
        ->assertOk()
        ->assertSee('Vomiting')
        ->assertDontSee('Secret clinical history')
        ->assertDontSee('Private assessment')
        ->assertDontSee('Hidden diagnosis');
});

it('lets only vets sign', function () {
    $this->actingAs(staff(Role::ADMIN));
    Livewire::test('pages::visits.show', ['visit' => $this->visit])->call('sign')->assertForbidden();
});

it('logs a VIEW when the visit is opened', function () {
    $this->get(route('visits.show', $this->visit))->assertOk();

    expect(AccessLog::query()->where('action', AccessAction::VIEW)->where('entity_id', $this->visit->id)->exists())->toBeTrue();
});

it('starts a new visit from the owner page (vets only)', function () {
    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('startVisit', $this->pet->id)
        ->assertRedirect();
    expect(Visit::query()->where('pet_id', $this->pet->id)->count())->toBe(2);

    $this->actingAs(staff(Role::FRONT_DESK));
    Livewire::test('pages::owners.show', ['owner' => $this->owner])->call('startVisit', $this->pet->id)->assertForbidden();
});
