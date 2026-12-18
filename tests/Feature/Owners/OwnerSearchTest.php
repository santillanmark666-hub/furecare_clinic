<?php

use App\Enums\Role;
use App\Models\Owner;
use App\Models\Pet;
use App\Services\Owners\OwnerSearch;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->juan = Owner::query()->create(['full_name' => 'Juan Dela Cruz', 'mobile' => '+639001234567', 'email' => 'juan@example.test']);
    $this->maria = Owner::query()->create(['full_name' => 'Maria Santos', 'mobile' => '+639007654321']);
    Pet::query()->create(['owner_id' => $this->juan->id, 'name' => 'Bantay', 'species' => 'DOG', 'microchip_number' => '000000000000777']);
    Pet::query()->create(['owner_id' => $this->maria->id, 'name' => 'Mingming', 'species' => 'CAT']);
});

it('finds owners by name, surname, mobile, pet name and microchip', function (string $term, string $expected) {
    $names = app(OwnerSearch::class)->search($term)->pluck('full_name')->all();

    expect($names)->toBe([$expected === 'juan' ? 'Juan Dela Cruz' : 'Maria Santos']);
})->with([
    'first name' => ['Juan', 'juan'],
    'surname' => ['Cruz', 'juan'],
    'mobile with 0' => ['0900 765', 'maria'],
    'mobile with +63' => ['+63 900 123', 'juan'],
    'pet name' => ['Ming', 'maria'],
    'microchip' => ['000000000000777', 'juan'],
    'email' => ['juan@', 'juan'],
]);

it('treats LIKE wildcards literally', function () {
    expect(app(OwnerSearch::class)->search('%%'))->toHaveCount(0);
});

it('needs at least two characters', function () {
    expect(app(OwnerSearch::class)->search('J'))->toHaveCount(0);
});

it('hides anonymised owners', function () {
    $this->juan->forceFill(['anonymised_at' => now()])->save();

    expect(app(OwnerSearch::class)->search('Juan'))->toHaveCount(0);
});

it('shows results on the owners screen with one-click links to the owner page', function () {
    $this->actingAs(staff(Role::FRONT_DESK));

    Livewire::test('pages::owners.index')
        ->set('search', 'Bantay')
        ->assertSee('Juan Dela Cruz')
        ->assertSee(route('owners.show', $this->juan))
        ->assertDontSee('Maria Santos');
});
