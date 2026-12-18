<?php

use App\Services\Sms\DeliveryStatus;
use App\Services\Sms\SemaphoreSmsProvider;
use App\Services\Sms\SmsMessage;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Http::preventStrayRequests());

it('sends through the Semaphore messages endpoint', function () {
    Http::fake(['api.semaphore.co/api/v4/messages' => Http::response([[
        'message_id' => 1234567, 'recipient' => '639001234567', 'status' => 'Pending', 'network' => 'Globe',
    ]])]);

    $result = (new SemaphoreSmsProvider('secret-key', 'https://api.semaphore.co/api/v4', 'FURCARE'))
        ->send(new SmsMessage('+639001234567', 'Hello from the clinic'));

    expect($result->accepted)->toBeTrue()->and($result->providerMessageId)->toBe('1234567')->and($result->credits)->toBe(1);
    Http::assertSent(fn ($r) => $r->url() === 'https://api.semaphore.co/api/v4/messages'
        && $r['apikey'] === 'secret-key' && $r['number'] === '+639001234567' && $r['sendername'] === 'FURCARE');
});

it('reads a single message status', function () {
    Http::fake(['api.semaphore.co/api/v4/messages/77*' => Http::response([['message_id' => 77, 'status' => 'Failed']])]);

    expect((new SemaphoreSmsProvider('k', 'https://api.semaphore.co/api/v4'))->status('77'))->toBe(DeliveryStatus::FAILED);
});

it('maps every documented status', function (string $raw, DeliveryStatus $expected) {
    expect((new SemaphoreSmsProvider('k', 'https://x'))->mapStatus($raw))->toBe($expected);
})->with([
    ['Queued', DeliveryStatus::QUEUED], ['Pending', DeliveryStatus::PENDING], ['Sent', DeliveryStatus::SENT],
    ['Failed', DeliveryStatus::FAILED], ['Refunded', DeliveryStatus::REFUNDED], ['weird', DeliveryStatus::UNKNOWN],
]);

it('never puts the API key in the stored error', function () {
    Http::fake(['*' => Http::response('bad key secret-key', 401)]);

    $result = (new SemaphoreSmsProvider('secret-key', 'https://api.semaphore.co/api/v4'))->send(new SmsMessage('+639001234567', 'Hi'));

    expect($result->accepted)->toBeFalse()->and($result->error)->not->toContain('secret-key');
});

it('refuses messages Semaphore would silently drop', function () {
    Http::fake();
    $result = (new SemaphoreSmsProvider('k', 'https://x'))->send(new SmsMessage('+639001234567', 'Test message'));

    expect($result->accepted)->toBeFalse();
    Http::assertNothingSent();
});
