<?php

use App\Enums\BookingRequestStatus;
use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\ReminderResponse;
use App\Enums\Role;
use App\Models\BookingRequest;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Reminder;
use App\Models\VaccineProduct;
use App\Services\Care\RecordCare;
use App\Services\Owners\RecordConsents;
use App\Services\Reminders\ReminderPlanner;
use App\Services\Reminders\ReminderSender;
use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\SmsProvider;
use Carbon\CarbonImmutable;

beforeEach(function () {
    seedClinic();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 09:00', 'Asia/Manila'));
    $this->sms = new LogSmsProvider;
    app()->instance(SmsProvider::class, $this->sms);
    $this->actingAs(staff(Role::VET));

    $this->owner = Owner::query()->create(['full_name' => 'Maria Santos', 'mobile' => '+639001234567', 'notes' => 'Private note']);
    app(RecordConsents::class)($this->owner, [ConsentType::DATA_PROCESSING->value => true, ConsentType::REMINDERS->value => true], ConsentMethod::PAPER_FORM, now());
    $pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $product = VaccineProduct::query()->create(['name' => 'Anti-rabies', 'kind' => 'VACCINE', 'default_interval_days' => 365]);
    app(RecordCare::class)->record($pet, ['kind' => 'VACCINE', 'vaccine_product_id' => $product->id,
        'given_at' => today()->subYear()->toDateString(), 'next_due_date' => today()->addDay()->toDateString()]);
    app(ReminderPlanner::class)->plan();
    app(ReminderSender::class)->sendDue();

    preg_match('#/r/([A-Za-z0-9]+)#', $this->sms->sent()[0]->body, $m);
    $this->token = $m[1];
    auth()->logout();
});

it('shows only the pet, item and date without login', function () {
    $this->get(route('reminders.reply', $this->token))
        ->assertOk()
        ->assertSee('Bantay')->assertSee('Anti-rabies')
        ->assertDontSee('Maria Santos')->assertDontSee('Private note')->assertDontSee('9001234567');
});

it('records a confirmation and the link then stops working', function () {
    $this->post(route('reminders.respond', $this->token), ['answer' => 'CONFIRMED'])->assertRedirect();

    expect(Reminder::query()->sole())->response_status->toBe(ReminderResponse::CONFIRMED)->response_token_hash->toBeNull();
    $this->flushSession()->get(route('reminders.reply', $this->token))->assertSee(__('reminders.reply.invalid'));
});

it('creates a booking request when the owner picks another time', function () {
    $this->post(route('reminders.respond', $this->token), ['answer' => 'RESCHEDULE_REQUESTED', 'slot' => '2026-12-21 10:00'])->assertRedirect();

    expect(BookingRequest::query()->sole())
        ->status->toBe(BookingRequestStatus::NEW)
        ->preferred_time->toBe('10:00')
        ->reminder_id->toBe(Reminder::query()->sole()->id);
});

it('turns off reminder consent when the owner stops reminders', function () {
    $this->post(route('reminders.respond', $this->token), ['answer' => 'OPTED_OUT']);

    expect($this->owner->refresh()->canReceiveReminders())->toBeFalse();
});

it('rejects unknown and expired tokens', function () {
    $this->get(route('reminders.reply', str_repeat('a', 24)))->assertSee(__('reminders.reply.invalid'));

    $this->travel(20)->days();
    $this->get(route('reminders.reply', $this->token))->assertSee(__('reminders.reply.invalid'));
    $this->post(route('reminders.respond', $this->token), ['answer' => 'CONFIRMED']);
    expect(Reminder::query()->sole()->response_status)->toBe(ReminderResponse::NONE);
});

it('lets front desk mark a call result on the board', function () {
    $this->actingAs(staff(Role::FRONT_DESK));
    $reminder = Reminder::query()->sole();

    Livewire\Livewire::test('pages::reminders.board')->set('tab', 'no_response')
        ->assertSee('Maria Santos')
        ->call('mark', $reminder->id, 'CALLED_CONFIRMED')
        ->assertHasNoErrors();

    expect($reminder->refresh()->response_status)->toBe(ReminderResponse::CALLED_CONFIRMED);
});
