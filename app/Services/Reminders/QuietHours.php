<?php

namespace App\Services\Reminders;

use App\Models\ClinicSettings;
use Carbon\CarbonImmutable;

/** No texts go out during quiet hours (SPEC 6.4); default 20:00–08:00 Asia/Manila. */
final class QuietHours
{
    public static function inside(CarbonImmutable $at, ClinicSettings $settings): bool
    {
        $start = self::minutes($settings->quiet_hours_start ?: '20:00');
        $end = self::minutes($settings->quiet_hours_end ?: '08:00');
        $now = $at->hour * 60 + $at->minute;

        if ($start === $end) {
            return false;
        }

        return $start < $end ? ($now >= $start && $now < $end) : ($now >= $start || $now < $end);
    }

    public static function nextAllowed(CarbonImmutable $at, ClinicSettings $settings): CarbonImmutable
    {
        if (! self::inside($at, $settings)) {
            return $at;
        }

        $end = $at->setTimeFromTimeString($settings->quiet_hours_end ?: '08:00');

        return $end->lessThanOrEqualTo($at) ? $end->addDay() : $end;
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time) + [0, 0]);

        return $h * 60 + $m;
    }
}
