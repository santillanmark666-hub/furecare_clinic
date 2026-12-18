<?php

namespace App\Enums;

enum CareKind: string
{
    case VACCINE = 'VACCINE';
    case DEWORMING = 'DEWORMING';
    case FLEA_TICK = 'FLEA_TICK';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
