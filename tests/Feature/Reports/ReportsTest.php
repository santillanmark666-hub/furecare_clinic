<?php

use App\Enums\AppointmentStatus;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Invoice;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\User;
use App\Models\Visit;
use App\Services\Reports\Reports;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->branch = Branch::query()->orderBy('created_at')->firstOrFail();
    $this->admin = staff(Role::ADMIN);
    $this->vet = staff(Role::VET);
    $this->vet2 = staff(Role::VET);
    $this->owner = Owner::query()->create(['full_name' => '=HYPERLINK("x")', 'mobile' => '+639001234567']);
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    foreach ([$this->vet, $this->vet, $this->vet2] as $vet) {
        Visit::query()->create(['branch_id' => $this->branch->id, 'pet_id' => $this->pet->id, 'vet_id' => $vet->id, 'started_at' => now(), 'reason' => 'Check', 'status' => 'SIGNED', 'signed_at' => now()]);
    }
});

function runReport(string $key, ?User $user = null): array
{
    return app(Reports::class)->run($key, CarbonImmutable::now()->subMonth(), CarbonImmutable::now(), [test()->branch->id], $user);
}

it('runs every report without errors', function () {
    foreach (array_keys(Reports::KEYS) as $key) {
        $result = runReport($key, $this->admin);
        expect($result['tables'])->not->toBeEmpty($key);
    }
});

it('counts visits per vet and lets a vet see only their own', function () {
    $this->actingAs($this->admin);
    $perVet = collect(runReport('visits', $this->admin)['tables'][1]['rows'])->pluck(1, 0);
    expect($perVet[$this->vet->name])->toBe(2)->and($perVet[$this->vet2->name])->toBe(1);

    $this->actingAs($this->vet);
    $own = runReport('visits', $this->vet)['tables'][1]['rows'];
    expect($own)->toHaveCount(1)->and($own[0][1])->toBe(2);
});

it('ages unpaid balances', function () {
    Invoice::query()->create(['branch_id' => $this->branch->id, 'owner_id' => $this->owner->id, 'number' => 'INV-1', 'issued_at' => now()->subDays(45), 'status' => 'UNPAID', 'subtotal' => 50000, 'total' => 50000, 'balance' => 50000]);
    Invoice::query()->create(['branch_id' => $this->branch->id, 'owner_id' => $this->owner->id, 'number' => 'INV-2', 'issued_at' => now()->subDays(5), 'status' => 'PARTLY_PAID', 'subtotal' => 20000, 'total' => 20000, 'balance' => 10000]);

    $ageing = collect(runReport('unpaid')['tables'][0]['rows'])->keyBy(0);
    expect($ageing['0–30 days'][2])->toBe(10000)->and($ageing['31–60 days'][2])->toBe(50000)->and($ageing['Over 90 days'][2])->toBe(0);
});

it('works out the no-show rate', function () {
    foreach ([AppointmentStatus::DONE, AppointmentStatus::DONE, AppointmentStatus::DONE, AppointmentStatus::NO_SHOW, AppointmentStatus::CANCELLED] as $status) {
        Appointment::query()->create(['branch_id' => $this->branch->id, 'owner_id' => $this->owner->id, 'pet_id' => $this->pet->id, 'vet_id' => $this->vet->id, 'starts_at' => now()->subDays(2), 'duration_minutes' => 30, 'source' => 'PHONE', 'status' => $status]);
    }
    $rows = runReport('no_shows')['tables'][0]['rows'];
    expect(end($rows))->toBe(['All vets', 4, 1, 25.0]);
});

it('shows each role only the reports it may open', function () {
    expect(array_keys(Reports::availableTo($this->admin)))->toHaveCount(10)
        ->and(array_keys(Reports::availableTo($this->vet)))->toBe(['visits'])
        ->and(array_keys(Reports::availableTo(staff(Role::FRONT_DESK))))->toBe(['patients_seen', 'unpaid', 'vaccines_due']);

    $this->actingAs($this->vet)->get(route('reports.export', 'revenue'))->assertForbidden();
    $this->actingAs(staff(Role::FRONT_DESK))->get(route('reports.export', 'visits'))->assertForbidden();
});

it('renders the reports page and filters by branch', function () {
    $this->actingAs($this->admin);
    Livewire::test('pages::reports.index')->set('report', 'visits')->assertSee('Visits per vet')->assertSee($this->vet->name)
        ->set('report', 'revenue')->assertSee('Collected by payment method')
        ->set('from', '2026-12-10')->set('to', '2026-12-01')->assertHasErrors('to');
});

it('exports CSV, logs the export and neutralises spreadsheet formulas', function () {
    Invoice::query()->create(['branch_id' => $this->branch->id, 'owner_id' => $this->owner->id, 'number' => 'INV-1', 'issued_at' => now()->subDays(45), 'status' => 'UNPAID', 'subtotal' => 50000, 'total' => 50000, 'balance' => 50000]);
    $response = $this->actingAs($this->admin)->get(route('reports.export', ['report' => 'unpaid']));

    $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    $csv = $response->streamedContent();
    expect($csv)->toContain("'=HYPERLINK")->and($csv)->toContain('500.00')->and($csv)->not->toContain(',=HYPERLINK');
    expect(AccessLog::query()->where('action', 'EXPORT')->where('user_id', $this->admin->id)->exists())->toBeTrue();
});

it('only counts branches the user may work in', function () {
    $other = Branch::query()->create(['name' => 'Other', 'active' => true]);
    $this->admin->forceFill(['branch_ids' => [$this->branch->id]])->save();
    $this->actingAs($this->admin);

    expect(Reports::branchIds('all'))->toBe([$this->branch->id])->and(Reports::branchIds($other->id))->toBe([$this->branch->id]);
});

it('shows summary numbers and charts that agree with the tables', function () {
    $result = runReport('visits', $this->admin);
    expect(collect($result['summary'])->pluck('value', 'label')->all())
        ->toMatchArray(['Total visits' => '3', 'Signed' => '3'])
        ->and($result['tables'][0]['chart'])->toBe(['type' => 'time', 'value' => 1])
        ->and($result['tables'][1]['chart'])->toBe(['type' => 'bar', 'value' => 1]);

    $this->actingAs($this->admin);
    Livewire::test('pages::reports.index', ['report' => 'visits'])
        ->assertSee('Total visits')
        ->assertSeeHtml('data-test="report-chart"')
        ->assertSee(__('reports.show_table'));
});

it('builds summary numbers for every report and names payment methods', function () {
    foreach (array_keys(Reports::KEYS) as $key) {
        expect(runReport($key, $this->admin)['summary'])->toBeArray();
    }
    expect(__('billing.methods')['BANK_TRANSFER'])->toBe('Bank transfer');
});

it('counts each pet and owner once per week, month and year', function () {
    $other = Owner::query()->create(['full_name' => 'Liza Demo', 'mobile' => '+639001112222']);
    $cat = Pet::query()->create(['owner_id' => $other->id, 'name' => 'Mingming', 'species' => 'CAT']);
    Visit::query()->create(['branch_id' => $this->branch->id, 'pet_id' => $cat->id, 'vet_id' => $this->vet->id, 'started_at' => now(), 'reason' => 'Check', 'status' => 'OPEN']);

    $result = runReport('patients_seen', $this->admin);
    [$glance, $weeks, $months, $years] = $result['tables'];

    expect($glance['rows'][0])->toBe(['This week (from Monday)', 2, 2, 4])
        ->and($glance['rows'][2])->toBe(['This year', 2, 2, 4])
        ->and(end($weeks['rows'])[1])->toBe(2)
        ->and(end($months['rows']))->toBe([now()->format('Y-m'), 2, 2, 4])
        ->and(end($years['rows'])[0])->toBe(now()->format('Y'))
        ->and($result['summary'][0])->toBe(['label' => 'This week', 'value' => '2 pets', 'note' => '2 owners · 4 visits']);

    $this->actingAs(staff(Role::FRONT_DESK));
    expect(Reports::availableTo(auth()->user()))->toHaveKey('patients_seen');
});
