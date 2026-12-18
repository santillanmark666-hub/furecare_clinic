<?php

namespace App\Enums;

enum ConsentType: string
{
    case DATA_PROCESSING = 'DATA_PROCESSING';
    case REMINDERS = 'REMINDERS';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
