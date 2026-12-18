<?php

namespace App\Enums;

enum InventoryCategory: string
{
    case DRUG = 'DRUG';
    case VACCINE = 'VACCINE';
    case FOOD = 'FOOD';
    case SUPPLY = 'SUPPLY';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
