<?php

namespace App\Support;

/**
 * Philippine mobile numbers. Stored in E.164 form (+639XXXXXXXXX) so search and
 * SMS sending see one format whatever staff type (0917…, 917…, +63 917…).
 */
final class PhoneNumber
{
    /** Returns +639XXXXXXXXX, or null when the input is not a Philippine mobile number. */
    public static function normalize(?string $input): ?string
    {
        if ($input === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $input) ?? '';

        $national = match (true) {
            strlen($digits) === 12 && str_starts_with($digits, '639') => substr($digits, 2),
            strlen($digits) === 11 && str_starts_with($digits, '09') => substr($digits, 1),
            strlen($digits) === 10 && str_starts_with($digits, '9') => $digits,
            default => null,
        };

        return $national === null ? null : '+63'.$national;
    }

    public static function isValid(?string $input): bool
    {
        return self::normalize($input) !== null;
    }

    /** +639170000000 → +63 917 000 0000 (anything else is returned unchanged). */
    public static function display(?string $e164): string
    {
        if ($e164 === null || $e164 === '') {
            return '';
        }

        return preg_match('/^\+63(\d{3})(\d{3})(\d{4})$/', $e164, $m) === 1
            ? "+63 {$m[1]} {$m[2]} {$m[3]}"
            : $e164;
    }

    /** Digits a search term would match in the stored E.164 number, or null if it is not number-like. */
    public static function searchDigits(string $term): ?string
    {
        $digits = preg_replace('/\D+/', '', $term) ?? '';
        if (strlen($digits) < 4 || preg_match('/[a-z]/i', $term) === 1) {
            return null;
        }

        // 0917… is stored as +63917…, so drop a leading 0 or 63.
        if (str_starts_with($digits, '63')) {
            return substr($digits, 2);
        }

        return ltrim($digits, '0');
    }
}
