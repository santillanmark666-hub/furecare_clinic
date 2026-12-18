<?php

namespace App\Enums;

enum SmsProviderName: string
{
    case SEMAPHORE = 'SEMAPHORE';
    case LOG = 'LOG';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
