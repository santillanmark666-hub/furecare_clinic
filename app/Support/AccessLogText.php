<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\User;
use App\Services\Billing\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Turns access-log rows into plain words for the Access log page (the stored rows stay exactly as written).
 * Details are a small JSON object written by each action; known keys get a sentence, others a "Label: value"
 * line. Record ids (ULIDs) are never shown inside details: they mean nothing to a reader.
 */
final class AccessLogText
{
    /** Model class name => what staff call it. */
    private const RECORD_NAMES = [
        'ServiceType' => 'Service',
        'User' => 'Staff account',
        'Attachment' => 'File',
        'CareRecord' => 'Vaccine or care record',
        'InventoryItem' => 'Inventory item',
        'InventoryBatch' => 'Stock batch',
        'StockMovement' => 'Stock change',
        'ClinicSettings' => 'Clinic settings',
        'SmsSettings' => 'SMS settings',
        'VaccineProduct' => 'Vaccine product',
        'BookingRequest' => 'Booking request',
        'LabPanel' => 'Lab result',
        'DataRequest' => 'Data request',
        'DiscountApproval' => 'Discount approval',
    ];

    /** @var array<string, string> */
    private static array $names = [];

    public static function record(?string $type): string
    {
        if ($type === null || $type === '') {
            return '—';
        }
        $base = class_basename($type);

        return self::RECORD_NAMES[$base] ?? Str::headline($base);
    }

    public static function ip(?string $ip): string
    {
        return in_array($ip, ['::1', '127.0.0.1'], true) ? __('vet.access_log.this_computer') : (string) $ip;
    }

    /**
     * @param  array<string, mixed>|null  $details
     * @return list<string>
     */
    public static function details(?array $details): array
    {
        if (! $details) {
            return [];
        }
        $d = $details;
        $lines = [];

        if (($d['change'] ?? null) === 'moved' && isset($d['from'], $d['to'])) {
            $lines[] = __('vet.access_log.moved', ['from' => self::when($d['from']), 'to' => self::when($d['to'])]);
            unset($d['change'], $d['from'], $d['to']);
        }
        if (array_key_exists('active', $d) && is_bool($d['active'])) {
            $lines[] = $d['active'] ? __('vet.access_log.switched_on') : __('vet.access_log.switched_off');
            unset($d['active']);
        }
        if (isset($d['notes']) && is_bool($d['notes'])) {
            $lines[] = $d['notes'] ? __('vet.access_log.notes_yes') : __('vet.access_log.notes_no');
            unset($d['notes']);
        }

        foreach ($d as $key => $value) {
            $text = self::value((string) $key, $value);
            if ($text !== null && $text !== '') {
                $lines[] = __('vet.access_log.labels.'.$key) !== 'vet.access_log.labels.'.$key
                    ? __('vet.access_log.labels.'.$key).': '.$text
                    : Str::of((string) $key)->replace('_', ' ')->ucfirst().': '.$text;
            }
        }

        return $lines;
    }

    private static function value(string $key, mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? __('vet.common.yes') : __('vet.common.no');
        }
        if (is_array($value)) {
            $parts = array_filter(array_map(fn ($v) => is_scalar($v) ? self::value($key, $v) : null, $value));

            return $parts === [] ? null : implode(', ', $parts);
        }
        $value = (string) $value;

        if (preg_match('/^[0-9a-hjkmnp-tv-z]{26}$/i', $value)) {
            // A record id: name it when it is a person or branch, otherwise leave it out.
            return match (true) {
                str_ends_with($key, 'vet_id') || $key === 'by' || $key === 'user_id' => self::name(User::class, $value),
                str_contains($key, 'branch') => self::name(Branch::class, $value),
                default => null,
            };
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2})/', $value)) {
            return self::when($value);
        }
        if ($key === 'amount' && is_numeric($value)) {
            return Money::format((int) $value);
        }

        return Str::of($value)->replace('_', ' ')->lower()->ucfirst()->toString();
    }

    private static function when(mixed $value): string
    {
        try {
            $at = CarbonImmutable::parse((string) $value);

            return strlen((string) $value) <= 10 ? $at->format('D j M Y') : $at->format('D j M, g:i A');
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    /**
     * The name of a staff member or branch, or an empty string when it no longer exists (the line is then left out).
     *
     * @param  class-string<Model>  $model
     */
    private static function name(string $model, string $id): string
    {
        return self::$names[$model.$id] ??= (string) ($model::query()->whereKey($id)->value('name') ?? '');
    }
}
