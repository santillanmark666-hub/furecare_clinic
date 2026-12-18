<?php

namespace App\Enums;

enum ConsentMethod: string
{
    case PAPER_FORM = 'PAPER_FORM';
    case VERBAL = 'VERBAL';
    case ONLINE = 'ONLINE';
    case IMPORTED = 'IMPORTED';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
