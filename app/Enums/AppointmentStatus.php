<?php

namespace App\Enums;

enum AppointmentStatus: string
{
    case REQUESTED = 'REQUESTED';
    case BOOKED = 'BOOKED';
    case CONFIRMED = 'CONFIRMED';
    case CHECKED_IN = 'CHECKED_IN';
    case IN_CONSULTATION = 'IN_CONSULTATION';
    case DONE = 'DONE';
    case NO_SHOW = 'NO_SHOW';
    case CANCELLED = 'CANCELLED';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
