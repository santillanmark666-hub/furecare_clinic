<?php

use App\Enums\AbnormalFlag;
use App\Enums\Role;
use App\Models\LabPanel;
use App\Models\LabPanelTemplate;
use App\Models\Owner;
use App\Models\Pet;
use App\Services\Labs\LabEntry;
use App\Services\Labs\LabFlags;
use App\Services\Visits\VisitRecorder;
use Database\Seeders\LabTemplateSeeder;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->seed(LabTemplateSeeder::class);
    $this->vet = staff(Role::VET);
    $this->actingAs($this->vet);
    $owner = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->visit = app(VisitRecorder::class)->start($this->pet, $this->vet);
    $this->cbc = LabPanelTemplate::query()->where('name', 'CBC')->where('species', 'DOG')->sole();
    $analytes = $this->cbc->analytes;
    foreach ($analytes as &$a) {
        if ($a['name'] === 'WBC') {
            [$a['referenceLow'], $a['referenceHigh']] = [6, 17];
        }
        if ($a['name'] === 'Hematocrit') {
            [$a['referenceLow'], $a['referenceHigh']] = [37, 55];
        }
    }
    $this->cbc->forceFill(['analytes' => $analytes])->save();
});

it('ships templates with names and units but no reference ranges', function () {
    $fresh = LabPanelTemplate::query()->where('name', 'Blood chemistry')->where('species', 'CAT')->sole();

    expect(collect($fresh->analytes)->pluck('referenceLow')->filter()->all())->toBe([])
        ->and(collect($fresh->analytes)->firstWhere('name', 'Creatinine')['unit'])->toBe('µmol/L')
        ->and(LabPanelTemplate::query()->pluck('name')->unique()->sort()->values()->all())->toBe(['Blood chemistry', 'CBC', 'Urinalysis']);
});

it('flags low, normal and high, and ignores text results', function () {
    expect(LabFlags::flag('5.2', 6, 17))->toBe(AbnormalFlag::LOW)
        ->and(LabFlags::flag('12', 6, 17))->toBe(AbnormalFlag::NORMAL)
        ->and(LabFlags::flag('17,5', 6, 17))->toBe(AbnormalFlag::HIGH)
        ->and(LabFlags::flag('trace', 6, 17))->toBeNull()
        ->and(LabFlags::flag('12', null, null))->toBeNull()
        ->and(LabFlags::flag('2', null, 1))->toBe(AbnormalFlag::HIGH);
});

it('enters a CBC from the grid and copies the ranges onto each result', function () {
    $wbc = collect(LabEntry::analytes($this->cbc))->search(fn ($a) => $a['name'] === 'WBC');
    $hct = collect(LabEntry::analytes($this->cbc))->search(fn ($a) => $a['name'] === 'Hematocrit');

    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newLab')
        ->assertSet('labTemplateId', $this->cbc->id)
        ->set("labValues.$wbc", '22.4')
        ->set("labValues.$hct", '45')
        ->call('saveLab')
        ->assertHasNoErrors()
        ->assertSee('22.4');

    $panel = LabPanel::query()->with('results')->sole();
    expect($panel->results)->toHaveCount(2)
        ->and($panel->results->firstWhere('test_name', 'WBC'))->abnormal->toBe(AbnormalFlag::HIGH)->reference_high->toEqual('17.0000')
        ->and($panel->results->firstWhere('test_name', 'Hematocrit')->abnormal)->toBe(AbnormalFlag::NORMAL);

    // Changing the clinic's range later does not change results already recorded.
    $analytes = $this->cbc->analytes;
    foreach ($analytes as &$a) {
        if ($a['name'] === 'WBC') {
            $a['referenceHigh'] = 30;
        }
    }
    $this->cbc->forceFill(['analytes' => $analytes])->save();
    expect($panel->results()->where('test_name', 'WBC')->sole()->abnormal)->toBe(AbnormalFlag::HIGH);
});

it('refuses an empty lab panel', function () {
    Livewire::test('pages::visits.show', ['visit' => $this->visit])
        ->call('newLab')
        ->call('saveLab')
        ->assertHasErrors('labValues');
});

it('lets an admin set reference ranges, and nobody else', function () {
    $this->actingAs(staff(Role::ADMIN));
    $index = collect($this->cbc->analytes)->search(fn ($a) => $a['name'] === 'Platelets');

    Livewire::test('pages::admin.lab-templates')
        ->call('choose', $this->cbc->id)
        ->set("ranges.$index.low", '200')
        ->set("ranges.$index.high", '500')
        ->call('save')
        ->assertHasNoErrors();
    expect(collect($this->cbc->refresh()->analytes)->firstWhere('name', 'Platelets'))
        ->referenceLow->toEqual(200)->referenceHigh->toEqual(500);

    Livewire::test('pages::admin.lab-templates')
        ->call('choose', $this->cbc->id)
        ->set("ranges.$index.low", '600')
        ->call('save')
        ->assertHasErrors();

    $this->actingAs($this->vet)->get(route('admin.lab-templates'))->assertForbidden();
});
