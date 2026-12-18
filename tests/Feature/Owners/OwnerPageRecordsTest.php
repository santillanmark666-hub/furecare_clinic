<?php

use App\Enums\AbnormalFlag;
use App\Enums\PaymentMethod;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\CareRecord;
use App\Models\LabPanel;
use App\Models\LabPanelTemplate;
use App\Models\LabResult;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\VaccineProduct;
use App\Models\Visit;
use App\Services\Billing\Invoices;
use App\Services\Records\Attachments;
use App\Support\CurrentClinic;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->vet = staff(Role::VET);
    $this->owner = Owner::query()->create(['full_name' => 'Maria Santos', 'mobile' => '+639001234567']);
    $this->rex = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Rex', 'species' => 'DOG']);
    $this->mimi = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Mimi', 'species' => 'CAT']);
    $branch = app(CurrentClinic::class)->branch();

    foreach ([[$this->rex, '2025-03-01', 'Limping'], [$this->mimi, '2025-06-01', 'Vomiting'], [$this->rex, '2026-01-10', 'Itchy skin']] as [$pet, $date, $reason]) {
        Visit::query()->create(['branch_id' => $branch->id, 'pet_id' => $pet->id, 'vet_id' => $this->vet->id, 'started_at' => $date.' 09:00:00',
            'reason' => $reason, 'subjective' => 'Owner says: '.$reason, 'status' => 'SIGNED']);
    }
});

function timelineTitles($component): array
{
    return $component->get('timeline')->pluck('title')->all();
}

it('shows every pet under All pets and filters by date range', function () {
    $this->actingAs($this->vet);
    $page = Livewire::test('pages::owners.show', ['owner' => $this->owner]); // opens on "All pets" (U.43)

    expect(timelineTitles($page))->toBe(['Itchy skin', 'Vomiting', 'Limping']);

    $page->set('recordsFrom', '2025-05-01')->set('recordsTo', '2025-12-31');
    expect(timelineTitles($page))->toBe(['Vomiting']);

    $page->set('recordsPetId', $this->rex->id)->set('recordsFrom', '')->set('recordsTo', '');
    expect(timelineTitles($page))->toBe(['Itchy skin', 'Limping']);
});

it('expands a visit in place for vets but only shows the reason to front desk', function () {
    $visit = Visit::query()->where('reason', 'Limping')->sole();

    $this->actingAs($this->vet);
    Livewire::test('pages::owners.show', ['owner' => $this->owner])->set('recordsPetId', $this->rex->id)
        ->call('toggleEntry', 'visit:'.$visit->id)
        ->assertSee('Owner says: Limping');

    $this->actingAs(staff(Role::FRONT_DESK));
    Livewire::test('pages::owners.show', ['owner' => $this->owner])->set('recordsPetId', $this->rex->id)
        ->call('toggleEntry', 'visit:'.$visit->id)
        ->assertDontSee('Owner says: Limping')
        ->assertSee('Notes and diagnoses are for vets and admins');
});

it('compares the same lab panel across dates', function () {
    $this->actingAs($this->vet);
    $template = LabPanelTemplate::query()->create(['name' => 'CBC', 'species' => 'DOG', 'analytes' => []]);
    foreach ([['2025-01-05', '12.0', null], ['2025-09-05', '25.0', AbnormalFlag::HIGH]] as [$date, $value, $flag]) {
        $panel = LabPanel::query()->create(['pet_id' => $this->rex->id, 'template_id' => $template->id, 'result_date' => $date]);
        LabResult::query()->create(['panel_id' => $panel->id, 'pet_id' => $this->rex->id, 'test_name' => 'WBC', 'value' => $value, 'unit' => '10^9/L',
            'reference_low' => 6, 'reference_high' => 17, 'abnormal' => $flag]);
    }

    $page = Livewire::test('pages::owners.show', ['owner' => $this->owner])->call('openCompare', $panel->id);
    $cmp = $page->get('comparison');

    expect($cmp['panels'])->toHaveCount(2)
        ->and(array_keys($cmp['rows']))->toBe(['WBC'])
        ->and(collect($cmp['rows']['WBC']['values'])->pluck('value')->all())->toBe(['12.0', '25.0']);
});

it('shows the Recent access panel to admins only', function () {
    $this->actingAs($this->vet);
    Livewire::test('pages::owners.show', ['owner' => $this->owner])->assertDontSee('Recent access');

    $this->actingAs(staff(Role::ADMIN));
    $page = Livewire::test('pages::owners.show', ['owner' => $this->owner])->assertSee('Recent access');
    expect($page->get('recentAccess'))->not->toBeEmpty()
        ->and(AccessLog::query()->where('owner_id', $this->owner->id)->where('action', 'VIEW')->count())->toBeGreaterThan(0);
});

it('takes the front desk from the owner page to the oldest unpaid invoice', function () {
    $desk = staff(Role::FRONT_DESK);
    $this->actingAs($desk);
    $billing = app(Invoices::class);
    $invoice = $billing->draftForOwner($this->owner);
    $billing->addManual($invoice, 'Grooming', '1', 35000);
    $billing->finalise($invoice->refresh(), $desk);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('takePayment')
        ->assertRedirect(route('invoices.show', $invoice));

    $billing->takePayment($invoice->refresh(), 35000, PaymentMethod::CASH, null, $desk);
    Livewire::test('pages::owners.show', ['owner' => $this->owner])->call('takePayment')->assertNoRedirect();
});

it('keeps the owner page light for an owner with 5 pets and 10 years of history', function () {
    $this->actingAs(staff(Role::ADMIN));
    $branch = app(CurrentClinic::class)->branch();
    $pets = collect([$this->rex, $this->mimi]);
    foreach (range(1, 3) as $n) {
        $pets->push(Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Pet'.$n, 'species' => 'DOG']));
    }

    $rows = [];
    foreach ($pets as $pet) {
        foreach (range(1, 60) as $i) {
            $rows[] = ['id' => strtolower((string) Str::ulid()), 'branch_id' => $branch->id, 'pet_id' => $pet->id, 'started_at' => now()->subDays($i * 60), 'reason' => 'Checkup '.$i, 'status' => 'SIGNED', 'created_at' => now(), 'updated_at' => now()];
        }
    }
    DB::table('visits')->insert($rows);

    $started = microtime(true);
    DB::enableQueryLog();
    $page = Livewire::test('pages::owners.show', ['owner' => $this->owner]); // opens on "All pets" (U.43)
    $timeline = $page->get('timeline');
    $queries = count(DB::getQueryLog());
    $elapsed = microtime(true) - $started;

    expect($timeline)->toHaveCount(100)
        ->and($queries)->toBeLessThan(80)
        ->and($elapsed)->toBeLessThan(1.5);
});

it('asks which pet a new visit is for when the owner has several pets', function () {
    $this->actingAs($this->vet);
    $before = Visit::query()->count();

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->assertSee(__('owners.profile.which_pet'))
        ->call('chooseVisitPet')
        ->assertNoRedirect();
    expect(Visit::query()->count())->toBe($before);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('startVisit', $this->mimi->id)
        ->assertRedirect();
    expect(Visit::query()->latest('started_at')->first()->pet_id)->toBe($this->mimi->id);
});

it('starts the visit straight away when the owner has one active pet', function () {
    $this->actingAs($this->vet);
    $this->rex->update(['status' => 'DECEASED']);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('chooseVisitPet')
        ->assertRedirect();
    expect(Visit::query()->latest('started_at')->first()->pet_id)->toBe($this->mimi->id);
});

it('shows the vaccines given at a visit when the visit is opened on the owner page', function () {
    $this->actingAs($this->vet);
    $visit = Visit::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'pet_id' => $this->rex->id, 'vet_id' => $this->vet->id,
        'started_at' => now(), 'status' => 'OPEN']);
    $product = VaccineProduct::query()->create(['name' => 'Anti-rabies (demo)', 'species' => 'DOG', 'kind' => 'VACCINE', 'default_interval_days' => 365]);
    CareRecord::query()->create(['pet_id' => $this->rex->id, 'visit_id' => $visit->id, 'kind' => 'VACCINE', 'vaccine_product_id' => $product->id, 'given_at' => today()]);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->set('recordsPetId', 'all')
        ->call('toggleEntry', 'visit:'.$visit->id)
        ->assertSeeHtml('data-test="entry-care"')
        ->assertSee('Anti-rabies (demo)')
        ->assertSee(__('records.open_visit'));
});

it('says when an opened visit has nothing recorded yet', function () {
    $this->actingAs($this->vet);
    $visit = Visit::query()->create(['branch_id' => app(CurrentClinic::class)->branch()->id, 'pet_id' => $this->rex->id, 'vet_id' => $this->vet->id,
        'started_at' => now(), 'status' => 'OPEN']);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->set('recordsPetId', 'all')
        ->call('toggleEntry', 'visit:'.$visit->id)
        ->assertSee(__('records.visit_summary.empty'));
});

it('lets uploads be as large as the forms promise', function () {
    expect(config('livewire.temporary_file_upload.rules'))->toContain('max:'.Attachments::MAX_KB);
});

it('names the pet on every record, also when one pet is chosen', function () {
    $this->actingAs($this->vet);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->set('recordsPetId', $this->rex->id)
        ->assertSeeHtml('data-test="entry-pet"')
        ->assertSee('Itchy skin');
});

it('opens a pet profile with its vaccines and visits', function () {
    $this->actingAs($this->vet);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->call('openProfile', $this->rex->id)
        ->assertSeeHtml('data-test="pet-profile"')
        ->assertSee(__('owners.profile_modal.visits'))
        ->assertSee('Itchy skin')
        ->call('showPetRecords', $this->rex->id)
        ->assertSet('recordsPetId', $this->rex->id);

    expect(AccessLog::query()->where('entity_id', $this->rex->id)->where('action', 'VIEW')->exists())->toBeTrue();
});

it('lists every pet\'s records when the page opens, matching the "All pets" picker', function () {
    $this->actingAs($this->vet);

    Livewire::test('pages::owners.show', ['owner' => $this->owner])
        ->assertSet('recordsPetId', 'all')
        ->assertSee('Vomiting')
        ->assertSee('Itchy skin');
});
