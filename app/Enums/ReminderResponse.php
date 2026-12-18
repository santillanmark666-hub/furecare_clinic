<?php

namespace App\Enums;

enum ReminderResponse: string
{
    case NONE = 'NONE';
    case CONFIRMED = 'CONFIRMED';
    case RESCHEDULE_REQUESTED = 'RESCHEDULE_REQUESTED';
    case DONE_ELSEWHERE = 'DONE_ELSEWHERE';
    case OPTED_OUT = 'OPTED_OUT';
    case CALLED_NO_ANSWER = 'CALLED_NO_ANSWER';
    case CALLED_CONFIRMED = 'CALLED_CONFIRMED';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
