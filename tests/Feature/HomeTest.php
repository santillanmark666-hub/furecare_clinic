<?php

use App\Enums\Role;

it('shows guests the public clinic page with a staff log-in link', function () {
    seedClinic();

    $this->get('/')->assertOk()->assertSee('Staff log in')->assertSee(route('login'));
});

it('sends signed-in staff from / to Today', function () {
    seedClinic();
    $this->actingAs(staff(Role::VET))->get('/')->assertRedirect(route('dashboard'));
});

it('shows the Today page with the clinic navigation', function () {
    seedClinic();

    $this->actingAs(staff(Role::FRONT_DESK))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee(__('vet.nav.today'))
        ->assertSee(__('vet.nav.owners'))
        ->assertDontSee(__('vet.nav.staff'))
        ->assertDontSee(__('vet.nav.access_log'));
});

it('shows admin navigation to admins only', function () {
    seedClinic();

    $this->actingAs(staff(Role::ADMIN))
        ->get(route('dashboard'))
        ->assertOk()
        ->assertSee(__('vet.nav.staff'))
        ->assertSee(__('vet.nav.access_log'))
        ->assertSee(__('vet.nav.settings'));
});
