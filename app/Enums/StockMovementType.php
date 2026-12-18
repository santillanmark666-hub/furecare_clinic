<?php

namespace App\Enums;

enum StockMovementType: string
{
    case RECEIVE = 'RECEIVE';
    case DISPENSE = 'DISPENSE';
    case ADJUST = 'ADJUST';
    case EXPIRED = 'EXPIRED';
    case TRANSFER_OUT = 'TRANSFER_OUT';
    case TRANSFER_IN = 'TRANSFER_IN';
    case IMPORT = 'IMPORT';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
