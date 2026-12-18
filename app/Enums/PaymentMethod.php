<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case CASH = 'CASH';
    case CARD = 'CARD';
    case GCASH = 'GCASH';
    case MAYA = 'MAYA';
    case BANK_TRANSFER = 'BANK_TRANSFER';
    case OTHER = 'OTHER';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
