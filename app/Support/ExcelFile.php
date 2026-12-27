<?php

namespace App\Support;

use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/** One table as an Excel or CSV file. Text is always stored as text, so a cell can never become a formula. */
class ExcelFile
{
    /** @param list<list<string|int|float|null>> $rows the first row is the heading */
    public function __construct(private array $rows, private string $sheet = 'Sheet1') {}

    public function excel(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'excel');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The Excel file could not be made.');
        }
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
        // Excel allows 31 characters and not these.
        $name = $this->escape(mb_substr(preg_replace('/[\[\]:*?\/\\\\\']/u', ' ', $this->sheet), 0, 31) ?: 'Sheet1');
        $zip->addFromString('[Content_Types].xml', "$xml<Types xmlns=\"$package/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"$type.sheet.main+xml\"/><Override PartName=\"/xl/worksheets/sheet1.xml\" ContentType=\"$type.worksheet+xml\"/><Override PartName=\"/xl/styles.xml\" ContentType=\"$type.styles+xml\"/></Types>");
        $zip->addFromString('_rels/.rels', "$xml<Relationships xmlns=\"$package/relationships\"><Relationship Id=\"rId1\" Type=\"$office/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>");
        $zip->addFromString('xl/_rels/workbook.xml.rels', "$xml<Relationships xmlns=\"$package/relationships\"><Relationship Id=\"rId1\" Type=\"$office/worksheet\" Target=\"worksheets/sheet1.xml\"/><Relationship Id=\"rId2\" Type=\"$office/styles\" Target=\"styles.xml\"/></Relationships>");
        $zip->addFromString('xl/workbook.xml', "$xml<workbook xmlns=\"$main\" xmlns:r=\"$office\"><sheets><sheet name=\"$name\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>");
        $zip->addFromString('xl/styles.xml', "$xml<styleSheet xmlns=\"$main\"><fonts count=\"2\"><font><sz val=\"11\"/><name val=\"Calibri\"/></font><font><b/><sz val=\"11\"/><name val=\"Calibri\"/></font></fonts><fills count=\"2\"><fill><patternFill patternType=\"none\"/></fill><fill><patternFill patternType=\"gray125\"/></fill></fills><borders count=\"1\"><border/></borders><cellStyleXfs count=\"1\"><xf/></cellStyleXfs><cellXfs count=\"2\"><xf fontId=\"0\"/><xf fontId=\"1\" applyFont=\"1\"/></cellXfs></styleSheet>");
        $columns = count($this->rows[0] ?? [1]);
        $zip->addFromString('xl/worksheets/sheet1.xml', "$xml<worksheet xmlns=\"$main\"><sheetViews><sheetView workbookViewId=\"0\"><pane ySplit=\"1\" topLeftCell=\"A2\" activePane=\"bottomLeft\" state=\"frozen\"/></sheetView></sheetViews><cols><col min=\"1\" max=\"$columns\" width=\"24\" customWidth=\"1\"/></cols><sheetData>".implode('', array_map($this->row(...), $this->rows, array_keys($this->rows))).'</sheetData></worksheet>');
        $zip->close();
        $contents = file_get_contents($path);
        unlink($path);

        return $contents;
    }

    public function csv(): string
    {
        $file = fopen('php://temp', 'r+');
        foreach ($this->rows as $row) {
            // A leading quote keeps a spreadsheet program from running text as a formula.
            fputcsv($file, array_map(fn ($cell) => is_string($cell) && preg_match('/^[=+\-@\t\r]/', $cell) ? "'$cell" : $cell, $row), escape: '');
        }
        rewind($file);

        // The mark tells Excel that the file is UTF-8.
        return "\xEF\xBB\xBF".stream_get_contents($file);
    }

    public function download(string $name, string $format): Response
    {
        return response($format === 'csv' ? $this->csv() : $this->excel(), 200, [
            'Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, Str::limit(Str::slug($name), 100, '').'.'.$format),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param list<string|int|float|null> $cells */
    private function row(array $cells, int $index): string
    {
        $style = $index === 0 ? ' s="1"' : '';

        return '<row>'.implode('', array_map(fn ($cell) => match (true) {
            $cell === null || $cell === '' => "<c$style/>",
            is_int($cell) || is_float($cell) => "<c$style><v>$cell</v></c>",
            default => "<c t=\"inlineStr\"$style><is><t xml:space=\"preserve\">{$this->escape($cell)}</t></is></c>",
        }, $cells)).'</row>';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', mb_scrub($text)), ENT_XML1 | ENT_QUOTES);
    }
}
