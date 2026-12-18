<?php

namespace App\Enums;

enum InvoiceStatus: string
{
    case DRAFT = 'DRAFT';
    case UNPAID = 'UNPAID';
    case PARTLY_PAID = 'PARTLY_PAID';
    case PAID = 'PAID';
    case VOID = 'VOID';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
