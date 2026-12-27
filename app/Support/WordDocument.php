<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/** A small Word file: headings, paragraphs, lists, links and one kind of table. */
class WordDocument
{
    private string $body = '';

    /** @var list<string> */
    private array $links = [];

    public function heading(string $text, int $level = 1): static
    {
        $this->body .= $this->paragraph($this->runs($text), '<w:pStyle w:val="Heading'.min(max($level, 1), 3).'"/>');

        return $this;
    }

    public function text(string $text): static
    {
        $this->body .= $this->paragraph($this->runs($text));

        return $this;
    }

    /** The text of a piece, as the editor stores it (resources/js/editor/format.js). */
    public function piece(string $text): static
    {
        foreach (preg_split('/\R/u', $text) as $line) {
            if (preg_match('/^(#{1,3}) (.+)$/u', $line, $match)) {
                // The title of the piece is the only first-level heading.
                $this->heading($match[2], strlen($match[1]));
            } elseif (preg_match('/^((?: {2})*)(-|\d{1,9}\.) (.*)$/u', $line, $match)) {
                $left = 360 * (strlen($match[1]) / 2 + 1);
                $this->body .= $this->paragraph($this->run(($match[2] === '-' ? '•' : $match[2])).'<w:r><w:tab/></w:r>'.$this->runs($match[3]), '<w:ind w:left="'.$left.'" w:hanging="360"/>');
            } else {
                $this->text($line);
            }
        }

        return $this;
    }

    /** @param list<list<string>> $rows the first row is the heading; with $numbers every column but the first is aligned right */
    public function table(array $rows, bool $numbers = true): static
    {
        $cells = fn (array $row, bool $bold) => implode('', array_map(fn ($cell, $index) => '<w:tc><w:tcPr><w:tcW w:w="0" w:type="auto"/></w:tcPr>'.$this->paragraph($numbers ? $this->run($cell, $bold ? '<w:b/>' : '') : $this->runs($cell, $bold ? '<w:b/>' : ''), $index && $numbers ? '<w:jc w:val="right"/>' : '').'</w:tc>', $row, array_keys($row)));
        $lines = implode('', array_map(fn (string $side) => "<w:$side w:val=\"single\" w:sz=\"4\" w:color=\"D7DDCF\"/>", ['top', 'bottom', 'insideH']));
        $this->body .= '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'.$lines.'</w:tblBorders></w:tblPr>'
            .implode('', array_map(fn ($row, $index) => '<w:tr>'.$cells($row, $index === 0).'</w:tr>', $rows, array_keys($rows))).'</w:tbl>'.$this->paragraph('');

        return $this;
    }

    public function contents(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'word');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The Word file could not be made.');
        }
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $word = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $type = 'application/vnd.openxmlformats-officedocument.wordprocessingml';
        $style = fn (int $level, int $size) => "<w:style w:type=\"paragraph\" w:styleId=\"Heading$level\"><w:name w:val=\"heading $level\"/><w:basedOn w:val=\"Normal\"/><w:next w:val=\"Normal\"/><w:pPr><w:keepNext/><w:spacing w:before=\"240\" w:after=\"80\"/><w:outlineLvl w:val=\"".($level - 1)."\"/></w:pPr><w:rPr><w:b/><w:sz w:val=\"$size\"/></w:rPr></w:style>";
        $zip->addFromString('[Content_Types].xml', "$xml<Types xmlns=\"$package/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/word/document.xml\" ContentType=\"$type.document.main+xml\"/><Override PartName=\"/word/styles.xml\" ContentType=\"$type.styles+xml\"/></Types>");
        $zip->addFromString('_rels/.rels', "$xml<Relationships xmlns=\"$package/relationships\"><Relationship Id=\"rId1\" Type=\"$office/officeDocument\" Target=\"word/document.xml\"/></Relationships>");
        $zip->addFromString('word/_rels/document.xml.rels', "$xml<Relationships xmlns=\"$package/relationships\"><Relationship Id=\"styles\" Type=\"$office/styles\" Target=\"styles.xml\"/>".implode('', array_map(fn ($href, $index) => "<Relationship Id=\"link$index\" Type=\"$office/hyperlink\" Target=\"{$this->escape($href)}\" TargetMode=\"External\"/>", $this->links, array_keys($this->links))).'</Relationships>');
        $zip->addFromString('word/styles.xml', "$xml<w:styles xmlns:w=\"$word\"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii=\"Calibri\" w:hAnsi=\"Calibri\" w:cs=\"Calibri\"/><w:sz w:val=\"22\"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after=\"80\" w:line=\"276\" w:lineRule=\"auto\"/></w:pPr></w:pPrDefault></w:docDefaults><w:style w:type=\"paragraph\" w:default=\"1\" w:styleId=\"Normal\"><w:name w:val=\"Normal\"/></w:style>{$style(1, 36)}{$style(2, 28)}{$style(3, 24)}</w:styles>");
        $zip->addFromString('word/document.xml', "$xml<w:document xmlns:w=\"$word\" xmlns:r=\"$office\"><w:body>$this->body<w:sectPr><w:pgSz w:w=\"11906\" w:h=\"16838\"/><w:pgMar w:top=\"1440\" w:right=\"1440\" w:bottom=\"1440\" w:left=\"1440\" w:header=\"708\" w:footer=\"708\" w:gutter=\"0\"/></w:sectPr></w:body></w:document>");
        $zip->close();
        $contents = file_get_contents($path);
        unlink($path);

        return $contents;
    }

    public function download(string $name): Response
    {
        return response($this->contents(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, Str::limit(Str::slug($name), 100, '').'.docx'),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function paragraph(string $runs, string $properties = ''): string
    {
        return '<w:p>'.($properties ? "<w:pPr>$properties</w:pPr>" : '')."$runs</w:p>";
    }

    private function run(string $text, string $properties = ''): string
    {
        return '<w:r>'.($properties ? "<w:rPr>$properties</w:rPr>" : '')."<w:t xml:space=\"preserve\">{$this->escape($text)}</w:t></w:r>";
    }

    private function runs(string $text, string $properties = ''): string
    {
        $out = '';
        while ($text !== '') {
            if (! preg_match('/\[([^\[\]]+)\]\((https?:\/\/[^\s()]+|mailto:[^\s()]+)\)|\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)|\*(?=[^\s*])([^*]+?)(?<=[^\s*])\*(?!\*)/u', $text, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
                return $out.$this->run($text, $properties);
            }
            [$all, $at] = $match[0];
            $out .= $at ? $this->run(substr($text, 0, $at), $properties) : '';
            if ($match[2][0] !== null) {
                $this->links[] = $match[2][0];
                $out .= '<w:hyperlink r:id="link'.(count($this->links) - 1).'">'.$this->runs($match[1][0], $properties.'<w:color w:val="2F6690"/><w:u w:val="single"/>').'</w:hyperlink>';
            } else {
                $out .= ($match[3][0] ?? null) !== null ? $this->runs($match[3][0], '<w:b/>'.$properties) : $this->runs($match[4][0], $properties.'<w:i/>');
            }
            $text = substr($text, $at + strlen($all));
        }

        return $out;
    }

    private function escape(string $text): string
    {
        // Control characters are not allowed in XML at all.
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '', ENT_XML1 | ENT_QUOTES);
    }
}
