<?php

use App\Enums\AccessAction;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\User;
use Livewire\Livewire;

beforeEach(fn () => seedClinic());

it('lets an admin create a staff account with a temporary password', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::admin.staff')
        ->set('name', 'Test Vet')
        ->set('email', 'New.Vet@Example.test')
        ->set('role', 'VET')
        ->call('create')
        ->assertHasNoErrors()
        ->assertSet('notice', fn (?string $notice) => str_contains((string) $notice, 'Test Vet'));

    $user = User::query()->where('email', 'new.vet@example.test')->firstOrFail();
    expect($user->role)->toBe(Role::VET)
        ->and($user->must_change_password)->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->branch_ids)->toHaveCount(1);

    expect(AccessLog::query()->where('action', AccessAction::CREATE)->where('entity_id', $user->id)->exists())->toBeTrue();
});

it('rejects a duplicate email', function () {
    $this->actingAs(staff(Role::ADMIN));
    staff(Role::VET, ['email' => 'taken@example.test']);

    Livewire::test('pages::admin.staff')
        ->set('name', 'Someone')->set('email', 'taken@example.test')->set('role', 'VET')
        ->call('create')
        ->assertHasErrors('email');
});

it('does not let anyone create OWNER accounts here', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::admin.staff')
        ->set('name', 'Someone')->set('email', 'o@example.test')->set('role', 'OWNER')
        ->call('create')
        ->assertHasErrors('role');
});

it('refuses the staff screen to non-admins', function (Role $role) {
    $this->actingAs(staff($role));

    Livewire::test('pages::admin.staff')->assertForbidden();
})->with([Role::VET, Role::FRONT_DESK]);

it('deactivates and reactivates an account', function () {
    $this->actingAs(staff(Role::ADMIN));
    $vet = staff(Role::VET);

    Livewire::test('pages::admin.staff')->call('toggleActive', $vet->id);
    expect($vet->fresh()->active)->toBeFalse();

    Livewire::test('pages::admin.staff')->call('toggleActive', $vet->id);
    expect($vet->fresh()->active)->toBeTrue();
});

it('does not let an admin deactivate themselves', function () {
    $admin = staff(Role::ADMIN);
    $this->actingAs($admin);

    Livewire::test('pages::admin.staff')->call('toggleActive', $admin->id);

    expect($admin->fresh()->active)->toBeTrue();
});

it('resets a password and clears a lockout', function () {
    $this->actingAs(staff(Role::ADMIN));
    $vet = staff(Role::VET, ['locked_until' => now()->addMinutes(10), 'failed_login_count' => 3]);
    $oldHash = $vet->password;

    Livewire::test('pages::admin.staff')
        ->call('resetPassword', $vet->id)
        ->assertSet('notice', fn (?string $notice) => str_contains((string) $notice, $vet->name));

    $vet->refresh();
    expect($vet->password)->not->toBe($oldHash)
        ->and($vet->must_change_password)->toBeTrue()
        ->and($vet->isLocked())->toBeFalse();
});

it('unlocks a locked account', function () {
    $this->actingAs(staff(Role::ADMIN));
    $vet = staff(Role::VET, ['locked_until' => now()->addMinutes(10)]);

    Livewire::test('pages::admin.staff')->call('unlock', $vet->id);

    expect($vet->fresh()->isLocked())->toBeFalse();
});
