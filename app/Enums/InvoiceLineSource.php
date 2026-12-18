<?php

namespace App\Enums;

enum InvoiceLineSource: string
{
    case SERVICE = 'SERVICE';
    case ITEM = 'ITEM';
    case MANUAL = 'MANUAL';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
