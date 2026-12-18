<?php

namespace App\Services\Labs;

use App\Enums\AbnormalFlag;

/** Abnormal flag for one result against the clinic's reference range (SPEC 6.3). */
final class LabFlags
{
    public static function flag(?string $value, int|float|string|null $low, int|float|string|null $high): ?AbnormalFlag
    {
        $number = self::number($value);
        if ($number === null || ($low === null && $high === null)) {
            return null;
        }

        return match (true) {
            $low !== null && $number < (float) $low => AbnormalFlag::LOW,
            $high !== null && $number > (float) $high => AbnormalFlag::HIGH,
            default => AbnormalFlag::NORMAL,
        };
    }

    /** "12.5", "12,5" and " 12.5 " are numbers; "trace", "1+" and "" are not. */
    public static function number(?string $value): ?float
    {
        $value = str_replace(',', '.', trim((string) $value));

        return is_numeric($value) ? (float) $value : null;
    }
}
