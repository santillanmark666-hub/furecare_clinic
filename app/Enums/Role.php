<?php

namespace App\Enums;

enum Role: string
{
    case ADMIN = 'ADMIN';
    case VET = 'VET';
    case FRONT_DESK = 'FRONT_DESK';
    case OWNER = 'OWNER';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
