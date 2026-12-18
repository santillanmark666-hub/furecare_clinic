<?php

namespace App\Enums;

enum VisitStatus: string
{
    case OPEN = 'OPEN';
    case SIGNED = 'SIGNED';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
