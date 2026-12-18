<?php

use App\Enums\AccessAction;
use App\Enums\Role;
use App\Models\AccessLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Features;
use Livewire\Livewire;

beforeEach(fn () => seedClinic());

function attemptLogin(string $email, string $password): TestResponse
{
    return test()->post(route('login.store'), ['email' => $email, 'password' => $password]);
}

it('signs staff in and logs LOGIN', function () {
    $vet = staff(Role::VET);

    attemptLogin($vet->email, 'password')->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticatedAs($vet);
    expect($vet->fresh()->last_login_at)->not->toBeNull();
    expect(AccessLog::query()->where('action', AccessAction::LOGIN)->where('user_id', $vet->id)->exists())->toBeTrue();
});

it('logs a failed sign-in as LOGIN_FAILED', function () {
    $vet = staff(Role::VET);

    attemptLogin($vet->email, 'wrong-password')->assertSessionHasErrors('email');

    $row = AccessLog::query()->where('action', AccessAction::LOGIN_FAILED)->first();
    expect($row)->not->toBeNull()
        ->and($row->entity_id)->toBe($vet->id)
        ->and($row->details)->toMatchArray(['reason' => 'wrong_password']);
});

it('locks an account for 15 minutes after 5 wrong passwords', function () {
    $vet = staff(Role::VET);

    foreach (range(1, 5) as $i) {
        attemptLogin($vet->email, 'wrong-'.$i);
    }

    $vet->refresh();
    expect($vet->isLocked())->toBeTrue()
        ->and((int) round(now()->diffInMinutes($vet->locked_until)))->toBe(15);

    // Even the right password is refused while locked.
    Cache::flush(); // reset Fortify's per-minute login throttle
    attemptLogin($vet->email, 'password')->assertSessionHasErrors('email');
    $this->assertGuest();

    // After the lock expires the right password works again.
    $this->travel(16)->minutes();
    Cache::flush(); // reset Fortify's per-minute login throttle
    attemptLogin($vet->email, 'password');
    $this->assertAuthenticatedAs($vet);
    expect($vet->fresh()->failed_login_count)->toBe(0);
});

it('refuses deactivated accounts', function () {
    $vet = staff(Role::VET, ['active' => false]);

    attemptLogin($vet->email, 'password')->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('signs out an account deactivated while signed in', function () {
    $vet = staff(Role::VET);
    $this->actingAs($vet)->get(route('dashboard'))->assertOk();

    $vet->forceFill(['active' => false])->save();

    $this->get(route('dashboard'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('sends an admin without two-step login to set it up first', function () {
    $admin = staff(Role::ADMIN, [
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => null,
        'two_factor_confirmed_at' => null,
    ]);

    $this->actingAs($admin)->get(route('dashboard'))->assertRedirect(route('security.edit'));
    $this->actingAs($admin)->get(route('admin.staff'))->assertRedirect(route('security.edit'));
});

it('lets an admin with two-step login through', function () {
    $this->actingAs(staff(Role::ADMIN))->get(route('dashboard'))->assertOk();
});

it('does not let an admin turn two-step login off', function () {
    $admin = staff(Role::ADMIN);

    $this->actingAs($admin);
    Livewire::test('pages::settings.security')->call('disable')->assertForbidden();

    expect($admin->fresh()->two_factor_confirmed_at)->not->toBeNull();
})->skip(fn () => ! Features::canManageTwoFactorAuthentication(), '2FA disabled');

it('makes users with a temporary password choose a new one first', function () {
    $vet = staff(Role::VET, ['must_change_password' => true]);

    $this->actingAs($vet)->get(route('dashboard'))->assertRedirect(route('security.edit'));
});

it('signs staff out after the inactivity timeout', function () {
    $vet = staff(Role::VET);

    $this->actingAs($vet)
        ->withSession(['last_activity_at' => now()->subHours(25)->getTimestamp()])
        ->get(route('dashboard'))
        ->assertRedirect(route('login'));

    $this->assertGuest();
});

it('keeps staff signed in after a long break within 24 hours', function () {
    $this->actingAs(staff(Role::VET))
        ->withSession(['last_activity_at' => now()->subHours(8)->getTimestamp()])
        ->get(route('dashboard'))
        ->assertOk();
});

it('keeps active staff signed in within the timeout', function () {
    $vet = staff(Role::VET);

    $this->actingAs($vet)
        ->withSession(['last_activity_at' => now()->subMinutes(10)->getTimestamp()])
        ->get(route('dashboard'))
        ->assertOk();
});

it('logs LOGOUT', function () {
    $vet = staff(Role::VET);

    $this->actingAs($vet)->post(route('logout'));

    expect(AccessLog::query()->where('action', AccessAction::LOGOUT)->where('user_id', $vet->id)->exists())->toBeTrue();
});
