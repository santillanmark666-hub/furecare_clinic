<?php

namespace App\Enums;

enum ReminderChannel: string
{
    case SMS = 'SMS';
    case EMAIL = 'EMAIL';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
