<?php

namespace App\Enums;

enum BookingRequestStatus: string
{
    case NEW = 'NEW';
    case CONFIRMED = 'CONFIRMED';
    case DECLINED = 'DECLINED';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
