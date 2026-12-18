<?php

namespace App\Enums;

enum ImportMode: string
{
    case DRY_RUN = 'DRY_RUN';
    case LIVE = 'LIVE';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
