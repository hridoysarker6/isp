<?php

declare(strict_types=1);

namespace App\Domain\Migration;

use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/** Reads the first sheet of an .xlsx or .csv into plain string rows. Row 1 is the header. */
final class SourceReader
{
    /** @return array{headers: array<int, string>, rows: array<int, array<string, string>>} rows keyed by header; blank lines skipped */
    public function read(string $path, string $filename): array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! in_array($ext, ['csv', 'xlsx'], true)) {
            throw new MigrationException('Only .csv and .xlsx files are supported.');
        }
        if ($ext === 'csv') {
            $this->assertUtf8($path);
        }
        $reader = $ext === 'csv' ? new CsvReader : new XlsxReader;
        $headers = [];
        $rows = [];
        $reader->open($path);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $i => $row) {
                    $cells = array_map(fn ($c): string => $this->cell($c), $row->toArray());
                    if ($i === 1) {
                        $headers = array_map(fn (string $h): string => trim($h), $cells);

                        continue;
                    }
                    if (implode('', $cells) === '') {
                        continue;
                    }
                    $assoc = [];
                    foreach ($headers as $n => $h) {
                        $assoc[$h !== '' ? $h : 'column_'.($n + 1)] = $cells[$n] ?? '';
                    }
                    $rows[$i] = $assoc;
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }
        $headers = array_values(array_filter($headers, fn (string $h): bool => $h !== ''));
        if ($headers === []) {
            throw new MigrationException('The first row must contain column headings.');
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function cell(mixed $c): string
    {
        if ($c instanceof \DateTimeInterface) {
            return $c->format('Y-m-d');
        }
        if (is_bool($c)) {
            return $c ? '1' : '0';
        }

        return trim((string) $c);
    }

    /** Old Bijoy/ANSI exports are not UTF-8; converting them silently would corrupt names, so refuse with advice. */
    private function assertUtf8(string $path): void
    {
        $head = (string) file_get_contents($path);
        if (! mb_check_encoding($head, 'UTF-8')) {
            throw new MigrationException('This file is not UTF-8 (old Bijoy/ANSI export?). Open it in Excel and save as "CSV UTF-8", or upload the .xlsx.');
        }
    }
}
