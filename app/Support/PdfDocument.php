<?php

namespace App\Support;

use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * A small PDF: headings, text with **bold** parts and one kind of table, on A4
 * pages. It uses the fonts every reader has, which know Western European
 * letters. Other letters are written in their nearest Latin form.
 */
class PdfDocument
{
    private const WIDTH = 595.28;

    private const HEIGHT = 841.89;

    private const MARGIN = 56;

    /** Helvetica and Helvetica-Bold: the width of characters 32 to 126 in thousandths of the font size. */
    private const WIDTHS = [
        [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584],
        [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584],
    ];

    /** @var list<string> */
    private array $pages = [''];

    private float $y = self::HEIGHT - self::MARGIN;

    public function __construct(private string $title = '') {}

    public function heading(string $text, int $level = 1): static
    {
        $size = [1 => 20, 2 => 15, 3 => 12][min(max($level, 1), 3)];
        $this->y -= $level > 1 ? 8 : 0;
        foreach ($this->wrap([[$text, true]], $size, self::WIDTH - 2 * self::MARGIN) as $line) {
            $this->line($line, $size, self::MARGIN, $size * 1.3);
        }
        $this->y -= 6;

        return $this;
    }

    public function text(string $text): static
    {
        if ($text === '') {
            return $this;
        }
        foreach (preg_split('/\R/u', $text) as $paragraph) {
            $parts = array_map(fn ($part) => str_starts_with($part, '**') && strlen($part) > 4 ? [substr($part, 2, -2), true] : [$part, false], preg_split('/(\*\*.+?\*\*)/u', $paragraph, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY));
            foreach ($this->wrap($parts, 10, self::WIDTH - 2 * self::MARGIN) as $line) {
                $this->line($line, 10, self::MARGIN, 14);
            }
        }
        $this->y -= 3;

        return $this;
    }

    /** @param list<list<string>> $rows the first row is the heading; with $numbers every column but the first is narrow and aligned right */
    public function table(array $rows, bool $numbers = true): static
    {
        $this->y -= 8;
        $full = self::WIDTH - 2 * self::MARGIN;
        $narrow = $numbers ? min(80, $full / (count($rows[0]) + 1)) : $full / count($rows[0]);
        $first = $full - $narrow * (count($rows[0]) - 1);
        foreach ($rows as $index => $row) {
            $bold = $index === 0;
            $cells = array_map(fn ($cell, $column) => $this->wrap([[(string) $cell, $bold]], 10, ($column ? $narrow : $first) - 8), $row, array_keys($row));
            $height = max(array_map(count(...), $cells)) * 13 + 8;
            $this->room($height);
            $top = $this->y;
            foreach ($cells as $column => $lines) {
                foreach ($lines as $number => $line) {
                    $width = $this->width($line, 10);
                    $x = $column ? self::MARGIN + $first + $narrow * ($numbers ? $column : $column - 1) - ($numbers ? $width : 0) : self::MARGIN;
                    $this->write($line, 10, $x, $top - 13 - $number * 13);
                }
            }
            $this->y = $top - $height;
            $this->pages[array_key_last($this->pages)] .= sprintf("0.85 0.87 0.82 RG 0.6 w %.2F %.2F m %.2F %.2F l S\n", self::MARGIN, $this->y, self::MARGIN + $full, $this->y);
        }
        $this->y -= 12;

        return $this;
    }

    public function contents(): string
    {
        $count = count($this->pages);
        $kids = implode(' ', array_map(fn ($index) => (6 + $index * 2).' 0 R', range(0, $count - 1)));
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>', "<< /Type /Pages /Kids [$kids] /Count $count >>",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            '<< /Title ('.$this->escape($this->encode($this->title)).') >>',
        ];
        foreach ($this->pages as $index => $page) {
            $objects[] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F0 3 0 R /F1 4 0 R >> >> /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, 7 + $index * 2);
            $objects[] = '<< /Length '.strlen($page)." >>\nstream\n{$page}endstream";
        }
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n$object\nendobj\n";
        }
        $start = strlen($pdf);
        $size = count($objects) + 1;

        return $pdf."xref\n0 $size\n0000000000 65535 f \n".implode('', array_map(fn ($offset) => sprintf("%010d 00000 n \n", $offset), $offsets))."trailer\n<< /Size $size /Root 1 0 R /Info 5 0 R >>\nstartxref\n$start\n%%EOF\n";
    }

    public function download(string $name): Response
    {
        return response($this->contents(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, Str::limit(Str::slug($name), 100, '').'.pdf'),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  list<array{string, bool}>  $parts  text and whether it is bold
     * @return list<list<array{string, bool}>>
     */
    private function wrap(array $parts, float $size, float $limit): array
    {
        $lines = [[]];
        $used = 0.0;
        foreach ($parts as [$text, $bold]) {
            foreach (preg_split('/( +)/', $this->encode($text), -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $word) {
                // A word longer than the line, such as an address, is cut.
                foreach ($this->width([[$word, $bold]], $size) > $limit ? str_split($word, max(1, (int) ($limit / $size))) : [$word] as $piece) {
                    $width = $this->width([[$piece, $bold]], $size);
                    if ($used > 0 && $used + $width > $limit) {
                        $lines[] = [];
                        $used = 0.0;
                        if (trim($piece) === '') {
                            continue;
                        }
                    }
                    $lines[array_key_last($lines)][] = [$piece, $bold];
                    $used += $width;
                }
            }
        }

        return $lines;
    }

    private function line(array $line, float $size, float $x, float $height): void
    {
        $this->room($height);
        $this->y -= $height;
        $this->write($line, $size, $x, $this->y + $height * 0.25);
    }

    private function room(float $height): void
    {
        if ($this->y - $height < self::MARGIN) {
            $this->pages[] = '';
            $this->y = self::HEIGHT - self::MARGIN;
        }
    }

    private function write(array $line, float $size, float $x, float $y): void
    {
        $text = implode(' ', array_map(fn ($part) => sprintf('/F%d %.1F Tf (%s) Tj', $part[1] ? 1 : 0, $size, $this->escape($part[0])), $line));
        $this->pages[array_key_last($this->pages)] .= sprintf("BT 0.09 0.13 0.2 rg %.2F %.2F Td %s ET\n", $x, $y, $text);
    }

    private function width(array $line, float $size): float
    {
        $sum = 0;
        foreach ($line as [$text, $bold]) {
            foreach (unpack('C*', $text) ?: [] as $code) {
                $sum += self::WIDTHS[$bold ? 1 : 0][$code - 32] ?? 600;
            }
        }

        return $sum * $size / 1000;
    }

    /** The characters of the built-in fonts. */
    private function encode(string $text): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F]/', ' ', mb_scrub($text));

        return implode('', array_map(function (string $letter): string {
            $known = @iconv('UTF-8', 'WINDOWS-1252', $letter);

            return $known !== false ? $known : (Str::ascii($letter) ?: '?');
        }, mb_str_split($text)));
    }

    private function escape(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }
}
