<?php

use App\Enums\Role;
use App\Support\CurrentClinic;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

beforeEach(fn () => seedClinic());

it('ships the defaults from the spec', function () {
    $settings = app(CurrentClinic::class)->settings();

    expect($settings->vat_registered)->toBeFalse()
        ->and((float) $settings->vat_rate)->toBe(12.0)
        ->and($settings->session_timeout_minutes)->toBe(1440)
        ->and($settings->front_desk_can_view_attachments)->toBeTrue()
        ->and($settings->care_reminder_offsets_days)->toBe([7, 1, 0])
        ->and($settings->appointment_reminder_offsets_days)->toBe([1, 0])
        ->and($settings->missed_dose_follow_up_days)->toBe([3, 14])
        ->and($settings->reminder_send_time)->toBe('07:00')
        ->and($settings->quiet_hours_start)->toBe('20:00')
        ->and($settings->quiet_hours_end)->toBe('08:00');
});

it('lets an admin save settings, storing money in centavos', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::admin.clinic-settings')
        ->set('clinic_name', 'Renamed Demo Clinic')
        ->set('discount_threshold_pesos', '750.50')
        ->set('session_timeout_minutes', 30)
        ->set('vat_registered', true)
        ->call('save')
        ->assertHasNoErrors();

    $settings = app(CurrentClinic::class)->settings();
    expect($settings->clinic_name)->toBe('Renamed Demo Clinic')
        ->and($settings->discount_approval_threshold)->toBe(75050)
        ->and($settings->session_timeout_minutes)->toBe(30)
        ->and($settings->vat_registered)->toBeTrue();
});

it('validates the inactivity timeout', function () {
    $this->actingAs(staff(Role::ADMIN));

    Livewire::test('pages::admin.clinic-settings')
        ->set('session_timeout_minutes', 1)
        ->call('save')
        ->assertHasErrors('session_timeout_minutes');
});

it('refuses settings to non-admins', function (Role $role) {
    $this->actingAs(staff($role));

    Livewire::test('pages::admin.clinic-settings')->assertForbidden();
})->with([Role::VET, Role::FRONT_DESK]);

it('encrypts the SMS API key at rest and hides it from arrays', function () {
    $settings = app(CurrentClinic::class)->settings();
    $settings->forceFill(['sms_api_key' => 'fake-test-key-123'])->save();

    $raw = DB::table('clinic_settings')->where('id', $settings->id)->value('sms_api_key');

    expect($raw)->not->toContain('fake-test-key-123')
        ->and($settings->fresh()->sms_api_key)->toBe('fake-test-key-123')
        ->and($settings->fresh()->toArray())->not->toHaveKey('sms_api_key');
});
