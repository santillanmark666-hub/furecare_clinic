<?php

use App\Enums\ReminderResponse;
use App\Services\Sms\DeliveryStatus;
use App\Services\Sms\InboundSms;
use App\Services\Sms\LogSmsProvider;
use App\Services\Sms\SmsMessage;
use App\Services\Sms\SmsProvider;

it('uses the log provider in development and tests', function () {
    expect(app(SmsProvider::class))->toBeInstanceOf(LogSmsProvider::class);
});

it('accepts a message without sending it anywhere', function () {
    /** @var LogSmsProvider $sms */
    $sms = app(SmsProvider::class);

    $result = $sms->send(new SmsMessage('+639170000001', 'FURCARE: Hi Test, Bantay is due for a vaccine on 24 Dec.', 'FURCARE'));

    expect($result->accepted)->toBeTrue()
        ->and($result->credits)->toBe(1)
        ->and($sms->sent())->toHaveCount(1)
        ->and($sms->status((string) $result->providerMessageId))->toBe(DeliveryStatus::SENT);
});

it('counts credits by message length', function (int $length, int $credits) {
    expect((new SmsMessage('+639170000001', str_repeat('a', $length)))->credits())->toBe($credits);
})->with([[160, 1], [161, 2], [306, 2], [307, 3]]);

it('maps owner replies onto reminder responses for two-way providers', function (string $body, ?ReminderResponse $expected) {
    expect((new InboundSms('+639170000001', $body))->response())->toBe($expected);
})->with([
    ['YES', ReminderResponse::CONFIRMED],
    ['yes po', ReminderResponse::CONFIRMED],
    ['RESCHED', ReminderResponse::RESCHEDULE_REQUESTED],
    ['STOP', ReminderResponse::OPTED_OUT],
    ['hello', null],
]);

it('refuses to run in production', function () {
    app()->detectEnvironment(fn () => 'production');

    try {
        expect(fn () => (new LogSmsProvider)->send(new SmsMessage('+639170000001', 'x')))->toThrow(RuntimeException::class);
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});
