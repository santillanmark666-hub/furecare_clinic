<?php

namespace App\Services\Sms;

use Illuminate\Http\Request;

/**
 * SMS gateway. LogSmsProvider in development and tests; SemaphoreSmsProvider
 * (Milestone 4) in production. Callers must check reminder consent before send().
 */
interface SmsProvider
{
    public function send(SmsMessage $message): SmsSendResult;

    /** Looks up one message's delivery status by the provider's message id. */
    public function status(string $providerMessageId): DeliveryStatus;

    /** Whether the gateway can forward owners' replies to the app (Semaphore cannot). */
    public function supportsInbound(): bool;

    /** Parses an inbound webhook request into a reply, or null if it is not one. */
    public function parseInbound(Request $request): ?InboundSms;
}
