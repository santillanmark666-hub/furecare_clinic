<?php

namespace App\Services\Billing;

/** Money is stored as whole centavos (integers) everywhere (SPEC 5). */
final class Money
{
    public static function format(int $centavos): string
    {
        return ($centavos < 0 ? '-' : '').'₱'.number_format(abs($centavos) / 100, 2);
    }

    /** "1,234.50" or "1234.5" → 123450. */
    public static function parse(string|int|float|null $pesos): int
    {
        $clean = str_replace([',', '₱', ' '], '', (string) $pesos);

        return $clean === '' ? 0 : (int) round(((float) $clean) * 100);
    }

    /** Quantity × unit price, rounded to the centavo. */
    public static function times(string $quantity, int $unitPrice): int
    {
        return (int) round(((float) $quantity) * $unitPrice);
    }
}
