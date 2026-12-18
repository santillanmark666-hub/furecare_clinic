<?php

namespace App\Enums;

enum ReminderKind: string
{
    case CARE_DUE = 'CARE_DUE';
    case CARE_MISSED = 'CARE_MISSED';
    case APPOINTMENT = 'APPOINTMENT';
    case BOOKING_CONFIRMATION = 'BOOKING_CONFIRMATION';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
