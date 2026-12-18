<?php

namespace App\Services\Sms;

use App\Enums\ReminderResponse;

/** A reply received from an owner, for providers that support two-way SMS. */
final readonly class InboundSms
{
    public function __construct(
        public string $from,
        public string $body,
        public ?string $inReplyToMessageId = null,
    ) {}

    /** Maps replies such as YES or RESCHED onto the same statuses the reply page uses (SPEC 6.4). */
    public function response(): ?ReminderResponse
    {
        $word = strtoupper(trim(strtok(trim($this->body), " \n") ?: ''));

        return match ($word) {
            'YES', 'Y', 'OK', 'CONFIRM', 'OO' => ReminderResponse::CONFIRMED,
            'RESCHED', 'RESCHEDULE', 'MOVE' => ReminderResponse::RESCHEDULE_REQUESTED,
            'DONE' => ReminderResponse::DONE_ELSEWHERE,
            'STOP' => ReminderResponse::OPTED_OUT,
            default => null,
        };
    }
}
