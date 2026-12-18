<?php

namespace App\Enums;

enum ReminderChannelPreference: string
{
    case SMS = 'SMS';
    case EMAIL = 'EMAIL';
    case BOTH = 'BOTH';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
