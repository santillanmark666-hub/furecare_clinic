<?php

namespace App\Services\Import;

use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;

/** Reads a CSV, Excel (xlsx) or JSON export into rows keyed by the header names (SPEC 6.9). */
final class FileReader
{
    public const EXTENSIONS = ['csv', 'xlsx', 'json'];

    /** @return array{headers: list<string>, rows: list<array<string, string>>} */
    public function read(string $path): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'csv' => $this->csv($path),
            'xlsx' => $this->xlsx($path),
            'json' => $this->json($path),
            default => throw new RuntimeException('Unsupported file type: '.$ext),
        };
    }

    /** @return array{headers: list<string>, rows: list<array<string, string>>} */
    private function csv(string $path): array
    {
        $handle = fopen($path, 'rb') ?: throw new RuntimeException('Cannot open the file.');
        $first = fgets($handle);
        rewind($handle);
        $delimiter = substr_count((string) $first, ';') > substr_count((string) $first, ',') ? ';' : (substr_count((string) $first, "\t") > substr_count((string) $first, ',') ? "\t" : ',');

        $headers = null;
        $rows = [];
        while (($data = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($headers === null) {
                $headers = array_map(fn ($h) => trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h) ?? ''), $data);

                continue;
            }
            if ($data === [null] || count(array_filter($data, fn ($v) => $v !== null && $v !== '')) === 0) {
                continue;
            }
            $rows[] = $this->combine($headers, $data);
        }
        fclose($handle);

        return ['headers' => $headers ?? [], 'rows' => $rows];
    }

    /** @return array{headers: list<string>, rows: list<array<string, string>>} */
    private function xlsx(string $path): array
    {
        $sheet = IOFactory::load($path)->getActiveSheet()->toArray(null, true, true, false);
        $headers = array_map(fn ($h) => trim((string) $h), array_shift($sheet) ?? []);
        $rows = [];
        foreach ($sheet as $data) {
            if (count(array_filter($data, fn ($v) => $v !== null && $v !== '')) === 0) {
                continue;
            }
            $rows[] = $this->combine($headers, $data);
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    /** @return array{headers: list<string>, rows: list<array<string, string>>} */
    private function json(string $path): array
    {
        $data = json_decode((string) file_get_contents($path), true);
        if (is_array($data) && ! array_is_list($data)) {
            $data = $data['data'] ?? $data['records'] ?? array_values($data)[0] ?? [];
        }
        if (! is_array($data)) {
            throw new RuntimeException('The JSON file must contain a list of records.');
        }

        $headers = [];
        $rows = [];
        foreach ($data as $record) {
            if (! is_array($record)) {
                continue;
            }
            $row = [];
            foreach ($record as $k => $v) {
                $row[(string) $k] = is_scalar($v) || $v === null ? (string) $v : json_encode($v);
                $headers[(string) $k] = true;
            }
            $rows[] = $row;
        }

        return ['headers' => array_keys($headers), 'rows' => $rows];
    }

    /**
     * @param  list<string>  $headers
     * @param  array<int, mixed>  $data
     * @return array<string, string>
     */
    private function combine(array $headers, array $data): array
    {
        $row = [];
        foreach ($headers as $i => $h) {
            if ($h !== '') {
                $row[$h] = trim((string) ($data[$i] ?? ''));
            }
        }

        return $row;
    }
}
