<?php

namespace App\Enums;

enum ImportStatus: string
{
    case QUEUED = 'QUEUED';
    case RUNNING = 'RUNNING';
    case DONE = 'DONE';
    case FAILED = 'FAILED';
    case ROLLED_BACK = 'ROLLED_BACK';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
