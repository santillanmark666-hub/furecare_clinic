<?php

use App\Enums\ConsentMethod;
use App\Enums\ConsentType;
use App\Enums\PetStatus;
use App\Enums\ReminderChannel;
use App\Enums\ReminderKind;
use App\Enums\ReminderStatus;
use App\Enums\Role;
use App\Mail\ReminderMail;
use App\Models\CareRecord;
use App\Models\Owner;
use App\Models\Pet;
use App\Models\Reminder;
use App\Models\VaccineProduct;
use App\Services\Care\RecordCare;
use App\Services\Owners\RecordConsents;
use App\Services\Reminders\DeliveryChecker;
use App\Services\Reminders\QuietHours;
use App\Services\Reminders\ReminderPlanner;
use App\Services\Reminders\ReminderSender;
use App\Services\Reminders\SmsBudget;
use App\Services\Sms\DeliveryStatus;
use App\Services\Sms\InboundSms;
use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsProvider;
use App\Services\Sms\SmsSendResult;
use App\Support\CurrentClinic;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    seedClinic();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 09:00', 'Asia/Manila'));
    $this->sms = new LogSmsProvider;
    app()->instance(SmsProvider::class, $this->sms);
    $this->actingAs(staff(Role::VET));

    $this->owner = Owner::query()->create(['full_name' => 'Maria Santos', 'mobile' => '+639001234567']);
    app(RecordConsents::class)($this->owner, [ConsentType::DATA_PROCESSING->value => true, ConsentType::REMINDERS->value => true], ConsentMethod::PAPER_FORM, now());
    $this->pet = Pet::query()->create(['owner_id' => $this->owner->id, 'name' => 'Bantay', 'species' => 'DOG']);
    $this->product = VaccineProduct::query()->create(['name' => 'Anti-rabies', 'kind' => 'VACCINE', 'default_interval_days' => 365]);
});

function dose(object $t, int $dueInDays, ?string $given = null): CareRecord
{
    return app(RecordCare::class)->record($t->pet, [
        'kind' => 'VACCINE', 'vaccine_product_id' => $t->product->id,
        'given_at' => $given ?? today()->subYear()->toDateString(),
        'next_due_date' => today()->addDays($dueInDays)->toDateString(),
    ]);
}

it('plans reminders 7 days, 1 day and on the due date, once each', function () {
    $care = dose($this, 7);
    $planner = app(ReminderPlanner::class);

    expect($planner->plan())->toBe(1)
        ->and($planner->plan())->toBe(0);
    expect(Reminder::query()->sole())
        ->kind->toBe(ReminderKind::CARE_DUE)
        ->offset_days->toBe(7)
        ->related_id->toBe($care->id)
        ->channel->toBe(ReminderChannel::SMS);

    $this->travel(6)->days();
    expect($planner->plan())->toBe(1);
    $this->travel(1)->days();
    expect($planner->plan())->toBe(1);
    expect(Reminder::query()->pluck('offset_days')->sort()->values()->all())->toBe([0, 1, 7]);
});

it('plans missed dose follow-ups 3 and 14 days after the due date', function () {
    dose($this, -3);
    expect(app(ReminderPlanner::class)->plan())->toBe(1);
    expect(Reminder::query()->sole())->kind->toBe(ReminderKind::CARE_MISSED)->offset_days->toBe(-3);
});

it('does not remind for a dose replaced by a newer one', function () {
    dose($this, -3, today()->subYear()->toDateString());
    dose($this, 365, today()->toDateString());

    expect(app(ReminderPlanner::class)->plan())->toBe(0);
});

it('skips owners without reminder consent and inactive pets', function () {
    dose($this, 0);
    app(RecordConsents::class)($this->owner, [ConsentType::REMINDERS->value => false], ConsentMethod::VERBAL, now());
    expect(app(ReminderPlanner::class)->plan())->toBe(0);

    app(RecordConsents::class)($this->owner->refresh(), [ConsentType::REMINDERS->value => true], ConsentMethod::VERBAL, now());
    $this->pet->forceFill(['status' => PetStatus::DECEASED])->save();
    expect(app(ReminderPlanner::class)->plan())->toBe(0);
});

it('sends due reminders with a single-use reply link and logs no message text', function () {
    dose($this, 1);
    app(ReminderPlanner::class)->plan();
    $totals = app(ReminderSender::class)->sendDue();

    expect($totals['sent'])->toBe(1);
    $body = $this->sms->sent()[0]->body;
    expect($body)->toContain('Bantay')->toContain('Anti-rabies')->toContain('/r/');

    $reminder = Reminder::query()->sole();
    expect($reminder->status)->toBe(ReminderStatus::SENT)
        ->and($reminder->response_token_hash)->toHaveLength(64)
        ->and($reminder->token_expires_at->toDateString())->toBe(today()->addDays(15)->toDateString());

    expect(file_exists(storage_path('logs/laravel.log')) ? file_get_contents(storage_path('logs/laravel.log')) : '')->not->toContain($body);
});

it('cancels a reminder when the dose was recorded before sending', function () {
    dose($this, 1);
    app(ReminderPlanner::class)->plan();
    dose($this, 365, today()->toDateString());

    expect(Reminder::query()->sole()->status)->toBe(ReminderStatus::CANCELLED);
    expect(app(ReminderSender::class)->sendDue()['sent'])->toBe(0);
});

it('sends nothing during quiet hours', function () {
    dose($this, 0);
    app(ReminderPlanner::class)->plan();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 21:30', 'Asia/Manila'));

    expect(app(ReminderSender::class)->sendDue()['sent'])->toBe(0)
        ->and($this->sms->sent())->toBe([]);
});

it('knows quiet hours across midnight', function () {
    $settings = app(CurrentClinic::class)->settings();
    expect(QuietHours::inside(CarbonImmutable::parse('2026-12-17 22:00'), $settings))->toBeTrue()
        ->and(QuietHours::inside(CarbonImmutable::parse('2026-12-17 07:59'), $settings))->toBeTrue()
        ->and(QuietHours::inside(CarbonImmutable::parse('2026-12-17 08:00'), $settings))->toBeFalse()
        ->and(QuietHours::nextAllowed(CarbonImmutable::parse('2026-12-17 22:00'), $settings)->format('Y-m-d H:i'))->toBe('2026-12-18 08:00');
});

it('holds texts when the monthly budget is used up', function () {
    $settings = app(CurrentClinic::class)->settings();
    $settings->forceFill(['monthly_sms_budget' => 100])->save(); // ₱1.00 = one credit at 56 centavos
    app(CurrentClinic::class)->forget();

    Reminder::query()->create(['owner_id' => $this->owner->id, 'kind' => ReminderKind::CARE_DUE, 'related_id' => 'x', 'offset_days' => 99,
        'channel' => ReminderChannel::SMS, 'scheduled_for' => now(), 'status' => ReminderStatus::SENT, 'sent_at' => now(), 'credits' => 1]);

    expect(app(SmsBudget::class)->isWarning())->toBeFalse(); // 56%
    dose($this, 0);
    app(ReminderPlanner::class)->plan();
    $totals = app(ReminderSender::class)->sendDue();

    expect($totals['held'])->toBe(1)
        ->and(Reminder::query()->where('offset_days', 0)->sole())->status->toBe(ReminderStatus::QUEUED)->flagged->toBeTrue();
});

it('retries a failed text and falls back to email after three tries', function () {
    Mail::fake();
    $this->owner->forceFill(['email' => 'maria@example.test'])->save();
    $failing = new class implements SmsProvider
    {
        public function send(SmsMessage $message): SmsSendResult
        {
            return new SmsSendResult(false, error: 'network down');
        }

        public function status(string $id): DeliveryStatus
        {
            return DeliveryStatus::UNKNOWN;
        }

        public function supportsInbound(): bool
        {
            return false;
        }

        public function parseInbound(Request $request): ?InboundSms
        {
            return null;
        }
    };
    app()->instance(SmsProvider::class, $failing);

    dose($this, 0);
    app(ReminderPlanner::class)->plan();
    $sender = app(ReminderSender::class);
    $sender->sendDue();
    $sender->sendDue();
    Mail::assertNothingSent();
    $sender->sendDue();

    expect(Reminder::query()->sole())->status->toBe(ReminderStatus::FAILED)->attempts->toBe(3)->flagged->toBeTrue()->email_sent_at->not->toBeNull();
    Mail::assertSent(ReminderMail::class);
});

it('updates delivery status from the provider', function () {
    dose($this, 0);
    app(ReminderPlanner::class)->plan();
    app(ReminderSender::class)->sendDue();

    expect(app(DeliveryChecker::class)->check())->toBe(['checked' => 1, 'failed' => 0])
        ->and(Reminder::query()->sole()->provider_status)->toBe('sent');
});

it('runs from the command with a dry run that sends nothing', function () {
    dose($this, 0);
    $this->artisan('reminders:send --dry-run')->expectsOutputToContain('Nothing was sent')->assertSuccessful();
    expect($this->sms->sent())->toBe([]);

    $this->artisan('reminders:send')->expectsOutputToContain('Sent 1')->assertSuccessful();
});
