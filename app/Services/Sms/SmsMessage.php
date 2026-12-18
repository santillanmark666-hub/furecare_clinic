<?php

namespace App\Services\Sms;

/** One outgoing text. $to must be in +63 format; $senderName is the clinic's approved sender name. */
final readonly class SmsMessage
{
    public function __construct(
        public string $to,
        public string $body,
        public ?string $senderName = null,
    ) {}

    /** Plain GSM text up to 160 characters costs one credit (SPEC 6.4). */
    public function credits(): int
    {
        $length = mb_strlen($this->body);

        return $length <= 160 ? 1 : (int) ceil($length / 153);
    }
}
