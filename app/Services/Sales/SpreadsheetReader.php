<?php

namespace App\Services\Sales;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

/** Reads the first sheet of a CSV or XLSX file as rows of text. Formulas are not evaluated. */
final class SpreadsheetReader
{
    public const MAX_ROWS = 5000;

    private const MAX_UNPACKED = 60 * 1024 * 1024;

    /** @return list<list<string>> */
    public static function rows(string $path, string $extension): array
    {
        return strtolower($extension) === 'xlsx' ? self::xlsx($path) : self::csv($path);
    }

    private static function csv(string $path): array
    {
        $handle = fopen($path, 'r');
        $first = (string) fgets($handle);
        rewind($handle);
        $separator = substr_count($first, ';') > substr_count($first, ',') ? ';' : (substr_count($first, "\t") > substr_count($first, ',') ? "\t" : ',');
        $rows = [];
        while (($row = fgetcsv($handle, null, $separator, '"', '')) !== false) {
            $rows[] = array_map(fn ($cell) => self::clean((string) $cell), $row);
            self::limit($rows);
        }
        fclose($handle);

        return self::filled($rows);
    }

    private static function xlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            self::fail('This file could not be opened. Save it as .xlsx or .csv and try again.');
        }
        try {
            $strings = [];
            if ($shared = self::entry($zip, 'xl/sharedStrings.xml')) {
                foreach ($shared->si as $item) {
                    $strings[] = isset($item->t) ? (string) $item->t : implode('', array_map(fn ($run) => (string) $run->t, iterator_to_array($item->r, false)));
                }
            }
            $sheet = self::entry($zip, 'xl/worksheets/sheet1.xml') ?? self::fail('The first sheet could not be read.');
            $rows = [];
            foreach ($sheet->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $cell) {
                    $column = self::column((string) $cell['r']) ?? count($cells);
                    $cells[$column] = self::clean(match ((string) $cell['t']) {
                        's' => $strings[(int) $cell->v] ?? '',
                        'inlineStr' => (string) $cell->is->t,
                        default => (string) $cell->v,
                    });
                }
                $rows[] = $cells === [] ? [] : array_map(fn ($i) => $cells[$i] ?? '', range(0, min(max(array_keys($cells)), 100)));
                self::limit($rows);
            }

            return self::filled($rows);
        } finally {
            $zip->close();
        }
    }

    private static function entry(ZipArchive $zip, string $name): ?SimpleXMLElement
    {
        $stat = $zip->statName($name);
        if (! $stat) {
            return null;
        }
        if ($stat['size'] > self::MAX_UNPACKED) {
            self::fail('This file is too large.');
        }
        $content = (string) $zip->getFromName($name);
        // Spreadsheets never need a document type; refusing one rules out entity tricks.
        if (stripos($content, '<!DOCTYPE') !== false) {
            self::fail('This file could not be read.');
        }
        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);

        return $xml === false ? self::fail('This file could not be read.') : $xml;
    }

    private static function column(string $reference): ?int
    {
        if (! preg_match('/^([A-Z]+)/', $reference, $match)) {
            return null;
        }

        return array_reduce(str_split($match[1]), fn ($carry, $letter) => $carry * 26 + ord($letter) - 64, 0) - 1;
    }

    private static function clean(string $value): string
    {
        $value = mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');

        return trim(preg_replace('/[\x{FEFF}\x00-\x08\x0B-\x1F]/u', '', $value));
    }

    private static function limit(array $rows): void
    {
        if (count($rows) > self::MAX_ROWS + 1) {
            self::fail('Import up to '.number_format(self::MAX_ROWS).' rows at a time.');
        }
    }

    private static function filled(array $rows): array
    {
        return array_values(array_filter($rows, fn ($row) => implode('', $row) !== ''));
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
