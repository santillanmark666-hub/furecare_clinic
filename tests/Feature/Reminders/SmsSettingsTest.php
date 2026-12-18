<?php

use App\Enums\ReminderKind;
use App\Enums\Role;
use App\Models\AccessLog;
use App\Models\ClinicSettings;
use App\Models\VaccineProduct;
use App\Services\Reminders\ReminderTemplates;
use Livewire\Livewire;

beforeEach(function () {
    seedClinic();
    $this->actingAs(staff(Role::ADMIN));
});

it('saves SMS settings and keeps the API key out of the page', function () {
    Livewire::test('pages::admin.sms-settings')
        ->set('apiKey', 'demo-key-123')
        ->set('senderName', 'FURCARE')
        ->set('careOffsets', '14, 7, 0')
        ->set('budget', '500')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('apiKey', '')
        ->assertSet('hasKey', true)
        ->assertDontSee('demo-key-123');

    $settings = ClinicSettings::query()->sole();
    expect($settings->sms_api_key)->toBe('demo-key-123')
        ->and($settings->getRawOriginal('sms_api_key'))->not->toContain('demo-key-123')
        ->and($settings->care_reminder_offsets_days)->toBe([14, 7, 0])
        ->and($settings->monthly_sms_budget)->toBe(50000);
    expect(AccessLog::query()->latest('id')->first()->details)->not->toContain('demo-key-123');
});

it('rejects bad offset lists', function () {
    Livewire::test('pages::admin.sms-settings')->set('careOffsets', 'seven')->call('save')->assertHasErrors('careOffsets');
});

it('counts template length with sample values', function () {
    foreach (ReminderTemplates::defaults() as $template) {
        expect(ReminderTemplates::sampleLength($template))->toBeLessThanOrEqual(160);
    }
});

it('is for admins only', function () {
    $this->actingAs(staff(Role::FRONT_DESK));
    $this->get(route('admin.sms'))->assertForbidden();
    $this->get(route('admin.vaccines'))->assertForbidden();
});

it('adds a vaccine product with its interval', function () {
    Livewire::test('pages::admin.vaccines')
        ->call('edit')
        ->set('name', 'Leptospirosis')
        ->set('species', 'DOG')
        ->set('interval', '365')
        ->call('save')
        ->assertHasNoErrors();

    expect(VaccineProduct::query()->where('name', 'Leptospirosis')->sole()->default_interval_days)->toBe(365);
});

it('shows what the owner receives, warns about emoji, and can put the suggested wording back', function () {
    $this->actingAs(staff(Role::ADMIN));
    $kind = ReminderKind::APPOINTMENT->value;

    Livewire::test('pages::admin.sms-settings')
        ->assertSee('Hi Kristine! See you and Bantay on Mon 21 Dec, 10:30 AM.')
        ->set("templates.$kind", 'Hi {owner} 🐶 see you {date}')
        ->assertSee(__('reminders.settings.special_chars'))
        ->assertSee(__('reminders.settings.use_suggested'))
        ->call('useSuggested', $kind)
        ->assertSet("templates.$kind", ReminderTemplates::defaults()[$kind])
        ->assertDontSee(__('reminders.settings.special_chars'));
});

it('keeps every suggested message in one plain text credit', function () {
    foreach (ReminderTemplates::defaults() as $template) {
        expect(ReminderTemplates::sampleLength($template))->toBeLessThanOrEqual(160)
            ->and(ReminderTemplates::hasSpecialCharacters($template))->toBeFalse();
    }
});
