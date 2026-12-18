<?php

namespace App\Services\Import;

use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;

/** Converts one source value to ours: dates, money, yes/no, numbers and code lists (SPEC 6.9). */
final class Transformer
{
    /**
     * @param  array{dates?: string, money?: string}  $options
     * @param  array<string, array<string, string>>  $codes  per field type: lowercase source value => our value
     */
    public function __construct(private readonly array $options = [], private readonly array $codes = []) {}

    public function convert(string $type, ?string $raw, string $field): mixed
    {
        $raw = $raw === null ? null : trim($raw);
        if ($raw === null || $raw === '') {
            return null;
        }

        return match ($type) {
            'text' => mb_substr($raw, 0, 1000),
            'email' => filter_var($raw, FILTER_VALIDATE_EMAIL) ? mb_strtolower($raw) : null,
            'phone' => PhoneNumber::normalize($raw),
            'date' => $this->date($raw, $field),
            'money' => $this->money($raw, $field),
            'decimal' => $this->decimal($raw, $field),
            'bool' => $this->bool($raw),
            default => $this->code($type, $raw),
        };
    }

    public function date(string $raw, string $field = 'date'): string
    {
        $format = $this->options['dates'] ?? 'auto';
        try {
            $date = $format === 'auto'
                ? (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw) ? CarbonImmutable::parse($raw) : CarbonImmutable::parse(str_replace('/', '-', $raw)))
                : CarbonImmutable::createFromFormat('!'.$format, $raw);
            $problems = \DateTimeImmutable::getLastErrors();
            if ($format !== 'auto' && $problems !== false && ($problems['warning_count'] > 0 || $problems['error_count'] > 0)) {
                throw new RowError("The {$field} is not a real date.");
            }
        } catch (\Throwable) {
            throw new RowError("The {$field} is not a date this file's format can read.");
        }
        if ($date->year < 1950 || $date->year > 2100) {
            throw new RowError("The {$field} is not a believable date.");
        }

        return $date->toDateString();
    }

    public function money(string $raw, string $field = 'amount'): int
    {
        $clean = preg_replace('/[^0-9.\-,]/', '', $raw) ?? '';
        $clean = str_replace(',', '', $clean);
        if ($clean === '' || ! is_numeric($clean)) {
            throw new RowError("The {$field} is not an amount.");
        }

        return ($this->options['money'] ?? 'pesos') === 'centavos' ? (int) round((float) $clean) : (int) round(((float) $clean) * 100);
    }

    public function decimal(string $raw, string $field = 'number'): string
    {
        $clean = str_replace(',', '', preg_replace('/[^0-9.,\-]/', '', $raw) ?? '');
        if (! is_numeric($clean)) {
            throw new RowError("The {$field} is not a number.");
        }

        return (string) $clean;
    }

    public function bool(string $raw): bool
    {
        return in_array(mb_strtolower($raw), ['1', 'y', 'yes', 'true', 't', 'x', 'oo', 'given', 'neutered', 'spayed', 'castrated'], true);
    }

    private function code(string $type, string $raw): string
    {
        $key = mb_strtolower($raw);
        if (isset($this->codes[$type][$key])) {
            return $this->codes[$type][$key];
        }

        return self::defaultCode($type, $key);
    }

    /** Sensible guesses for common source words; the admin can override each on the mapping screen. */
    public static function defaultCode(string $type, string $key): string
    {
        $flat = preg_replace('/[^a-z0-9]/', '', $key) ?? $key;
        $has = fn (string ...$needles) => array_reduce($needles, fn ($c, $n) => $c || str_contains($key, $n) || str_contains($flat, preg_replace('/[^a-z0-9]/', '', $n) ?? $n), false);

        return match ($type) {
            'species' => match (true) {
                $has('dog', 'canine', 'aso', 'puppy') => 'DOG',
                $has('cat', 'feline', 'pusa', 'kitten') => 'CAT',
                $has('bird', 'avian', 'parrot') => 'BIRD',
                $has('rabbit', 'bunny') => 'RABBIT',
                default => 'OTHER',
            },
            'sex' => match (true) {
                $key === 'm', $has('male') && ! $has('female'), $has('boy') => 'MALE',
                $key === 'f', $has('female'), $has('girl') => 'FEMALE',
                default => 'UNKNOWN',
            },
            'pet_status' => match (true) {
                $has('dead', 'deceas', 'passed', 'died') => 'DECEASED',
                $has('transfer', 'moved', 'left') => 'TRANSFERRED',
                default => 'ACTIVE',
            },
            'care_kind' => match (true) {
                $has('worm') => 'DEWORMING',
                $has('flea', 'tick') => 'FLEA_TICK',
                default => 'VACCINE',
            },
            'attachment_type' => match (true) {
                $has('lab') => 'LAB_REPORT',
                $has('x-ray', 'xray', 'radio') => 'XRAY',
                $has('ultra', 'utz', 'sono') => 'ULTRASOUND',
                $has('photo', 'image', 'picture') => 'PHOTO',
                $has('consent') => 'CONSENT_FORM',
                default => 'OTHER',
            },
            'payment_method' => match (true) {
                $has('gcash') => 'GCASH',
                $has('maya') => 'MAYA',
                $has('card', 'credit', 'debit') => 'CARD',
                $has('bank', 'transfer', 'deposit') => 'BANK_TRANSFER',
                $has('cash') => 'CASH',
                default => 'OTHER',
            },
            'invoice_status' => match (true) {
                $has('void', 'cancel') => 'VOID',
                $has('partial') => 'PARTLY_PAID',
                $has('paid') && ! $has('unpaid') => 'PAID',
                default => 'UNPAID',
            },
            default => $key,
        };
    }
}
