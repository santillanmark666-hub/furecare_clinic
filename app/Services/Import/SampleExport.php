<?php

namespace App\Services\Import;

use ZipArchive;

/**
 * Writes a realistic but entirely fake export from an imaginary old system: odd column names,
 * d/m/Y dates, amounts with commas, plus a duplicate owner, an orphan pet, a bad date, a void
 * invoice, a partly paid invoice and one PDF in a ZIP. Used by `php artisan import:sample`
 * and by the tests. Names, numbers and addresses are made up.
 */
final class SampleExport
{
    public const OWNERS = 12;

    /**
     * The mapping profile that matches the files below.
     *
     * @return array<string, mixed>
     */
    public static function profile(): array
    {
        $c = fn (array $m) => ['columns' => $m];

        return [
            'options' => ['dates' => 'd/m/Y', 'money' => 'pesos'],
            'entities' => [
                'owners' => $c(['legacy_id' => 'Client ID', 'full_name' => 'Client Name', 'mobile' => 'Phone', 'email' => 'Email', 'address' => 'Address', 'reminder_consent' => 'SMS OK']),
                'pets' => $c(['legacy_id' => 'Patient ID', 'owner_legacy_id' => 'Client ID', 'name' => 'Patient Name', 'species' => 'Species', 'breed' => 'Breed', 'sex' => 'Gender', 'date_of_birth' => 'DOB', 'microchip_number' => 'Chip', 'status' => 'Status']),
                'weights' => $c(['legacy_id' => 'Row', 'pet_legacy_id' => 'Patient ID', 'date' => 'Date', 'weight_kg' => 'Kg']),
                'visits' => $c(['legacy_id' => 'Visit ID', 'pet_legacy_id' => 'Patient ID', 'date' => 'Visit Date', 'reason' => 'Complaint', 'subjective' => 'History', 'assessment' => 'Assessment', 'plan' => 'Treatment', 'diagnoses' => 'Diagnosis']),
                'care' => $c(['legacy_id' => 'Row', 'pet_legacy_id' => 'Patient ID', 'kind' => 'Type', 'product' => 'Vaccine', 'given_at' => 'Date Given', 'next_due_date' => 'Booster Due', 'lot_number' => 'Lot']),
                'labs' => $c(['legacy_id' => 'Row', 'pet_legacy_id' => 'Patient ID', 'date' => 'Date', 'panel' => 'Panel', 'test_name' => 'Test', 'value' => 'Result', 'unit' => 'Unit', 'reference_low' => 'Low', 'reference_high' => 'High']),
                'attachments' => $c(['legacy_id' => 'Row', 'pet_legacy_id' => 'Patient ID', 'file' => 'File', 'type' => 'Kind', 'title' => 'Title', 'date' => 'Date']),
                'invoices' => $c(['legacy_id' => 'Invoice ID', 'owner_legacy_id' => 'Client ID', 'pet_legacy_id' => 'Patient ID', 'number' => 'Invoice No', 'date' => 'Date', 'total' => 'Total', 'status' => 'Status']),
                'invoice_lines' => $c(['invoice_legacy_id' => 'Invoice ID', 'description' => 'Item', 'quantity' => 'Qty', 'unit_price' => 'Price']),
                'payments' => $c(['legacy_id' => 'Row', 'invoice_legacy_id' => 'Invoice ID', 'date' => 'Date', 'amount' => 'Amount', 'method' => 'Mode']),
            ],
            'codes' => [],
        ];
    }

    public static function write(string $dir): void
    {
        @mkdir($dir, 0775, true);
        $first = ['Ana', 'Ben', 'Carla', 'Dino', 'Elsa', 'Fidel', 'Gina', 'Hugo', 'Ines', 'Joel', 'Kara', 'Leo'];
        $last = ['Alvarez', 'Bautista', 'Cruz', 'Domingo', 'Estrada', 'Flores'];

        $owners = [['Client ID', 'Client Name', 'Phone', 'Email', 'Address', 'SMS OK']];
        for ($i = 1; $i <= self::OWNERS; $i++) {
            $owners[] = ['C'.$i, $first[$i - 1].' '.$last[$i % 6].' (sample)', sprintf('0900 000 %04d', $i), "sample$i@example.test", $i.' Sample Street, Demo City', $i % 3 === 0 ? 'N' : 'Y'];
        }
        $owners[] = ['C99', 'Ana Alvarez Duplicate (sample)', '0900 000 0001', '', '', 'Y']; // same mobile as C1
        self::csv($dir.'/owners.csv', $owners);

        $pets = [['Patient ID', 'Client ID', 'Patient Name', 'Species', 'Breed', 'Gender', 'DOB', 'Chip', 'Status']];
        $species = ['Canine', 'Feline', 'Avian', 'Canine'];
        for ($i = 1; $i <= 18; $i++) {
            $pets[] = ['P'.$i, 'C'.(($i - 1) % self::OWNERS + 1), 'Sample Pet '.$i, $species[$i % 4], 'Mixed', $i % 2 ? 'M' : 'F', '15/03/20'.sprintf('%02d', 15 + $i % 8), $i === 5 ? '900000000000005' : '', $i === 18 ? 'Deceased' : 'Active'];
        }
        $pets[] = ['P90', 'C404', 'Orphan Pet', 'Canine', '', 'M', '01/01/2020', '', 'Active']; // owner does not exist
        self::csv($dir.'/pets.csv', $pets);

        $weights = [['Row', 'Patient ID', 'Date', 'Kg']];
        for ($i = 1; $i <= 18; $i++) {
            $weights[] = ['W'.$i, 'P'.$i, '10/06/2025', (string) (4 + $i / 2)];
        }
        self::csv($dir.'/weights.csv', $weights);

        $visits = [['Visit ID', 'Patient ID', 'Visit Date', 'Complaint', 'History', 'Assessment', 'Treatment', 'Diagnosis']];
        for ($i = 1; $i <= 18; $i++) {
            $visits[] = ['V'.$i, 'P'.$i, '12/0'.(($i % 9) + 1).'/2025', 'Sample complaint '.$i, 'Sample history', 'Sample assessment', 'Sample treatment', $i % 2 ? 'Sample diagnosis A; Sample diagnosis B' : ''];
        }
        $visits[] = ['V98', 'P1', '31/02/2025', 'Impossible date', '', '', '', '']; // bad date
        self::csv($dir.'/visits.csv', $visits);

        $care = [['Row', 'Patient ID', 'Type', 'Vaccine', 'Date Given', 'Booster Due', 'Lot']];
        for ($i = 1; $i <= 10; $i++) {
            $care[] = ['K'.$i, 'P'.$i, 'Vaccination', 'Sample 5-in-1', '10/01/2025', '10/01/'.(date('Y') + 1), 'LOT'.$i];
        }
        self::csv($dir.'/care.csv', $care);

        $labs = [['Row', 'Patient ID', 'Date', 'Panel', 'Test', 'Result', 'Unit', 'Low', 'High']];
        foreach ([1, 2] as $p) {
            $labs[] = ['L'.$p.'a', 'P'.$p, '05/02/2025', 'CBC', 'WBC', (string) (10 + $p * 10), '10^9/L', '6', '17'];
            $labs[] = ['L'.$p.'b', 'P'.$p, '05/02/2025', 'CBC', 'HCT', '40', '%', '37', '55'];
        }
        self::csv($dir.'/labs.csv', $labs);

        self::csv($dir.'/attachments.csv', [['Row', 'Patient ID', 'File', 'Kind', 'Title', 'Date'], ['A1', 'P1', 'sample-report.pdf', 'Lab report', 'Sample lab report', '05/02/2025'], ['A2', 'P2', 'missing.pdf', 'X-ray', 'Missing file', '05/02/2025']]);
        $pdf = $dir.'/sample-report.pdf';
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
        $zip = new ZipArchive;
        $zip->open($dir.'/attachments.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFile($pdf, 'sample-report.pdf');
        $zip->close();
        unlink($pdf);

        $invoices = [['Invoice ID', 'Client ID', 'Patient ID', 'Invoice No', 'Date', 'Total', 'Status']];
        $lines = [['Invoice ID', 'Item', 'Qty', 'Price']];
        $payments = [['Row', 'Invoice ID', 'Date', 'Amount', 'Mode']];
        for ($i = 1; $i <= 8; $i++) {
            $invoices[] = ['I'.$i, 'C'.$i, 'P'.$i, 'OLD-'.(1000 + $i), '15/0'.$i.'/2025', '₱1,500.00', $i === 8 ? 'Void' : ($i < 5 ? 'Paid' : 'Open')];
            $lines[] = ['I'.$i, 'Sample consultation', '1', '500.00'];
            $lines[] = ['I'.$i, 'Sample medicine', '2', '500.00'];
        }
        for ($i = 1; $i <= 4; $i++) {
            $payments[] = ['Y'.$i, 'I'.$i, '15/0'.$i.'/2025', '1,500.00', $i % 2 ? 'Cash' : 'GCash'];
        }
        $payments[] = ['Y5', 'I5', '16/05/2025', '500.00', 'Cash']; // partly paid
        $payments[] = ['Y6', 'I404', '16/05/2025', '100.00', 'Cash']; // payment with no invoice
        self::csv($dir.'/invoices.csv', $invoices);
        self::csv($dir.'/invoice_lines.csv', $lines);
        self::csv($dir.'/payments.csv', $payments);
    }

    /** @param  list<list<string>>  $rows */
    private static function csv(string $path, array $rows): void
    {
        $h = fopen($path, 'wb');
        foreach ($rows as $r) {
            fputcsv($h, $r, ',', '"', '');
        }
        fclose($h);
    }
}
