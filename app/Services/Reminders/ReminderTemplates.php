<?php

namespace App\Services\Reminders;

use App\Enums\ReminderKind;
use App\Models\ClinicSettings;

/**
 * Reminder message templates with placeholders (SPEC 6.4). Each SMS should stay within
 * 160 characters (one credit); the settings page shows the length with sample values.
 */
final class ReminderTemplates
{
    public const PLACEHOLDERS = ['{clinic}', '{owner}', '{pet}', '{item}', '{date}', '{time}', '{link}', '{phone}'];

    /** Sample values close to the longest real ones, for the character count. */
    public const SAMPLE = [
        '{clinic}' => 'FurCare', '{owner}' => 'Kristine', '{pet}' => 'Bantay', '{item}' => 'Anti-rabies',
        '{date}' => 'Mon 21 Dec', '{time}' => '10:30 AM', '{link}' => 'https://example.ph/r/AbCdEfGhIjKlMnOpQrStUvWx', '{phone}' => '0917 123 4567',
    ];

    /** @return array<string, string> keyed by ReminderKind value */
    public static function defaults(): array
    {
        return [
            // Warm and short: plain letters only (an emoji or curly quote makes a text cost up to 3 credits),
            // and within 160 characters with the long sample values, link included.
            ReminderKind::CARE_DUE->value => 'Hi {owner}! {pet} is due for {item} on {date}. Confirm or move it: {link} or call {phone}. -{clinic}',
            ReminderKind::CARE_MISSED->value => 'Hi {owner}, {pet} missed {item} ({date}). Let us keep {pet} safe: {link} or call {phone}. -{clinic}',
            ReminderKind::APPOINTMENT->value => 'Hi {owner}! See you and {pet} on {date}, {time}. Need to change it? {link} or call {phone}. -{clinic}',
        ];
    }

    public static function for(ReminderKind $kind, ?ClinicSettings $settings): string
    {
        $custom = (array) ($settings->sms_templates ?? []);

        return (string) (($custom[$kind->value] ?? '') ?: (self::defaults()[$kind->value] ?? '{clinic}: {pet} {item} {date} {link}'));
    }

    /** @param  array<string, string>  $values  keyed by placeholder */
    public static function render(string $template, array $values): string
    {
        return trim(preg_replace('/\s+/', ' ', strtr($template, $values)) ?? '');
    }

    /** The message as an owner would receive it, with the sample values. */
    public static function preview(string $template): string
    {
        return self::render($template, self::SAMPLE);
    }

    /** Characters that turn a text into the 70-character Unicode kind (emoji, curly quotes, ₱ and similar). */
    public static function hasSpecialCharacters(string $template): bool
    {
        return (bool) preg_match('/[^\x0A\x0D\x20-\x7E]/u', self::render($template, self::SAMPLE));
    }

    public static function sampleLength(string $template): int
    {
        return mb_strlen(self::render($template, self::SAMPLE));
    }
}
