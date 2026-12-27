<?php

namespace App\Support;

use Illuminate\Support\Str;

/** A document as a list of headings, texts, lists and tables, for the preview on screen, Word and PDF alike. */
class DocumentBlocks
{
    /** @var list<array{type: string, level?: int, text?: string, items?: list<string>, rows?: list<list<string>>, numbers?: bool}> */
    private array $blocks = [];

    public function heading(string $text, int $level = 2): static
    {
        $this->blocks[] = ['type' => 'heading', 'level' => $level, 'text' => $text];

        return $this;
    }

    public function text(string $text): static
    {
        $this->blocks[] = ['type' => 'text', 'text' => $text];

        return $this;
    }

    /** @param list<string> $items */
    public function list(array $items): static
    {
        $this->blocks[] = ['type' => 'list', 'items' => array_values($items)];

        return $this;
    }

    /**
     * @param  list<list<string|int|float|null>>  $rows  the first row is the heading
     * @param  bool  $numbers  figures stand on the right; a table of texts has equal columns
     */
    public function table(array $rows, bool $numbers = true): static
    {
        $width = count($rows[0] ?? []);
        $cell = fn ($value) => match (true) {
            $value === null || $value === '' => '-', is_int($value) => number_format($value), default => (string) $value,
        };
        if ($width) {
            $this->blocks[] = ['type' => 'table', 'numbers' => $numbers, 'rows' => array_map(fn (array $row) => array_map($cell, array_pad(array_slice(array_values($row), 0, $width), $width, null)), array_values($rows))];
        }

        return $this;
    }

    /** Text with simple marks: # headings, - lists and | tables |. */
    public function marked(string $text): static
    {
        $lines = preg_split('/\R/u', trim($text));
        for ($i = 0; $i < count($lines); $i++) {
            $line = rtrim($lines[$i]);
            if (preg_match('/^(#{1,6}) +(.+?)#*$/u', $line, $match)) {
                $this->heading(trim(str_replace('**', '', $match[2])), min(3, max(2, strlen($match[1]))));
            } elseif (preg_match('/^\s*\|.*\|$/u', $line)) {
                for ($rows = []; $i < count($lines) && preg_match('/^\s*\|.*\|\s*$/u', $lines[$i]); $i++) {
                    if (! preg_match('/^[\s|:-]+$/', $lines[$i])) {
                        $rows[] = array_map(fn (string $cell) => trim(preg_replace('/<br ?\/?>/i', '; ', str_replace('\|', '|', $cell))), preg_split('/(?<!\\\\)\|/', preg_replace('/^\||\|$/', '', trim($lines[$i]))));
                    }
                }
                $i--;
                $this->table($rows ?: [[]], false);
            } elseif (preg_match('/^\s*(?:[-*•]|\d{1,3}[.)]) +(.+)$/u', $line)) {
                for ($items = []; $i < count($lines) && preg_match('/^\s*(?:[-*•]|\d{1,3}[.)]) +(.+)$/u', $lines[$i], $match); $i++) {
                    $items[] = rtrim($match[1]);
                }
                $i--;
                $this->list($items);
            } elseif (trim($line) !== '' && ! preg_match('/^-{3,}$/', trim($line))) {
                $this->text(trim($line));
            }
        }

        return $this;
    }

    public function add(self $other): static
    {
        array_push($this->blocks, ...$other->blocks);

        return $this;
    }

    public function toArray(): array
    {
        return $this->blocks;
    }

    /** The same marks that marked() reads. */
    public function toText(): string
    {
        $row = fn (array $cells) => '| '.implode(' | ', array_map(fn (string $cell) => str_replace(['|', "\n"], ['\|', ' '], $cell), $cells)).' |';

        return implode("\n\n", array_map(fn (array $block) => match ($block['type']) {
            'heading' => str_repeat('#', $block['level']).' '.$block['text'],
            'list' => implode("\n", array_map(fn ($item) => "- $item", $block['items'])),
            'table' => implode("\n", [$row($block['rows'][0]), '|'.str_repeat(' --- |', count($block['rows'][0])), ...array_map($row, array_slice($block['rows'], 1))]),
            default => $block['text'],
        }, $this->blocks));
    }

    public function word(string $title): WordDocument
    {
        $document = (new WordDocument)->heading($title);
        foreach ($this->blocks as $block) {
            match ($block['type']) {
                'heading' => $document->heading($block['text'], $block['level']),
                'list' => $document->piece(implode("\n", array_map(fn ($item) => "- $item", $block['items']))),
                'table' => $document->table($block['rows'], $block['numbers']),
                default => array_map($document->text(...), preg_split('/\R/u', $block['text'])),
            };
        }

        return $document;
    }

    public function pdf(string $title): PdfDocument
    {
        $plain = fn (string $text) => preg_replace('/\[([^\[\]]+)\]\((https?:[^\s()]+)\)/u', '$1 ($2)', $text);
        $document = (new PdfDocument($title))->heading($title);
        foreach ($this->blocks as $block) {
            match ($block['type']) {
                'heading' => $document->heading($block['text'], $block['level']),
                'list' => $document->text(implode("\n", array_map(fn ($item) => '• '.$plain($item), $block['items']))),
                'table' => $document->table(array_map(fn (array $row) => array_map(fn ($cell) => str_replace('**', '', $plain($cell)), $row), $block['rows']), $block['numbers']),
                default => $document->text($plain($block['text'])),
            };
        }

        return $document;
    }

    /** @return array{name: string, mime: string, contents: string} */
    public function file(string $title, string $format): array
    {
        $name = trim(Str::limit(preg_replace('/[\/\\\\:*?"<>|]+/u', ' ', $title), 150, ''));

        return $format === 'pdf' ? ['name' => "$name.pdf", 'mime' => 'application/pdf', 'contents' => $this->pdf($title)->contents()]
            : ['name' => "$name.docx", 'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'contents' => $this->word($title)->contents()];
    }
}
