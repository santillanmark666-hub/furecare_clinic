<?php

namespace App\Services\Sms;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Development and test provider: nothing leaves the computer.
 * Messages go to storage/logs/sms.log (fake data only) and are kept in memory
 * so tests can assert on them. Refuses to run in production.
 */
class LogSmsProvider implements SmsProvider
{
    /** @var list<array{id: string, message: SmsMessage}> */
    private array $sent = [];

    public function send(SmsMessage $message): SmsSendResult
    {
        if (app()->isProduction()) {
            throw new RuntimeException('LogSmsProvider must not be used in production. Set SMS_PROVIDER=semaphore.');
        }

        $id = 'log-'.Str::lower((string) Str::ulid());
        $this->sent[] = ['id' => $id, 'message' => $message];

        Log::channel('sms')->info('SMS (not sent)', [
            'id' => $id,
            'to' => $message->to,
            'sender' => $message->senderName,
            'body' => $message->body,
            'credits' => $message->credits(),
        ]);

        return new SmsSendResult(true, $id, 'Queued', $message->credits());
    }

    public function status(string $providerMessageId): DeliveryStatus
    {
        foreach ($this->sent as $entry) {
            if ($entry['id'] === $providerMessageId) {
                return DeliveryStatus::SENT;
            }
        }

        return DeliveryStatus::UNKNOWN;
    }

    public function supportsInbound(): bool
    {
        return true;
    }

    public function parseInbound(Request $request): ?InboundSms
    {
        $from = $request->input('from');
        $body = $request->input('message');

        return is_string($from) && is_string($body)
            ? new InboundSms($from, $body, $request->string('reply_to')->toString() ?: null)
            : null;
    }

    /** @return list<SmsMessage> */
    public function sent(): array
    {
        return array_map(fn (array $entry) => $entry['message'], $this->sent);
    }
}
