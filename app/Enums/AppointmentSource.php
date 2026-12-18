<?php

namespace App\Enums;

enum AppointmentSource: string
{
    case PHONE = 'PHONE';
    case WALK_IN = 'WALK_IN';
    case ONLINE = 'ONLINE';
    case REMINDER_LINK = 'REMINDER_LINK';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
