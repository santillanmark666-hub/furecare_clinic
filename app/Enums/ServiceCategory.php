<?php

namespace App\Enums;

enum ServiceCategory: string
{
    case CONSULT = 'CONSULT';
    case VACCINE = 'VACCINE';
    case DEWORMING = 'DEWORMING';
    case PARASITE = 'PARASITE';
    case SURGERY = 'SURGERY';
    case LAB = 'LAB';
    case GROOMING = 'GROOMING';
    case BOARDING = 'BOARDING';
    case OTHER = 'OTHER';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
