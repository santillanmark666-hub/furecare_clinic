<?php

namespace App\Enums;

enum PetStatus: string
{
    case ACTIVE = 'ACTIVE';
    case DECEASED = 'DECEASED';
    case TRANSFERRED = 'TRANSFERRED';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
