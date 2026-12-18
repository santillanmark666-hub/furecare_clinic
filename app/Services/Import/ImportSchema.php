<?php

namespace App\Services\Import;

/**
 * What the import tool can read, in import order (SPEC 6.9). Each entity lists the
 * fields a source column can be mapped to. `required` fields must have a value in
 * every row; `type` decides how the value is converted.
 */
final class ImportSchema
{
    /** Import order: parents before children. */
    public const ORDER = ['owners', 'pets', 'weights', 'visits', 'care', 'labs', 'attachments', 'invoices', 'invoice_lines', 'payments'];

    /** Fields whose source codes are mapped to ours (value => allowed targets). */
    public const CODES = [
        'species' => ['DOG', 'CAT', 'BIRD', 'RABBIT', 'OTHER'],
        'sex' => ['MALE', 'FEMALE', 'UNKNOWN'],
        'pet_status' => ['ACTIVE', 'DECEASED', 'TRANSFERRED'],
        'care_kind' => ['VACCINE', 'DEWORMING', 'FLEA_TICK'],
        'attachment_type' => ['LAB_REPORT', 'XRAY', 'ULTRASOUND', 'PHOTO', 'CONSENT_FORM', 'OTHER'],
        'payment_method' => ['CASH', 'CARD', 'GCASH', 'MAYA', 'BANK_TRANSFER', 'OTHER'],
        'invoice_status' => ['PAID', 'PARTLY_PAID', 'UNPAID', 'VOID'],
    ];

    /**
     * @return array<string, array{label: string, fields: array<string, array{required?: bool, type: string}>}>
     */
    public static function entities(): array
    {
        $legacy = ['legacy_id' => ['type' => 'text', 'required' => true]];

        return [
            'owners' => ['label' => 'Owners', 'fields' => $legacy + [
                'full_name' => ['type' => 'text', 'required' => true],
                'mobile' => ['type' => 'phone'],
                'email' => ['type' => 'email'],
                'address' => ['type' => 'text'],
                'notes' => ['type' => 'text'],
                'data_consent' => ['type' => 'bool'],
                'reminder_consent' => ['type' => 'bool'],
            ]],
            'pets' => ['label' => 'Pets', 'fields' => $legacy + [
                'owner_legacy_id' => ['type' => 'text', 'required' => true],
                'name' => ['type' => 'text', 'required' => true],
                'species' => ['type' => 'species'],
                'breed' => ['type' => 'text'],
                'sex' => ['type' => 'sex'],
                'neutered' => ['type' => 'bool'],
                'date_of_birth' => ['type' => 'date'],
                'microchip_number' => ['type' => 'text'],
                'colour_markings' => ['type' => 'text'],
                'status' => ['type' => 'pet_status'],
                'alerts' => ['type' => 'text'],
                'allergies' => ['type' => 'text'],
            ]],
            'weights' => ['label' => 'Weights', 'fields' => $legacy + [
                'pet_legacy_id' => ['type' => 'text', 'required' => true],
                'date' => ['type' => 'date', 'required' => true],
                'weight_kg' => ['type' => 'decimal', 'required' => true],
            ]],
            'visits' => ['label' => 'Visits and diagnoses', 'fields' => $legacy + [
                'pet_legacy_id' => ['type' => 'text', 'required' => true],
                'date' => ['type' => 'date', 'required' => true],
                'reason' => ['type' => 'text'],
                'subjective' => ['type' => 'text'],
                'objective' => ['type' => 'text'],
                'assessment' => ['type' => 'text'],
                'plan' => ['type' => 'text'],
                'weight_kg' => ['type' => 'decimal'],
                'temperature_c' => ['type' => 'decimal'],
                'diagnoses' => ['type' => 'text'],
            ]],
            'care' => ['label' => 'Vaccines and preventive care', 'fields' => $legacy + [
                'pet_legacy_id' => ['type' => 'text', 'required' => true],
                'kind' => ['type' => 'care_kind'],
                'product' => ['type' => 'text'],
                'given_at' => ['type' => 'date', 'required' => true],
                'next_due_date' => ['type' => 'date'],
                'lot_number' => ['type' => 'text'],
                'expiry_date' => ['type' => 'date'],
            ]],
            'labs' => ['label' => 'Lab results', 'fields' => $legacy + [
                'pet_legacy_id' => ['type' => 'text', 'required' => true],
                'date' => ['type' => 'date', 'required' => true],
                'panel' => ['type' => 'text', 'required' => true],
                'test_name' => ['type' => 'text', 'required' => true],
                'value' => ['type' => 'text', 'required' => true],
                'unit' => ['type' => 'text'],
                'reference_low' => ['type' => 'decimal'],
                'reference_high' => ['type' => 'decimal'],
            ]],
            'attachments' => ['label' => 'Attachments (files in the ZIP)', 'fields' => $legacy + [
                'owner_legacy_id' => ['type' => 'text'],
                'pet_legacy_id' => ['type' => 'text'],
                'file' => ['type' => 'text', 'required' => true],
                'type' => ['type' => 'attachment_type'],
                'title' => ['type' => 'text'],
                'date' => ['type' => 'date'],
            ]],
            'invoices' => ['label' => 'Invoices', 'fields' => $legacy + [
                'owner_legacy_id' => ['type' => 'text', 'required' => true],
                'pet_legacy_id' => ['type' => 'text'],
                'number' => ['type' => 'text', 'required' => true],
                'date' => ['type' => 'date', 'required' => true],
                'total' => ['type' => 'money', 'required' => true],
                'amount_paid' => ['type' => 'money'],
                'status' => ['type' => 'invoice_status'],
            ]],
            'invoice_lines' => ['label' => 'Invoice lines', 'fields' => [
                'invoice_legacy_id' => ['type' => 'text', 'required' => true],
                'description' => ['type' => 'text', 'required' => true],
                'quantity' => ['type' => 'decimal'],
                'unit_price' => ['type' => 'money', 'required' => true],
                'discount' => ['type' => 'money'],
            ]],
            'payments' => ['label' => 'Payments', 'fields' => $legacy + [
                'invoice_legacy_id' => ['type' => 'text', 'required' => true],
                'date' => ['type' => 'date', 'required' => true],
                'amount' => ['type' => 'money', 'required' => true],
                'method' => ['type' => 'payment_method'],
                'reference' => ['type' => 'text'],
            ]],
        ];
    }

    /** The code list a field type maps to, if it is a code field. */
    /** @return list<string>|null */
    public static function codeTargets(string $type): ?array
    {
        return self::CODES[$type] ?? null;
    }

    /** Best-guess mapping of source column names to our fields (case, spaces and underscores ignored). */
    /**
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    public static function guessColumns(string $entity, array $headers): array
    {
        $norm = fn (string $s) => preg_replace('/[^a-z0-9]/', '', strtolower($s));
        $byNorm = [];
        foreach ($headers as $h) {
            $byNorm[$norm((string) $h)] = (string) $h;
        }
        $aliases = ['legacy_id' => ['id', 'legacyid', 'sourceid', 'recordid'], 'full_name' => ['name', 'ownername', 'clientname', 'client'], 'mobile' => ['phone', 'mobilenumber', 'contactnumber', 'cellphone'],
            'owner_legacy_id' => ['ownerid', 'clientid'], 'pet_legacy_id' => ['petid', 'patientid'], 'invoice_legacy_id' => ['invoiceid'], 'date' => ['visitdate', 'datetaken', 'paymentdate', 'invoicedate'],
            'given_at' => ['dategiven', 'date'], 'name' => ['petname', 'patientname']];

        $guess = [];
        foreach (array_keys(self::entities()[$entity]['fields']) as $field) {
            foreach (array_merge([$norm($field)], $aliases[$field] ?? []) as $candidate) {
                if (isset($byNorm[$candidate])) {
                    $guess[$field] = $byNorm[$candidate];
                    break;
                }
            }
        }

        return $guess;
    }
}
