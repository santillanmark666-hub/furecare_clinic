<?php

use App\Enums\Role;

/*
| Server-side enforcement: each role can open only the pages the matrix allows,
| whatever the menu shows (SPEC 4, 7.2).
*/

beforeEach(fn () => seedClinic());

dataset('admin pages', [
    'staff' => ['admin.staff'],
    'clinic settings' => ['admin.settings'],
    'access log' => ['admin.access-log'],
    'access log export' => ['admin.access-log.export'],
]);

it('lets admins open admin pages', function (string $route) {
    $this->actingAs(staff(Role::ADMIN))->get(route($route))->assertOk();
})->with('admin pages');

it('refuses admin pages to vets and front desk', function (string $route, Role $role) {
    $this->actingAs(staff($role))->get(route($route))->assertForbidden();
})->with('admin pages')->with([Role::VET, Role::FRONT_DESK]);

it('sends guests to the login page', function (string $route) {
    $this->get(route($route))->assertRedirect(route('login'));
})->with('admin pages');

it('opens clinic sections for all staff roles', function (string $route, Role $role) {
    $this->actingAs(staff($role))->get(route($route))->assertOk();
})->with(['dashboard', 'calendar', 'owners.index', 'reminders.index', 'inventory.index', 'billing.index', 'reports.index'])
    ->with([Role::ADMIN, Role::VET, Role::FRONT_DESK]);

it('signs owner portal accounts out of the staff app', function () {
    $owner = staff(Role::OWNER);

    $this->actingAs($owner)
        ->get(route('dashboard'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('email');

    $this->assertGuest();
});
