<?php

namespace App\Services\Sms;

/** Provider-neutral delivery states that providers map their own statuses onto. */
enum DeliveryStatus: string
{
    case QUEUED = 'QUEUED';
    case PENDING = 'PENDING';
    case SENT = 'SENT';
    case FAILED = 'FAILED';
    case REFUNDED = 'REFUNDED';
    case UNKNOWN = 'UNKNOWN';
}
