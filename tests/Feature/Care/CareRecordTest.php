<?php

use App\Enums\AccessAction;
use App\Enums\Role;
use App\Enums\VisitStatus;
use App\Mail\VaccinationCertificateMail;
use App\Models\AccessLog;
use App\Models\CareRecord;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\VaccineProduct;
use App\Services\Care\RecordCare;
use App\Services\Visits\VisitRecorder;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->vet = staff(Role::VET);
    $this->actingAs($this->vet);
    $this->owner = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->product = VaccineProduct::query()->create(['name' => 'DHPPiL booster', 'species' => 'DOG', 'kind' => 'VACCINE', 'default_interval_days' => 365]);
    $this->visit = app(VisitRecorder::class)->start($this->pet, $this->vet, 'Vaccination');
});

it('prefills the next due date from the product interval', function () {
    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newCare')
        ->set('careGivenAt', '2026-12-17')
        ->set('careProductId', $this->product->id)
        ->assertSet('careNextDue', '2027-12-17')
        ->set('careLot', 'LOT42')
        ->call('saveCare')
        ->assertHasNoErrors();

    expect(CareRecord::query()->sole())
        ->visit_id->toBe($this->visit->id)
        ->lot_number->toBe('LOT42')
        ->next_due_date->toDateString()->toBe('2027-12-17');
});

it('requires a next due date or a reason for no follow-up', function () {
    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newCare')
        ->set('careGivenAt', '2026-12-17')
        ->set('careNextDue', '')
        ->call('saveCare')
        ->assertHasErrors('careNextDue')
        ->set('careNoFollowUp', true)
        ->call('saveCare')
        ->assertHasErrors('careReason')
        ->set('careReason', 'Last dose of the series')
        ->call('saveCare')
        ->assertHasNoErrors();
});

it('blocks signing until every care item has a next dose decision', function () {
    $care = CareRecord::query()->create(['pet_id' => $this->pet->id, 'visit_id' => $this->visit->id, 'kind' => 'DEWORMING', 'given_at' => today()]);

    expect(fn () => app(VisitRecorder::class)->sign($this->visit->refresh(), $this->vet))
        ->toThrow(InvalidArgumentException::class, 'next due date');

    app(RecordCare::class)->setNextDose($care, today()->addDays(90)->toDateString(), false, null);
    app(VisitRecorder::class)->sign($this->visit->refresh(), $this->vet);
    expect($this->visit->refresh()->status)->toBe(VisitStatus::SIGNED);
});

it('shows the sign error on the visit page', function () {
    CareRecord::query()->create(['pet_id' => $this->pet->id, 'visit_id' => $this->visit->id, 'kind' => 'VACCINE', 'given_at' => today()]);

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->set('form.reason', 'Vaccination')
        ->call('sign')
        ->assertHasErrors('sign');
    expect($this->visit->refresh()->status)->not->toBe(VisitStatus::SIGNED);
});

it('lets front desk set the next dose but not record a vaccine', function () {
    $care = CareRecord::query()->create(['pet_id' => $this->pet->id, 'visit_id' => $this->visit->id, 'kind' => 'VACCINE', 'given_at' => today()]);
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newCare')->assertForbidden();

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('editNextDose', $care->id)
        ->set('nextDoseDate', today()->addYear()->toDateString())
        ->call('saveNextDose')
        ->assertHasNoErrors();
    expect($care->refresh()->next_due_date)->not->toBeNull();
});

it('prints a vaccination certificate and logs it', function () {
    app(RecordCare::class)->record($this->pet, ['kind' => 'VACCINE', 'vaccine_product_id' => $this->product->id,
        'given_at' => today()->toDateString(), 'next_due_date' => today()->addYear()->toDateString(), 'lot_number' => 'L1'], $this->visit);

    $response = $this->get(route('pets.certificate', $this->pet))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(substr($response->getContent(), 0, 4))->toBe('%PDF');
    expect(AccessLog::query()->where('action', AccessAction::PRINT)->where('entity_id', $this->pet->id)->exists())->toBeTrue();
});

it('emails the certificate to the owner', function () {
    Mail::fake();
    $this->owner->forceFill(['email' => 'juan@example.test'])->save();
    app(RecordCare::class)->record($this->pet, ['kind' => 'VACCINE', 'vaccine_product_id' => $this->product->id,
        'given_at' => today()->toDateString(), 'next_due_date' => today()->addYear()->toDateString()], $this->visit);

    Livewire::test('pages::visits.show', ['visit' => $this->visit])->call('emailCertificate');

    Mail::assertSent(VaccinationCertificateMail::class, fn ($m) => $m->hasTo('juan@example.test'));
});

it('saves the vaccine when the window is closed without pressing Save', function () {
    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newCare')
        ->set('careProductId', $this->product->id)
        ->call('closeCare')
        ->assertHasNoErrors()
        ->assertSet('careOpen', false);

    expect(CareRecord::query()->where('visit_id', $this->visit->id)->count())->toBe(1);
});

it('keeps the window open and explains when a closed entry is missing something', function () {
    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newCare')
        ->set('careKind', 'DEWORMING')
        ->set('careNextDue', '')
        ->call('closeCare')
        ->assertHasErrors('careNextDue')
        ->assertSee(__('care.fix_first'));

    expect(CareRecord::query()->count())->toBe(0);
});

it('throws an entry away only on "Don\'t save", and does not save twice after Save', function () {
    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newCare')
        ->set('careProductId', $this->product->id)
        ->call('discardCare')
        ->call('closeCare');
    expect(CareRecord::query()->count())->toBe(0);

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newCare')
        ->set('careProductId', $this->product->id)
        ->call('saveCare')
        ->call('closeCare');
    expect(CareRecord::query()->count())->toBe(1);
});
