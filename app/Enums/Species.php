<?php

namespace App\Enums;

enum Species: string
{
    case DOG = 'DOG';
    case CAT = 'CAT';
    case BIRD = 'BIRD';
    case RABBIT = 'RABBIT';
    case OTHER = 'OTHER';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
