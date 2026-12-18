<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Semaphore (semaphore.co) API v4, built from its documentation (December 2026):
 * - POST {api}/messages with apikey, number, message, sendername; 120 calls/minute.
 *   The response is a JSON array with one object per message (message_id, status, …).
 * - GET {api}/messages/{id}?apikey=… returns the same object for one message.
 * - Statuses: queued, pending, sent, failed (waiting for refund), refunded.
 * - Messages starting with "TEST" are silently dropped by Semaphore.
 * - No inbound SMS or webhooks, so replies come through the reply page (SPEC 6.4).
 *
 * The API key stays on the server (encrypted in clinic settings or SEMAPHORE_API_KEY)
 * and is never logged; error texts stored on reminders never include it.
 */
final class SemaphoreSmsProvider implements SmsProvider
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $apiUrl,
        private readonly ?string $defaultSender = null,
    ) {}

    public function send(SmsMessage $message): SmsSendResult
    {
        if ($this->apiKey === '') {
            return new SmsSendResult(false, error: 'No Semaphore API key is set.');
        }
        if (preg_match('/^\s*test/i', $message->body)) {
            // Semaphore would accept and silently drop it; fail loudly instead.
            return new SmsSendResult(false, error: 'Messages starting with "TEST" are dropped by Semaphore.');
        }

        $params = array_filter([
            'apikey' => $this->apiKey,
            'number' => $message->to,
            'message' => $message->body,
            'sendername' => $message->senderName ?: $this->defaultSender,
        ], fn ($v) => $v !== null && $v !== '');

        try {
            $response = $this->client()->asForm()->post($this->apiUrl.'/messages', $params);
        } catch (Throwable $e) {
            return new SmsSendResult(false, error: $this->describe($e));
        }

        if (! $response->successful()) {
            return new SmsSendResult(false, error: 'Semaphore HTTP '.$response->status().': '.$this->safeBody($response->body()));
        }

        $first = $this->firstMessage($response->json());
        if ($first === null || ! isset($first['message_id'])) {
            return new SmsSendResult(false, error: 'Semaphore did not return a message id: '.$this->safeBody($response->body()));
        }

        $status = $this->mapStatus((string) ($first['status'] ?? ''));

        return new SmsSendResult(
            accepted: ! in_array($status, [DeliveryStatus::FAILED, DeliveryStatus::REFUNDED], true),
            providerMessageId: (string) $first['message_id'],
            providerStatus: (string) ($first['status'] ?? $status->value),
            credits: $message->credits(),
        );
    }

    public function status(string $providerMessageId): DeliveryStatus
    {
        try {
            $response = $this->client()->get($this->apiUrl.'/messages/'.rawurlencode($providerMessageId), ['apikey' => $this->apiKey]);
        } catch (Throwable) {
            return DeliveryStatus::UNKNOWN;
        }

        $first = $response->successful() ? $this->firstMessage($response->json()) : null;

        return $first ? $this->mapStatus((string) ($first['status'] ?? '')) : DeliveryStatus::UNKNOWN;
    }

    public function supportsInbound(): bool
    {
        return false;
    }

    public function parseInbound(Request $request): ?InboundSms
    {
        return null;
    }

    public function mapStatus(string $status): DeliveryStatus
    {
        return match (strtolower(trim($status))) {
            'queued' => DeliveryStatus::QUEUED,
            'pending' => DeliveryStatus::PENDING,
            'sent', 'success' => DeliveryStatus::SENT,
            'failed' => DeliveryStatus::FAILED,
            'refunded' => DeliveryStatus::REFUNDED,
            default => DeliveryStatus::UNKNOWN,
        };
    }

    /** Retries with backoff on connection errors, 429 and 5xx (SPEC 6.4). */
    private function client(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout(15)
            ->connectTimeout(5)
            ->retry([500, 2000, 5000], when: function (Throwable $e): bool {
                if ($e instanceof ConnectionException) {
                    return true;
                }

                return $e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError());
            }, throw: false);
    }

    /** @return array<string, mixed>|null */
    private function firstMessage(mixed $json): ?array
    {
        if (is_array($json) && array_is_list($json)) {
            $json = $json[0] ?? null;
        }

        return is_array($json) ? $json : null;
    }

    private function describe(Throwable $e): string
    {
        return class_basename($e).': '.$this->safeBody($e->getMessage());
    }

    /** Error text for the reminder row: short, and never containing the API key. */
    private function safeBody(string $text): string
    {
        $text = $this->apiKey !== '' ? str_replace($this->apiKey, '***', $text) : $text;

        return mb_substr(preg_replace('/\s+/', ' ', $text) ?? '', 0, 300);
    }

    public static function fromConfig(?string $settingsKey, ?string $sender): self
    {
        $key = $settingsKey ?: (string) config('vet.sms.semaphore.api_key', '');
        if ($key === '' && app()->isProduction()) {
            throw new RuntimeException('Set the Semaphore API key in Settings → SMS and reminders.');
        }

        return new self($key, rtrim((string) config('vet.sms.semaphore.api_url'), '/'), $sender);
    }
}
