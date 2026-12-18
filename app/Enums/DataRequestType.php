<?php

namespace App\Enums;

enum DataRequestType: string
{
    case EXPORT = 'EXPORT';
    case CORRECTION = 'CORRECTION';
    case ANONYMISE = 'ANONYMISE';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
