<?php

namespace App\Services\Audits;

use Generator;
use Illuminate\Validation\ValidationException;

/** Reads a Screaming Frog export line by line, so a large file needs no more memory than a small one. */
class CrawlReader
{
    public const MAX_KILOBYTES = 20 * 1024;

    public const MAX_ROWS = 50000;

    private const HEADER_WITHIN = 5;

    /** @var list<string> the fields this file has a column for */
    public array $fields = [];

    /**
     * @param  resource  $stream
     * @return Generator<int, array<string, ?string>> field => value
     */
    public function rows($stream): Generator
    {
        [$separator, $columns] = $this->header($stream);
        $this->fields = array_keys($columns);
        $count = 0;
        while (($cells = fgetcsv($stream, null, $separator, '"', '')) !== false) {
            $row = array_map(fn (int $index) => isset($cells[$index]) ? $this->text($cells[$index]) : null, $columns);
            if (! preg_match('/^https?:\/\//i', (string) $row['url']) || strlen((string) $row['url']) > 2048) {
                continue;
            }
            if (++$count > self::MAX_ROWS) {
                $this->refuse('The file has more than '.number_format(self::MAX_ROWS).' addresses. Crawl a part of the site and upload that.');
            }
            yield $row;
        }
        if ($count === 0) {
            $this->refuse('The file has no web addresses. Export "Internal: All" from Screaming Frog as CSV.');
        }
    }

    /**
     * @param  resource  $stream
     * @return array{string, array<string, int>}
     */
    private function header($stream): array
    {
        for ($line = 0; $line < self::HEADER_WITHIN && ($text = fgets($stream, 65536)) !== false; $line++) {
            if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
                $this->refuse('Save the file as CSV in UTF-8 and upload it again.');
            }
            $text = $this->text(preg_replace('/^\xEF\xBB\xBF/', '', $text));
            $counts = array_map(fn (string $mark) => substr_count($text, $mark), [',' => ',', ';' => ';', "\t" => "\t"]);
            $separator = array_search(max($counts), $counts, true);
            $names = array_map(fn ($name) => mb_strtolower(trim((string) $name)), str_getcsv(trim($text), $separator, '"', ''));
            $columns = array_filter(array_map(fn (array $known) => array_find_key($names, fn ($name) => in_array($name, $known, true)), CrawlRules::COLUMNS), fn ($index) => $index !== null);
            if (isset($columns['url'], $columns['status'])) {
                return [$separator, $columns];
            }
        }
        $this->refuse('The file needs the columns Address and Status Code. Export "Internal: All" from Screaming Frog as CSV.');
    }

    private function text(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
