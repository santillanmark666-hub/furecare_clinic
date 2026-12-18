<?php

namespace App\Services\Sms;

final readonly class SmsSendResult
{
    public function __construct(
        public bool $accepted,
        public ?string $providerMessageId = null,
        public ?string $providerStatus = null,
        public int $credits = 0,
        public ?string $error = null,
    ) {}
}
